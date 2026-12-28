<?php

declare(strict_types=1);

use App\Access\ProjectAccess;
use App\Actions\Cards\AddAttachment;
use App\Actions\Cards\ClaimCard;
use App\Actions\Cards\DeleteAttachment;
use App\Actions\Cards\DeleteCardForGood;
use App\Actions\Cards\PurgeTrash;
use App\Actions\Tokens\ReplaceToken;
use App\Actions\Tokens\RevokeToken;
use App\Attachments\FileStore;
use App\Enums\ActivityEvent;
use App\Enums\FileType;
use App\Enums\TokenLifetime;
use App\Enums\UserStatus;
use App\Filament\Pages\Board;
use App\Filament\Pages\ShowCard;
use App\Jobs\DeleteStoredFiles;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\Attachment;
use App\Models\Card;
use App\Models\FileAddress;
use App\Models\Project;
use App\Models\User;
use Aws\MockHandler;
use Aws\Result;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

function png(int $width = 10, int $height = 10): string
{
    return UploadedFile::fake()->image('x.png', $width, $height)->getContent();
}

/**
 * @return resource
 */
function streamOf(string $content)
{
    return Utils::streamFor($content)->detach();
}

function attach(Card $card, string $content = 'Notes', string $name = 'notes.txt', User|Agent|null $actor = null): Attachment
{
    return app(AddAttachment::class)->handle($actor ?? User::factory()->create(), $card, $name, streamOf($content));
}

function upload(User $user, Card|string $card, string $content, string $name = 'notes.txt'): TestResponse
{
    $key = $card instanceof Card ? $card->key : $card;

    return test()->actingAs($user)->call('PUT', "/cards/{$key}/attachments?".http_build_query(['name' => $name]), server: ['HTTP_ACCEPT' => 'application/json'], content: $content);
}

function putFile(string $url, string $content = 'Notes'): TestResponse
{
    return test()->call('PUT', $url, content: $content);
}

function storedFiles(): array
{
    return Storage::disk('local')->allFiles();
}

beforeEach(function () {
    Storage::fake('local');
    $this->user = User::factory()->create();
    $this->project = Project::factory()->create();
    $this->card = Card::factory()->for($this->project)->create();
    $this->builder = Agent::factory()->create(['name' => 'Builder']);
});

