<?php

declare(strict_types=1);

use App\Actions\Webhooks\CreateWebhook;
use App\Actions\Webhooks\DeleteWebhook;
use App\Actions\Webhooks\UpdateWebhook;
use App\Enums\ActivityEvent;
use App\Exceptions\InvalidWebhookAddressException;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Project;
use App\Models\User;
use App\Models\Webhook;
use App\Webhooks\SignatureHeaders;
use App\Webhooks\WebhookAddress;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

const ADDRESS = 'https://agents.example.com/hooks/builder';

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    resolveNamesTo('93.184.215.14');
});

function updateWebhook(Webhook $webhook, array $changes = [], ?User $actor = null): Webhook
{
    return app(UpdateWebhook::class)->handle(...[
        'actor' => $actor ?? test()->admin,
        'webhook' => $webhook,
        'name' => $webhook->name,
        'address' => $webhook->address,
        'listIds' => $webhook->lists->modelKeys(),
        'agentIds' => $webhook->agents->modelKeys(),
        'projectIds' => null,
        ...$changes,
    ]);
}

it('signs like the example of Standard Webhooks', function () {
    $headers = SignatureHeaders::for('whsec_'.'MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', 'msg_p5jXN8AQM9LWM0D4loKWxJek', 1614265330, '{"test": 2432232314}');

    expect($headers)->toMatchArray([
        'webhook-id' => 'msg_p5jXN8AQM9LWM0D4loKWxJek',
        'webhook-timestamp' => '1614265330',
        'webhook-signature' => 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=',
    ]);
});

it('signs the raw body like the example of GitHub', function () {
    expect(SignatureHeaders::for("It's a Secret to Everybody", 'evt_1', 1, 'Hello, World!')['X-Tarmac-Signature'])
        ->toBe('sha256=757107ea0eb2509fc211221cce984b8a37570b6d7586c22c46f4379c8b043e17');
});

it('creates a webhook with a new secret, and keeps both out of the database and activity', function () {
    $list = BoardList::factory()->create(['name' => 'Review']);
    $agent = Agent::factory()->create(['name' => 'Reviewer']);
    $project = Project::factory()->create(['name' => 'Harbor']);

    $webhook = app(CreateWebhook::class)->handle($this->admin, 'Wake Reviewer', ADDRESS, [$list->id], [$agent->id], [$project->id]);

    expect($webhook->fresh())->address->toBe(ADDRESS)->secret->toBe($webhook->secret)
        ->and($webhook->secret)->toMatch('~^whsec_[A-Za-z0-9+/]{43}=$~')
        ->and($webhook->lists->modelKeys())->toBe([$list->id])
        ->and($webhook->agents->modelKeys())->toBe([$agent->id])
        ->and($webhook->projectAccess()->allows($project->id))->toBeTrue()
        ->and($webhook->projectAccess()->allows(null))->toBeFalse()
        ->and(Activity::sole())->event->toBe(ActivityEvent::WebhookCreated)->subject_name->toBe('Wake Reviewer')
        ->and(Activity::sole()->detail())->toBe('Review · Reviewer · Harbor');

    foreach ([DB::table('webhooks')->get()->toJson(), DB::table('activities')->get()->toJson(), $webhook->toJson()] as $visible) {
        expect($visible)->not->toContain('agents.example.com')->not->toContain($webhook->secret);
    }
});

it('makes a new secret only when the address changes', function () {
    $webhook = Webhook::factory()->create(['name' => 'Old']);
    $secret = $webhook->secret;

    $renamed = updateWebhook($webhook, ['name' => 'New']);
    expect($renamed->secret)->toBe($secret)->and($renamed->wasChanged('address'))->toBeFalse();

    $moved = updateWebhook($renamed, ['address' => 'https://other.example.com/hook']);
    expect($moved->fresh()->secret)->toBe($moved->secret)->not->toBe($secret)
        ->and($moved->wasChanged('address'))->toBeTrue();

    updateWebhook($moved);

    expect(Activity::orderBy('id')->get()->map->detail()->all())->toBe([
        'Was Old · No lists · All projects',
        'New address and secret · No lists · All projects',
    ]);
    expect(DB::table('activities')->get()->toJson())->not->toContain('example.com');
});

it('keeps the secret after the key of the app is replaced', function () {
    $webhook = Webhook::factory()->create();
    $secret = $webhook->secret;
    $oldKey = Crypt::getKey();
    $crypt = new Encrypter(random_bytes(32), 'AES-256-CBC')->previousKeys([$oldKey]);
    Model::encryptUsing($crypt);

    try {
        $renamed = updateWebhook($webhook->fresh(), ['name' => 'New']);

        expect($renamed->fresh()->secret)->toBe($secret)
            ->and($renamed->wasChanged('address'))->toBeFalse()
            ->and(Activity::sole()->properties['address_changed'])->toBeFalse();
    } finally {
        Model::encryptUsing(null);
    }
});

it('changes the lists, agents and projects of a webhook', function () {
    $webhook = Webhook::factory()->create();
    [$list, $agent, $project] = [BoardList::factory()->create(), Agent::factory()->create(), Project::factory()->create()];

    updateWebhook($webhook, ['listIds' => [$list->id], 'agentIds' => [$agent->id], 'projectIds' => [$project->id]]);

    $webhook = $webhook->fresh();
    expect($webhook->lists->modelKeys())->toBe([$list->id])
        ->and($webhook->agents->modelKeys())->toBe([$agent->id])
        ->and($webhook->projectAccess()->allows($project->id))->toBeTrue()
        ->and($webhook->projectAccess()->isLimited())->toBeTrue()
        ->and(Activity::count())->toBe(1);
});

