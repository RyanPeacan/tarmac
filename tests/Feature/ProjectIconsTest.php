<?php

declare(strict_types=1);

use App\Actions\Projects\RemoveProjectIcon;
use App\Actions\Projects\SetProjectIcon;
use App\Actions\Projects\UpdateProject;
use App\Actions\Tokens\RevokeToken;
use App\Attachments\FileStore;
use App\Enums\Color;
use App\Enums\FileType;
use App\Filament\Pages\Board;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\Attachment;
use App\Models\Card;
use App\Models\FileAddress;
use App\Models\Project;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

const ICON_LIMITS = 'Use a PNG, JPEG, GIF or WebP image of at most 256 KB and 512 × 512 pixels.';

function setIcon(Project $project, ?string $content = null): Project
{
    return app(SetProjectIcon::class)->handle(User::factory()->create(), $project, streamOf($content ?? png()));
}

function uploadIcon(User $user, Project $project, string $content): TestResponse
{
    return test()->actingAs($user)->call('PUT', "/projects/{$project->id}/icon", server: ['HTTP_ACCEPT' => 'application/json'], content: $content);
}

beforeEach(function () {
    Storage::fake('local');
    $this->user = User::factory()->create();
    $this->project = Project::factory()->create(['name' => 'Harbor', 'color' => Color::Teal]);
    $this->builder = Agent::factory()->create(['name' => 'Builder']);
    [$this->client, $this->secret] = makeToken([$this->builder], [$this->project]);
    $this->startUpload = fn (?string $secret = null): string => toolAnswer($secret ?? $this->secret, 'start_project_icon_upload', ['project' => 'Harbor'])['upload']['url'];
});

