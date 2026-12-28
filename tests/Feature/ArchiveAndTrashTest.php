<?php

declare(strict_types=1);

use App\Filament\Resources\ArchivedCards\Pages\ListArchivedCards;
use App\Filament\Resources\TrashedCards\Pages\ListTrashedCards;
use App\Models\Card;
use App\Models\Project;
use App\Models\User;
use Filament\Actions\Testing\TestAction;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

it('lists archived cards, which anyone can find and restore', function () {
    actingAs(User::factory()->create());
    [$card, $other] = Card::factory()->count(2)->archived()->sequence(['title' => 'Harbor tides'], ['title' => 'Something else'])->create();
    $onBoard = Card::factory()->create();
    $trashed = Card::factory()->archived()->create();
    $trashed->delete();

    get('/archive')->assertOk()->assertSee(url("/cards/{$card->key}"));
    livewire(ListArchivedCards::class)
        ->assertCanSeeTableRecords([$card, $other])
        ->assertCanNotSeeTableRecords([$onBoard, $trashed])
        ->searchTable('TIDES')
        ->assertCanSeeTableRecords([$card])
        ->assertCanNotSeeTableRecords([$other])
        ->searchTable($other->key)
        ->assertCanSeeTableRecords([$other])
        ->searchTable('zzz')
        ->assertSee('No cards match your search')
        ->searchTable()
        ->callAction(TestAction::make('restore')->table($card))
        ->assertNotified("{$card->key} restored to {$card->list->name}")
        ->assertCanNotSeeTableRecords([$card]);

    expect($card->fresh()->isOnBoard())->toBeTrue();
});

it('shows a limited person only archived cards in their projects', function () {
    [$mine, $other] = Project::factory()->count(2)->create();
    $visible = Card::factory()->archived()->for($mine)->create();
    $hidden = Card::factory()->archived()->for($other)->create();
    $noProject = Card::factory()->archived()->create();
    actingAs(limitedTo($mine));

    livewire(ListArchivedCards::class)
        ->assertCanSeeTableRecords([$visible])
        ->assertCanNotSeeTableRecords([$hidden, $noProject])
        ->searchTable($hidden->key)
        ->assertCanNotSeeTableRecords([$hidden]);
});

it('offers no restore while the project is archived', function () {
    actingAs(User::factory()->create());
    $card = Card::factory()->archived()->for(Project::factory()->archived())->create();

    livewire(ListArchivedCards::class)->assertActionHidden(TestAction::make('restore')->table($card));
});

it('keeps members out of the trash', function () {
    actingAs(User::factory()->create());

    get('/trash')->assertForbidden();
    get('/archive')->assertOk()->assertDontSee(url('/trash'));
    livewire(ListTrashedCards::class)->assertForbidden();
});

it('lets admins restore deleted cards or delete them for good', function () {
    actingAs(User::factory()->admin()->create());
    [$restored, $purged, $kept] = Card::factory()->count(3)->create();
    $restored->delete();
    $this->travelTo(now()->subDays(28), fn () => $purged->delete());

    livewire(ListTrashedCards::class)
        ->assertCanSeeTableRecords([$restored, $purged])
        ->assertCanNotSeeTableRecords([$kept])
        ->assertSeeInOrder(['Gone for good in 30 days', 'Gone for good in 2 days'])
        ->callAction(TestAction::make('restore')->table($restored))
        ->callAction(TestAction::make('deleteForGood')->table($purged))
        ->assertNotified("{$purged->key} deleted for good");

    expect($restored->fresh()->isOnBoard())->toBeTrue()->and(Card::withTrashed()->find($purged->id))->toBeNull();
    get("/cards/{$purged->key}")->assertNotFound();
});