it('deletes a webhook', function () {
    app(DeleteWebhook::class)->handle($this->admin, Webhook::factory()->create());

    expect(Webhook::count())->toBe(0)->and(Activity::sole()->event)->toBe(ActivityEvent::WebhookDeleted);
});

it('lets only admins change webhooks', function () {
    $member = User::factory()->create();
    $webhook = Webhook::factory()->create();

    foreach ([
        fn () => app(CreateWebhook::class)->handle($member, 'New', ADDRESS, [], [], null),
        fn () => updateWebhook($webhook, ['name' => 'New'], $member),
        fn () => app(DeleteWebhook::class)->handle($member, $webhook),
    ] as $change) {
        expect($change)->toThrow(AuthorizationException::class);
    }

    expect(Webhook::sole()->name)->toBe($webhook->name);
});

it('refuses an address that is not a plain https one', function (string $address) {
    config(['tarmac.allow_private_webhooks' => true]);

    expect(fn () => app(WebhookAddress::class)->check($address))->toThrow(InvalidWebhookAddressException::class, 'https://');
})->with([
    'http://agents.example.com/hook',
    'ftp://agents.example.com',
    'agents.example.com',
    'https://',
    'https:///hook',
    'https://sam:secret@agents.example.com',
    'https://agents.example.com@127.0.0.1/',
    'https://agents.example.com\\@127.0.0.1/',
    'https://agents.example.com#@127.0.0.1/',
    "https://agents.example.com/\nhook",
    "https://agents.example.com/hook\n",
    'https://agents.example.com./hook',
    'https://agents.example.com:0/',
    'https://agents.example.com:70000/',
    'https://2130706433/',
    'https://127.1/',
    'https://0177.0.0.1/',
    'https://0x7f000001/',
    'https://0x7f.0.0.0x1/',
    'https://[127.0.0.1/',
    'https://[::1%25lo0]/',
    'https://[8.8.8.8]/',
    'https://[abc]/',
    'https://bücher.example.com/',
    'https://agents.example.com/'.str_repeat('a', 2048),
]);

it('refuses private and local addresses, unless the setting allows them', function (string $address, array $ips) {
    resolveNamesTo(...$ips);

    expect(fn () => app(CreateWebhook::class)->handle($this->admin, 'New', $address, [], [], null))
        ->toThrow(InvalidWebhookAddressException::class, 'private or local')
        ->and(Webhook::count())->toBe(0);

    config(['tarmac.allow_private_webhooks' => true]);
    app(CreateWebhook::class)->handle($this->admin, 'New', $address, [], [], null);
    expect(Webhook::count())->toBe(1);
})->with([
    'loopback' => ['https://127.0.0.1/', []],
    'private' => ['https://10.0.0.1:8443/hook', []],
    'cloud metadata' => ['https://169.254.169.254/', []],
    'shared' => ['https://100.64.0.1/', []],
    'any' => ['https://0.0.0.0/', []],
    'IPv6 loopback' => ['https://[::1]/', []],
    'IPv6 private' => ['https://[fd00::1]/', []],
    'IPv4 inside IPv6' => ['https://[::ffff:127.0.0.1]/', []],
    'NAT64' => ['https://[64:ff9b::7f00:1]/', []],
    'a local name' => ['https://localhost/', ['127.0.0.1']],
    'a public name for a private address' => ['https://agents.example.com/', ['192.168.1.4']],
    'a name with one private address' => ['https://agents.example.com/', ['93.184.215.14', '::1']],
]);

it('accepts public addresses and says where to connect', function (string $address, array $expected) {
    expect(app(WebhookAddress::class)->check($address))->toBe($expected);
})->with([
    [ADDRESS, ['host' => 'agents.example.com', 'port' => 443, 'ips' => ['93.184.215.14']]],
    ['https://Agents.example.com:8443?a=b', ['host' => 'agents.example.com', 'port' => 8443, 'ips' => ['93.184.215.14']]],
    ['https://8.8.8.8/', ['host' => '8.8.8.8', 'port' => 443, 'ips' => ['8.8.8.8']]],
    ['https://[2606:4700::1111]:444/', ['host' => '2606:4700::1111', 'port' => 444, 'ips' => ['2606:4700::1111']]],
]);

it('refuses a name that does not exist', function () {
    resolveNamesTo();

    expect(fn () => app(WebhookAddress::class)->check(ADDRESS))->toThrow(InvalidWebhookAddressException::class, 'No server');
});

it('checks the address of an existing webhook only when it changes', function () {
    $webhook = Webhook::factory()->create();
    resolveNamesTo('10.0.0.1');

    updateWebhook($webhook, ['name' => 'New']);
    expect($webhook->fresh()->name)->toBe('New')
        ->and(fn () => updateWebhook($webhook, ['address' => 'https://other.example.com/']))->toThrow(InvalidWebhookAddressException::class)
        ->and($webhook->fresh()->address)->toBe(ADDRESS);
});