describe('what is kept', function () {
    it('takes an image, whatever it is called', function (Closure $content, FileType $type) {
        uploadIcon($this->user, $this->project, $content())->assertCreated();

        $project = $this->project->fresh();
        expect($project->icon_type)->toBe($type)
            ->and($project->icon_size)->toBe(strlen($content()))
            ->and($project->icon_path)->toMatch('~^attachments/[0-9a-f-]{36}$~')
            ->and(Storage::disk('local')->get($project->icon_path))->toBe($content());
    })->with([
        'PNG' => [fn () => png(512, 512), FileType::Png],
        'JPEG' => [fn () => UploadedFile::fake()->image('x.jpg')->getContent(), FileType::Jpeg],
        'GIF' => [fn () => UploadedFile::fake()->image('x.gif')->getContent(), FileType::Gif],
        'WebP' => [fn () => UploadedFile::fake()->image('x.webp')->getContent(), FileType::Webp],
        'as many bytes as fit' => [fn () => str_pad(png(), 256 * 1024, 'a'), FileType::Png],
    ]);

    it('refuses anything but a small image, and changes nothing', function (Closure $content) {
        $project = setIcon($this->project);
        $changes = Activity::count();
        $address = ($this->startUpload)();

        uploadIcon($this->user, $project, $content())->assertUnprocessable()->assertJsonPath('message', ICON_LIMITS);
        putFile($address, $content())->assertUnprocessable()->assertJsonPath('message', ICON_LIMITS);

        expect(storedFiles())->toBe([$project->icon_path])
            ->and($project->fresh()->icon_path)->toBe($project->icon_path)
            ->and(Activity::count())->toBe($changes);
        putFile($address, png())->assertCreated();
    })->with([
        'nothing' => [fn () => ''],
        'an SVG' => [fn () => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>'],
        'an ICO' => [fn () => "\0\0\x01\0\x01\0\x10\x10\0\0\x01\0\x20\0\x68\x04\0\0\x16\0\0\0".str_repeat("\0", 1128)],
        'a PDF' => [fn () => "%PDF-1.7\n1 0 obj\n<<>>\nendobj\n"],
        'only the start of an image' => [fn () => "\x89PNG\r\n\x1a\n"],
        'an image without a size' => [fn () => "GIF89a\0\0\0\0\0\0\0;"],
        'too many bytes' => [fn () => str_pad(png(), 256 * 1024 + 1, 'a')],
        'too wide' => [fn () => png(513, 1)],
        'too tall' => [fn () => png(1, 513)],
    ]);

    it('deletes the previous file, and says in the activity what changed', function () {
        $first = setIcon($this->project)->icon_path;
        $second = setIcon($this->project, png(20, 20))->icon_path;
        expect($second)->not->toBe($first)->and(storedFiles())->toBe([$second]);

        app(RemoveProjectIcon::class)->handle($this->user, $this->project);
        app(RemoveProjectIcon::class)->handle($this->user, $this->project);

        expect(storedFiles())->toBe([])
            ->and($this->project->fresh())->icon_path->toBeNull()->icon_type->toBeNull()->icon_size->toBeNull();
        $activities = Activity::where('event', 'project.edited')->get();
        expect($activities->map->detail()->all())->toBe(['Icon', 'Icon', 'Icon'])
            ->and($activities[0]->subject_name)->toBe('Harbor');
    });

    it('keeps the new icon when the old file can\'t be queued for deletion', function () {
        setIcon($this->project);
        Queue::shouldReceive('connection')->andThrow(new RuntimeException('No queue'));

        expect(fn () => setIcon($this->project, png(20, 20)))->toThrow('No queue');

        expect(Storage::disk('local')->exists((string) $this->project->fresh()->icon_path))->toBeTrue();
    });

    it('leaves the icon alone when the rest of the project is edited', function () {
        $path = setIcon($this->project)->icon_path;

        app(UpdateProject::class)->handle($this->user, $this->project, 'Port', Color::Red, null);

        expect($this->project->fresh()->icon_path)->toBe($path)->and((new Project)->fill(['icon_path' => 'x'])->icon_path)->toBeNull();
    });

    it('doesn\'t change an archived project', function () {
        $project = setIcon($this->project);
        $address = ($this->startUpload)();
        $project->forceFill(['archived_at' => now()])->save();

        uploadIcon($this->user, $project, png())->assertNotFound();
        putFile($address, png())->assertNotFound();
        expect(fn () => setIcon($project))->toThrow(ModelNotFoundException::class)
            ->and(fn () => app(RemoveProjectIcon::class)->handle($this->user, $project))->toThrow(ModelNotFoundException::class)
            ->and(storedFiles())->toBe([$project->icon_path]);
        $this->actingAs($this->user)->get($project->iconUrl())->assertOk();
    });
});

describe('opening it in the browser', function () {
    it('is sent as something a browser won\'t run, and may be kept by that browser only', function () {
        $project = setIcon($this->project);

        $response = $this->actingAs($this->user)->get($project->iconUrl())->assertOk();

        expect($response->streamedContent())->toBe(png())
            ->and($response->headers->get('Content-Type'))->toBe('image/png')
            ->and($response->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; style-src 'unsafe-inline'; sandbox")
            ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
            ->and($response->headers->get('Cache-Control'))->toBe('max-age=86400, private');
    });

    it('has a new address once it is replaced', function () {
        $first = setIcon($this->project)->iconUrl();

        expect(setIcon($this->project)->iconUrl())->not->toBe($first)
            ->and(Project::factory()->create()->iconUrl())->toBeNull();
    });

    it('is hidden from someone who can\'t see the project', function () {
        $project = setIcon($this->project);
        $limited = limitedTo(Project::factory()->create());

        $this->actingAs($limited)->get("/projects/{$project->id}/icon")->assertNotFound();
        uploadIcon($limited, $project, png())->assertNotFound();
        Livewire::test(ListProjects::class)->call('removeIcon', $project->id)->assertReturned(false);
        $this->get('/projects/999999/icon')->assertNotFound();
        $this->get('/projects/99999999999999999999999/icon')->assertNotFound();
        expect($project->fresh()->icon_path)->toBe($project->icon_path)->and(storedFiles())->toHaveCount(1);
    });

    it('says "not found" for a project without one', function () {
        $this->actingAs($this->user)->get("/projects/{$this->project->id}/icon")->assertNotFound();
    });

    it('limits how many someone can send in a minute', function () {
        foreach (range(1, 30) as $ignored) {
            uploadIcon($this->user, $this->project, '')->assertUnprocessable();
        }

        uploadIcon($this->user, $this->project, png())->assertTooManyRequests();
    });
});

describe('one-time addresses', function () {
    it('sets the icon once, for the agent that asked', function () {
        $answer = toolAnswer($this->secret, 'start_project_icon_upload', ['project' => 'Harbor']);
        expect($answer['project']['icon'])->toBeFalse()
            ->and($answer['upload'])->toMatchArray(['method' => 'PUT', 'max_bytes' => 256 * 1024, 'max_pixels' => 512]);

        putFile($answer['upload']['url'], png())->assertCreated()->assertJsonPath('project.name', 'Harbor')->assertJsonPath('project.icon', true);
        putFile($answer['upload']['url'], png())->assertNotFound();

        expect(storedFiles())->toBe([$this->project->fresh()->icon_path])
            ->and(Activity::firstWhere('event', 'project.edited'))->actor_name->toBe('Builder')->via->toBe('Builder CI');
    });

    it('expires after 10 minutes', function () {
        $address = ($this->startUpload)();
        $this->travel(10)->minutes();

        putFile($address, png())->assertNotFound();
        expect(storedFiles())->toBe([]);
    });

    it('keeps addresses for cards and icons apart', function () {
        $card = Card::factory()->for($this->project)->create();
        $forCard = toolAnswer($this->secret, 'start_upload', ['card' => $card->key, 'name' => 'a.png'])['upload']['url'];
        $forIcon = ($this->startUpload)();

        $this->get($forIcon)->assertNotFound();
        putFile("{$forCard}?project_id={$this->project->id}", png())->assertCreated()->assertJsonPath('attachment.name', 'a.png');
        expect($this->project->fresh()->icon_path)->toBeNull();
        putFile("{$forIcon}?card_id={$card->id}", png())->assertCreated();
        expect(Attachment::count())->toBe(1)->and($this->project->fresh()->icon_path)->not->toBeNull();
    });

    it('stops working when the token can\'t change the project any more', function (Closure $change) {
        $address = ($this->startUpload)();
        $change($this->client);

        putFile($address, png())->assertNotFound();
        expect(storedFiles())->toBe([]);
    })->with([
        'revoked' => [fn ($client) => app(RevokeToken::class)->handle(User::factory()->admin()->create(), $client)],
        'read-only' => [fn ($client) => $client->update(['is_read_only' => true])],
        'out of the project' => [fn ($client) => $client->limitedProjects()->sync(Project::factory()->create())],
    ]);

    it('checks the token again once the file is stored', function (Closure $change, int $status) {
        $address = ($this->startUpload)();
        $this->partialMock(FileStore::class)->shouldReceive('keepIcon')->andReturnUsing(function ($content) use ($change): array {
            $file = (new FileStore)->keepIcon($content);
            $change($this->client);

            return $file;
        });

        putFile($address, png())->assertStatus($status);
        expect($this->project->fresh()->icon_path)->toBeNull()->and(storedFiles())->toBe([]);
    })->with([
        'revoked' => [fn ($client) => app(RevokeToken::class)->handle(User::factory()->admin()->create(), $client), 404],
        'read-only' => [fn ($client) => $client->update(['is_read_only' => true]), 404],
        'out of the project' => [fn ($client) => $client->limitedProjects()->sync(Project::factory()->create()), 403],
        'used by another request' => [fn () => FileAddress::sole()->markUsed(), 404],
    ]);

    it('works for a chat app', function () {
        putFile(($this->startUpload)(connectApp($this->user)['access']), png())->assertCreated();

        expect(Activity::firstWhere('event', 'project.edited'))->actor_name->toBe($this->user->name)->via->toBe('Claude');
    });

    it('explains that a form is not a file', function () {
        $this->call('PUT', ($this->startUpload)(), server: ['CONTENT_TYPE' => 'multipart/form-data; boundary=x'])
            ->assertUnprocessable()->assertJsonPath('message', 'Send the file itself, not a form. With curl, use -T instead of -F.');
    });
});

describe('update_project', function () {
    it('removes the icon, alone or with other changes', function () {
        setIcon($this->project);
        expect(toolAnswer($this->secret, 'list_projects')['projects'][0]['icon'])->toBeTrue();

        expect(toolAnswer($this->secret, 'update_project', ['project' => 'Harbor', 'remove_icon' => true])['project'])->icon->toBeFalse()->name->toBe('Harbor')
            ->and(toolAnswer($this->secret, 'list_projects')['projects'][0]['icon'])->toBeFalse()
            ->and(storedFiles())->toBe([]);

        setIcon($this->project);
        expect(toolAnswer($this->secret, 'update_project', ['project' => 'Harbor', 'name' => 'Port', 'remove_icon' => true])['project'])->icon->toBeFalse()->name->toBe('Port');
    });

    it('keeps the icon unless it is told to remove it', function (array $arguments) {
        setIcon($this->project);

        expect(toolAnswer($this->secret, 'update_project', ['project' => 'Harbor', 'color' => 'red', ...$arguments])['project']['icon'])->toBeTrue()
            ->and(toolError($this->secret, 'update_project', ['project' => 'Harbor', ...$arguments]))->toContain('Give at least one thing to change');
    })->with([[[]], [['remove_icon' => false]], [['remove_icon' => '']]]);
});

describe('screens', function () {
    beforeEach(fn () => $this->actingAs($this->user));

    it('shows the icon in place of the dot in the list', function () {
        $plain = Project::factory()->create();
        $project = setIcon($this->project);

        $page = Livewire::test(ListProjects::class)->assertSee('Harbor');

        expect(substr_count($page->html(), 'has-dot'))->toBe(1)
            ->and($page->html())->toMatch('~<img src="'.preg_quote(e($project->iconUrl())).'"[^>]* alt=""~')
            ->and($plain->iconUrl())->toBeNull();
    });

    it('shows the icon on cards, next to the name', function () {
        Card::factory()->for($this->project)->create();
        Livewire::test(Board::class)->assertSee('Harbor')->assertDontSeeHtml('/icon?v=');

        $project = setIcon($this->project);

        Livewire::test(Board::class)->assertSeeHtmlInOrder(['data-color="teal"', '<img src="'.e($project->iconUrl()).'" alt=""', 'Harbor']);
    });

    it('needs no more queries for more cards with icons', function () {
        $queries = function (): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            Livewire::test(Board::class);

            return count(DB::getQueryLog());
        };
        setIcon($this->project);
        $first = Card::factory()->for($this->project)->create();
        $few = $queries();
        Card::factory()->count(5)->for($first->list, 'list')->for($this->project)->create();

        expect($queries())->toBe($few);
    });

    it('uploads and removes it in the form, without saving or losing the rest', function () {
        $page = Livewire::test(ListProjects::class)
            ->mountAction(TestAction::make('edit')->table($this->project))
            ->assertMountedActionModalSee('Upload icon')->assertMountedActionModalDontSee('Remove icon')->assertMountedActionModalSee(ICON_LIMITS)
            ->setActionData(['name' => 'Not saved yet']);

        uploadIcon($this->user, $this->project, png())->assertCreated();
        $page->call('$refresh')
            ->assertMountedActionModalSee('Replace icon')
            ->assertMountedActionModalSee('Remove icon')
            ->assertSchemaStateSet(['name' => 'Not saved yet'])
            ->call('removeIcon', $this->project->id)
            ->assertMountedActionModalSee('Upload icon')->assertMountedActionModalDontSee('Remove icon')
            ->assertSchemaStateSet(['name' => 'Not saved yet']);

        expect($this->project->fresh())->name->toBe('Harbor')->icon_path->toBeNull();
    });
});

it('goes through the migration and back with addresses in the table', function () {
    $migration = require database_path('migrations/2026_12_29_000002_add_project_icons.php');
    $card = Card::factory()->for($this->project)->create();
    $forCard = toolAnswer($this->secret, 'start_upload', ['card' => $card->key, 'name' => 'a.txt'])['upload']['url'];
    ($this->startUpload)();
    $attachments = Attachment::count();

    $migration->down();
    expect(DB::table('file_addresses')->pluck('card_id')->all())->toBe([$card->id])
        ->and(Schema::hasColumn('projects', 'icon_path'))->toBeFalse();

    $migration->up();
    putFile($forCard)->assertCreated();
    putFile(($this->startUpload)(), png())->assertCreated();
    expect(Attachment::count())->toBe($attachments + 1);
    $card->forceDelete();
    $this->project->delete();
    expect(FileAddress::whereNotNull('project_id')->count())->toBe(0);
})->skip(fn (): bool => DB::getDriverName() === 'mysql', 'Changing a table ends the transaction that tidies up after a test on MySQL.');