describe('what is kept', function () {
    it('goes by the content, not the name', function (Closure $content, FileType $type) {
        upload($this->user, $this->card, $content(), 'malware.exe')->assertCreated();

        $attachment = Attachment::sole();
        expect($attachment->type)->toBe($type)
            ->and($attachment->name)->toBe('malware.exe')
            ->and($attachment->size)->toBe(strlen($content()))
            ->and($attachment->uploader->is($this->user))->toBeTrue()
            ->and(Storage::disk('local')->get($attachment->path))->toBe($content());
    })->with([
        'PNG' => [fn () => png(), FileType::Png],
        'JPEG' => [fn () => UploadedFile::fake()->image('x.jpg')->getContent(), FileType::Jpeg],
        'GIF' => [fn () => UploadedFile::fake()->image('x.gif')->getContent(), FileType::Gif],
        'WebP' => [fn () => UploadedFile::fake()->image('x.webp')->getContent(), FileType::Webp],
        'PDF' => [fn () => "%PDF-1.7\n1 0 obj\n<<>>\nendobj\n", FileType::Pdf],
        'PDF after a blank line' => [fn () => "\n%PDF-1.7\n%\xE2\xE3\xCF\xD3\n\0\xFF", FileType::Pdf],
        'PDF after a byte order mark' => [fn () => "\xEF\xBB\xBF%PDF-1.7\n%\xE2\xE3\xCF\xD3\n\0\xFF", FileType::Pdf],
        'ZIP' => [fn () => "PK\x03\x04\x14\0\0\0\x08\0".str_repeat("\0", 40), FileType::Zip],
        'MP4' => [fn () => "\0\0\0\x20ftypisom\0\0\x02\0isomiso2avc1mp41".str_repeat("\0", 40), FileType::Mp4],
        'MP4 from a Sony camera' => [fn () => "\0\0\0\x1CftypMSNV\0\0\0\0MSNVmp42isom".str_repeat("\0", 40), FileType::Mp4],
        'MP4 from Apple' => [fn () => "\0\0\0\x1CftypM4V \0\0\0\0M4V mp42isom".str_repeat("\0", 40), FileType::Mp4],
        'Markdown about PDFs' => [fn () => "# How PDF works\n\nIt starts with\n%PDF-1.7\n", FileType::Text],
        'text' => [fn () => "Größe: 5 µm\n", FileType::Text],
        'JSON' => [fn () => '{"a": 1}', FileType::Text],
        'Markdown' => [fn () => "# Plan\n\n- [ ] Ship it → *soon*\n\n```php\n<?php echo 1;\n```\n", FileType::Text],
        'Markdown with front matter' => [fn () => "---\nname: plan\n---\n\n| a | b |\n|---|---|\n", FileType::Text],
        'Markdown that starts with HTML' => [fn () => "<h1 align=\"center\">Plan</h1>\n\n<!-- note -->\n**Bold**\n", FileType::Text],
        'Markdown from Windows' => [fn () => "\u{FEFF}# Plan\r\n\r\nText\r\n", FileType::Text],
        'HTML' => [fn () => '<!doctype html><script>alert(1)</script>', FileType::Text],
        'SVG' => [fn () => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>', FileType::Text],
        'text split halfway through a character' => [fn () => str_repeat('a', 1024 * 1024 - 1).'é', FileType::Text],
    ]);

    it('refuses anything else, whatever its name, and keeps nothing', function (string $content, string $problem) {
        upload($this->user, $this->card, $content, 'photo.png')->assertUnprocessable()->assertJsonPath('message', fn (string $message): bool => str_contains($message, $problem));

        expect(Attachment::count())->toBe(0)->and(storedFiles())->toBe([])->and(Activity::count())->toBe(0);
    })->with([
        'a Windows program' => ["MZ\x90\0\x03\0\0\0\x04\0\0\0\xFF\xFF", 'can’t keep this type'],
        'a Linux program' => ["\x7FELF\x02\x01\x01\0\0\0\0\0", 'can’t keep this type'],
        'random bytes' => ["\x00\x01\x02\xFF\xFE", 'can’t keep this type'],
        'only the start of an image' => ["\x89PNG\r\n\x1a\n", 'can’t keep this type'],
        'text that turns binary' => [str_repeat('a', 2 * 1024 * 1024)."\0", 'can’t keep this type'],
        'text in another encoding' => ["Gr\xF6\xDFe", 'can’t keep this type'],
        'text that stops halfway through a character' => ["Caf\xC3", 'can’t keep this type'],
        'nothing' => ['', 'is empty'],
    ]);

    it('has a size limit', function () {
        config(['tarmac.attachment_max_mb' => 1]);

        upload($this->user, $this->card, str_repeat('a', 1024 * 1024 + 1))->assertUnprocessable()->assertJsonPath('message', 'This file is larger than 1 MB.');
        expect(storedFiles())->toBe([]);

        upload($this->user, $this->card, str_repeat('a', 1024 * 1024))->assertCreated();
    });

    it('cleans up the name', function (string $given, string $kept) {
        expect((new Attachment(['name' => $given]))->name)->toBe($kept);
    })->with([
        ['../../etc/passwd', 'passwd'],
        ['C:\\Users\\kim\\report.pdf', 'report.pdf'],
        ["evil\u{202E}gpj.exe", 'evilgpj.exe'],
        ["a\r\nSet-Cookie: b.txt", 'aSet-Cookie: b.txt'],
        ['///', 'file'],
        ["caf\xC3.txt", 'caf?.txt'],
    ]);
});

describe('opening a file in the browser', function () {
    it('shows images, and only downloads the rest as something a browser won\'t run', function (string $content, string $name, string $type, string $disposition) {
        $attachment = attach($this->card, $content, $name);

        $response = $this->actingAs($this->user)->get("/attachments/{$attachment->id}")->assertOk();

        expect($response->streamedContent())->toBe($content)
            ->and($response->headers->get('Content-Type'))->toStartWith($type)
            ->and($response->headers->get('Content-Disposition'))->toBe("{$disposition}; filename={$name}")
            ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
            ->and($response->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; style-src 'unsafe-inline'; sandbox");
    })->with([
        'an image' => [fn () => png(), 'page.html', 'image/png', 'inline'],
        'HTML' => ['<!doctype html><script>alert(1)</script>', 'page.html', 'text/plain', 'attachment'],
        'SVG' => ['<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>', 'logo.svg', 'text/plain', 'attachment'],
        'Markdown' => ['# Plan', 'plan.md', 'text/plain', 'attachment'],
        'PDF' => ["%PDF-1.7\n", 'a.pdf', 'application/pdf', 'attachment'],
    ]);

    it('says "not found" for a card the person can\'t see', function () {
        $attachment = attach($this->card);
        $limited = limitedTo(Project::factory()->create());

        $this->actingAs($limited)->get("/attachments/{$attachment->id}")->assertNotFound();
        $this->get('/attachments/999999')->assertNotFound();
        $this->get('/attachments/99999999999999999999999')->assertNotFound();
        upload($limited, $this->card, 'Notes')->assertNotFound();
        upload($limited, 'TAR-999999', 'Notes')->assertNotFound();
        expect(storedFiles())->toHaveCount(1);
    });

    it('needs someone who is signed in with two-factor login', function () {
        $attachment = attach($this->card);

        $this->get("/attachments/{$attachment->id}")->assertRedirect('/login');
        $this->put("/cards/{$this->card->key}/attachments?name=a")->assertRedirect('/login');

        $withoutTwoFactor = User::factory()->create(['app_authentication_secret' => null]);
        $this->actingAs($withoutTwoFactor)->get("/attachments/{$attachment->id}")->assertRedirectContains('multi-factor');
        upload($withoutTwoFactor, $this->card, 'Notes')->assertRedirectContains('multi-factor');
        expect(Attachment::count())->toBe(1);
    });

    it('says "not found" when the stored file is missing', function () {
        $attachment = attach($this->card);
        Storage::disk('local')->delete($attachment->path);

        $this->actingAs($this->user)->get("/attachments/{$attachment->id}")->assertNotFound();
    });
});

describe('changing them', function () {
    it('is refused off the board', function () {
        $attachment = attach($this->card);
        $this->card->forceFill(['archived_at' => now()])->save();

        upload($this->user, $this->card, 'More')->assertForbidden();
        expect(fn () => app(DeleteAttachment::class)->handle($this->user, $attachment))->toThrow('unauthorized')
            ->and(storedFiles())->toHaveCount(1);
    });

    it('is refused for an agent while another one holds the card', function () {
        $attachment = attach($this->card);
        $reviewer = Agent::factory()->create(['name' => 'Reviewer'])->actingWith(ProjectAccess::everything());
        app(ClaimCard::class)->handle($reviewer, $this->card);
        $this->builder->actingWith(ProjectAccess::everything());

        expect(fn () => attach($this->card->fresh(), actor: $this->builder))->toThrow('claimed by Reviewer.')
            ->and(fn () => app(DeleteAttachment::class)->handle($this->builder, $attachment))->toThrow('claimed by Reviewer.')
            ->and(storedFiles())->toHaveCount(1);
        attach($this->card->fresh(), actor: $reviewer);
    });

    it('is recorded without the name, and deleting removes the stored file', function () {
        $attachment = attach($this->card, name: 'secret-plan.txt');
        app(DeleteAttachment::class)->handle($this->user, $attachment);

        expect(storedFiles())->toBe([])
            ->and(Attachment::count())->toBe(0)
            ->and($this->card->activities()->pluck('event')->all())->toBe([ActivityEvent::AttachmentAdded, ActivityEvent::AttachmentDeleted])
            ->and(Activity::all()->toJson())->not->toContain('secret-plan');
    });

    it('removes the stored files of a card deleted for good', function (Closure $delete) {
        $kept = attach(Card::factory()->create());
        attach($this->card);
        attach($this->card, png());
        $this->card->delete();
        expect(storedFiles())->toHaveCount(3);

        $delete($this->card);

        expect(storedFiles())->toBe([$kept->path])->and(Attachment::sole()->is($kept))->toBeTrue();
    })->with([
        'by an admin' => [fn (Card $card) => app(DeleteCardForGood::class)->handle(User::factory()->admin()->create(), $card)],
        'after 30 days' => [function (Card $card) {
            test()->travel(31)->days();
            app(PurgeTrash::class)->handle();
        }],
    ]);
});

it('empties the trash with a job for every 100 files', function () {
    Queue::fake();
    $file = ['uploader_type' => 'user', 'uploader_id' => $this->user->id, 'card_id' => $this->card->id, 'name' => 'a', 'type' => 'text/plain', 'size' => 1];
    Attachment::insert(array_map(fn (int $number): array => [...$file, 'path' => "attachments/{$number}"], range(1, 250)));
    $this->card->delete();
    $this->travel(31)->days();

    app(PurgeTrash::class)->handle();

    $jobs = Queue::pushed(DeleteStoredFiles::class);
    expect($jobs->map(fn (DeleteStoredFiles $job): int => count($job->paths))->all())->toBe([100, 100, 50])
        ->and($jobs->flatMap(fn (DeleteStoredFiles $job): array => array_values($job->paths))->unique())->toHaveCount(250);
});

describe('one-time addresses', function () {
    beforeEach(function () {
        [$this->client, $this->secret] = makeToken([$this->builder], [$this->project]);
        $this->startUpload = fn (string $name = 'log.txt'): string => toolAnswer($this->secret, 'start_upload', ['card' => $this->card->key, 'name' => $name])['upload']['url'];
        $this->startDownload = fn (Attachment $attachment): string => toolAnswer($this->secret, 'get_attachment', ['card' => $this->card->key, 'attachment' => $attachment->id])['download']['url'];
    });

    it('takes one file for the agent that asked, without signing in', function () {
        $url = ($this->startUpload)();

        putFile($url)->assertCreated()
            ->assertJsonPath('attachment.name', 'log.txt')
            ->assertJsonPath('attachment.by', ['type' => 'agent', 'name' => 'Builder', 'via' => 'Builder CI']);
        putFile($url)->assertNotFound()->assertJsonPath('message', 'This address doesn’t exist, has expired or was already used.');

        expect(Attachment::sole()->card->is($this->card))->toBeTrue()->and(storedFiles())->toHaveCount(1);
    });

    it('gives one file, once', function () {
        $url = ($this->startDownload)(attach($this->card));

        $this->call('HEAD', $url)->assertStatus(405);
        expect($this->get($url)->assertOk()->streamedContent())->toBe('Notes');
        $this->get($url)->assertNotFound();
    });

    it('can be used again after a file is refused', function () {
        $url = ($this->startUpload)();

        putFile($url, "\0\1")->assertUnprocessable();
        putFile($url)->assertCreated();
    });

    it('expires after 10 minutes', function () {
        $upload = ($this->startUpload)();
        $download = ($this->startDownload)(attach($this->card));

        $this->travel(10)->minutes();

        putFile($upload)->assertNotFound();
        $this->get($download)->assertNotFound();
        expect(storedFiles())->toHaveCount(1);
        $this->artisan('model:prune', ['--model' => [FileAddress::class]]);
        expect(FileAddress::count())->toBe(0);
    });

    it('can\'t be used the other way around', function () {
        $upload = ($this->startUpload)();
        $download = ($this->startDownload)(attach($this->card));

        $this->get($upload)->assertNotFound();
        putFile($download)->assertNotFound();
        putFile('/files/'.str_repeat('a', 52))->assertNotFound();
    });

    it('stops working with the token', function (Closure $change) {
        $upload = ($this->startUpload)();
        $download = ($this->startDownload)(attach($this->card));

        $change($this->client, $this->card);

        putFile($upload)->assertNotFound();
        $this->get($download)->assertNotFound();
        expect(storedFiles())->toHaveCount(1);
    })->with([
        'revoked' => [fn ($client) => app(RevokeToken::class)->handle(User::factory()->admin()->create(), $client)],
        'replaced' => [fn ($client) => app(ReplaceToken::class)->handle(User::factory()->admin()->create(), $client, TokenLifetime::Year)],
        'expired' => [fn ($client) => $client->token->forceFill(['expires_at' => now()])->save()],
        'out of the project' => [fn ($client) => $client->limitedProjects()->sync(Project::factory()->create())],
        'when the card moved to another project' => [fn ($client, $card) => $card->project()->associate(Project::factory()->create())->save()],
    ]);

    it('can\'t send a file once the token is read-only or lost the agent', function (Closure $change) {
        $upload = ($this->startUpload)();
        $change($this->client);

        putFile($upload)->assertNotFound();
        expect(storedFiles())->toBe([]);
    })->with([
        [fn ($client) => $client->update(['is_read_only' => true])],
        [fn ($client) => $client->agents()->sync(Agent::factory()->create())],
    ]);

    it('checks the card again when the file arrives', function () {
        $url = ($this->startUpload)();
        app(ClaimCard::class)->handle(Agent::factory()->create(['name' => 'Reviewer'])->actingWith(ProjectAccess::everything()), $this->card);

        putFile($url)->assertForbidden()->assertJsonPath('message', "{$this->card->key} is claimed by Reviewer.");
        expect(storedFiles())->toBe([]);
    });

    it('checks the token again once the file is stored', function (Closure $change, int $status) {
        $url = ($this->startUpload)();
        $this->partialMock(FileStore::class)->shouldReceive('keep')->andReturnUsing(function ($content) use ($change): array {
            $file = (new FileStore)->keep($content);
            $change($this->client);

            return $file;
        });

        putFile($url)->assertStatus($status);
        expect(Attachment::count())->toBe(0)->and(storedFiles())->toBe([]);
    })->with([
        'revoked' => [fn ($client) => app(RevokeToken::class)->handle(User::factory()->admin()->create(), $client), 404],
        'read-only' => [fn ($client) => $client->update(['is_read_only' => true]), 404],
        'out of the project' => [fn ($client) => $client->limitedProjects()->sync(Project::factory()->create()), 403],
    ]);

    it('explains that a form is not a file', function () {
        $this->call('PUT', ($this->startUpload)(), server: ['CONTENT_TYPE' => 'multipart/form-data; boundary=x'])
            ->assertUnprocessable()->assertJsonPath('message', 'Send the file itself, not a form. With curl, use -T instead of -F.');
    });

    it('keeps only a hash of the address', function () {
        $url = ($this->startUpload)();

        expect(FileAddress::sole()->secret_hash)->toBe(hash('sha256', basename($url)))
            ->and(basename($url))->toStartWith('tarmac_file_')
            ->and(FileAddress::sole()->toJson())->not->toContain(basename($url));
    });

    it('works for a chat app until it is disconnected', function () {
        $app = connectApp($this->user);
        $start = fn (): string => toolAnswer($app['access'], 'start_upload', ['card' => $this->card->key, 'name' => 'a.txt'])['upload']['url'];
        [$first, $second, $third] = [$start(), $start(), $start()];

        putFile($first)->assertCreated()->assertJsonPath('attachment.by', ['type' => 'person', 'name' => $this->user->name, 'via' => 'Claude']);

        $this->user->forceFill(['status' => UserStatus::Deactivated])->save();
        putFile($second)->assertNotFound();
        $this->user->forceFill(['status' => UserStatus::Active])->save();
        $app['app']->disconnect();
        putFile($third)->assertNotFound();
    });
});

describe('get_attachment', function () {
    beforeEach(function () {
        [, $this->secret] = makeToken([$this->builder]);
    });

    it('returns a small image directly', function () {
        $attachment = attach($this->card, png(), 'screen.png');

        $result = callTool($this->secret, 'get_attachment', ['card' => $this->card->key, 'attachment' => $attachment->id])->json('result');

        expect($result['content'][1])->toBe(['type' => 'image', 'data' => base64_encode(png()), 'mimeType' => 'image/png'])
            ->and($result['structuredContent'])->toHaveKey('attachment.name', 'screen.png')->not->toHaveKey('download')
            ->and(FileAddress::count())->toBe(0);
    });

    it('gives an address for an image that is too large to show', function (Closure $image) {
        $attachment = attach($this->card, $image());

        expect(toolAnswer($this->secret, 'get_attachment', ['card' => $this->card->key, 'attachment' => $attachment->id]))->toHaveKey('download.url');
    })->with([
        'too many bytes' => [fn () => png().str_repeat('a', 1024 * 1024)],
        'too many pixels' => [fn () => png(8001, 1)],
    ]);

    it('doesn\'t find a file of another card', function () {
        $attachment = attach(Card::factory()->create());

        foreach (['get_attachment', 'delete_attachment'] as $tool) {
            expect(toolError($this->secret, $tool, ['card' => $this->card->key, 'attachment' => $attachment->id]))->toContain("has no attachment with the ID {$attachment->id}");
        }
    });

    it('lists them in get_card', function () {
        $attachment = attach($this->card, actor: $this->user);

        expect(toolAnswer($this->secret, 'get_card', ['card' => $this->card->key])['card']['attachments'])->toBe([[
            'id' => $attachment->id,
            'name' => 'notes.txt',
            'type' => 'text/plain',
            'bytes' => 5,
            'by' => ['type' => 'person', 'name' => $this->user->name, 'via' => null],
            'at' => $attachment->created_at->toIso8601ZuluString(),
        ]]);
    });
});

describe('screens', function () {
    beforeEach(fn () => $this->actingAs($this->user));

    it('shows and deletes files on the card', function () {
        $attachment = attach($this->card, png(), '<b>screen</b>.png');

        Livewire::test(ShowCard::class, ['cardKey' => $this->card->key])
            ->assertSeeHtml('src="'.route('filament.app.attachments.show', $attachment).'"')
            ->assertSee('PNG image')
            ->assertDontSeeHtml(' download')
            ->assertDontSeeHtml('<b>screen')
            ->callAction('deleteAttachment', arguments: ['attachment' => $attachment->id])
            ->assertDontSee('PNG image');

        expect(storedFiles())->toBe([]);
    });

    it('can\'t delete a file of another card', function () {
        $attachment = attach(Card::factory()->create());

        Livewire::test(ShowCard::class, ['cardKey' => $this->card->key])
            ->callAction('deleteAttachment', arguments: ['attachment' => $attachment->id])
            ->assertNotified('The file was not deleted');

        expect($attachment->fresh())->not->toBeNull();
    });

    it('offers no changes off the board', function () {
        attach($this->card);
        $this->card->forceFill(['archived_at' => now()])->save();

        Livewire::test(ShowCard::class, ['cardKey' => $this->card->key])
            ->assertSee('notes.txt')
            ->assertDontSee('Attach file')
            ->assertDontSeeHtml('aria-label="Delete notes.txt"');
    });

    it('downloads other files without leaving the page', function () {
        attach($this->card);

        expect(preg_match_all('/<a [^>]* download\s*>/', Livewire::test(ShowCard::class, ['cardKey' => $this->card->key])->html()))->toBe(2);
    });

    it('counts files on the board', function () {
        attach($this->card);
        attach($this->card);

        Livewire::test(Board::class)->assertSeeHtmlInOrder(['#icon-attach', '2', 'attachments']);
    });
});

it('works on S3', function () {
    $handler = new MockHandler([new Result, new Result(['ContentLength' => 5]), new Result(['Body' => Utils::streamFor('Notes')]), new Result]);
    $commands = [];
    config([
        'tarmac.attachment_disk' => 's3',
        'filesystems.disks.s3' => [
            'driver' => 's3', 'key' => 'k', 'secret' => 's', 'region' => 'us-east-1', 'bucket' => 'files',
            'handler' => function ($command, $request) use ($handler, &$commands) {
                $commands[] = [$command->getName(), $command['Key'] ?? $command['Delete']['Objects'][0]['Key'] ?? null];

                return $handler($command, $request);
            },
        ],
    ]);

    $attachment = attach($this->card);
    expect($this->actingAs($this->user)->get("/attachments/{$attachment->id}")->assertOk()->streamedContent())->toBe('Notes');
    app(FileStore::class)->delete([$attachment->path]);

    expect($commands)->toBe([['PutObject', $attachment->path], ['HeadObject', $attachment->path], ['GetObject', $attachment->path], ['DeleteObject', $attachment->path]]);
});

describe('limits', function () {
    it('refuses more files than a card can show', function () {
        Attachment::query()->insert(array_fill(0, Card::MOST_PARTS, [
            'card_id' => $this->card->id, 'uploader_type' => 'user', 'uploader_id' => $this->user->id,
            'name' => 'a.txt', 'type' => FileType::Text->value, 'size' => 1, 'path' => 'attachments/x',
        ]));

        upload($this->user, $this->card, 'Notes')->assertUnprocessable()->assertJsonPath('message', 'A card can have 200 attachments at most. Delete some first.');
        expect(storedFiles())->toBe([]);
    });

    it('refuses files that don\'t fit in the total, which counts cards in the trash', function () {
        config(['tarmac.attachment_total_mb' => 1]);
        [, $secret] = makeToken([$this->builder]);
        $url = toolAnswer($secret, 'start_upload', ['card' => $this->card->key, 'name' => 'log.txt'])['upload']['url'];
        attach($this->card, str_repeat('a', 1024 * 1024 - 5));
        $this->card->delete();
        $other = Card::factory()->create();

        upload($this->user, $other, '123456')->assertUnprocessable();
        expect(storedFiles())->toHaveCount(1);
        upload($this->user, $other, '12345')->assertCreated();
        $this->card->restore();
        expect(putFile($url)->assertUnprocessable()->json('message'))->toContain('There is no room for this file');
    });
});

it('never gives out an address for Livewire\'s own temporary files', function () {
    $this->actingAs($this->user);

    Livewire::test(Board::class)->call('_startUpload', 'x', [['name' => 'x.exe', 'size' => 1, 'type' => 'x']], false)->assertForbidden();
});
