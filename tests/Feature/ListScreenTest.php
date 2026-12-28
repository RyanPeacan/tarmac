<?php

declare(strict_types=1);

use App\Enums\Color;
use App\Enums\Role;
use App\Filament\Resources\BoardLists\Pages\ListBoardLists;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\User;
use Filament\Actions\Testing\TestAction;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

/**
 * @return list<string>
 */
function listNames(): array
{
    return BoardList::query()->ordered()->pluck('name')->all();
}

beforeEach(function () {
    [$this->one, $this->two, $this->three] = BoardList::factory()->count(3)->sequence(['name' => 'One'], ['name' => 'Two'], ['name' => 'Three'])->create();
    actingAs($this->admin = User::factory()->admin()->create());
});

it('keeps members off the Lists screen', function () {
    actingAs(User::factory()->create());

    get('/lists')->assertForbidden();
    livewire(ListBoardLists::class)->assertForbidden();
});

it('stops an open Lists screen when the admin is demoted', function () {
    $page = livewire(ListBoardLists::class)->assertOk();
    $this->admin->forceFill(['role' => Role::Member])->save();

    $page->call('reorderTable', [$this->three->id, $this->two->id, $this->one->id])->assertForbidden();

    expect(listNames())->toBe(['One', 'Two', 'Three']);
});

it('adds and edits a list', function () {
    livewire(ListBoardLists::class)
        ->callAction('create', ['name' => 'Done', 'color' => 'green', 'is_finished' => true])
        ->assertHasNoFormErrors()
        ->assertSee('Finished');
    expect(listNames())->toBe(['One', 'Two', 'Three', 'Done']);

    livewire(ListBoardLists::class)
        ->callAction(TestAction::make('edit')->table($this->one), ['name' => 'Backlog', 'color' => 'pink', 'is_finished' => true])
        ->assertHasNoFormErrors();
    expect($this->one->fresh())->name->toBe('Backlog')->color->toBe(Color::Pink)->is_finished->toBeTrue();
});

it('reorders lists by dragging and from the menu', function () {
    livewire(ListBoardLists::class)
        ->call('reorderTable', [(string) $this->three->id, (string) $this->one->id, (string) $this->two->id]);
    expect(listNames())->toBe(['Three', 'One', 'Two']);

    livewire(ListBoardLists::class)
        ->callAction(TestAction::make('moveUp')->table($this->two))
        ->callAction(TestAction::make('moveDown')->table($this->three))
        ->callAction(TestAction::make('moveUp')->table($this->two));
    expect(listNames())->toBe(['Two', 'Three', 'One']);
});

it('explains an order that is out of date', function () {
    livewire(ListBoardLists::class)
        ->call('reorderTable', [$this->two->id, $this->one->id])
        ->assertNotified('The order was not saved');

    expect(listNames())->toBe(['One', 'Two', 'Three']);
});

it('asks where the cards go before deleting a list', function () {
    $card = Card::factory()->for($this->one, 'list')->create();
    $trashed = Card::factory()->for($this->two, 'list')->create();
    $trashed->delete();

    livewire(ListBoardLists::class)
        ->callAction(TestAction::make('delete')->table($this->one))
        ->assertHasFormErrors(['destination' => 'required']);
    livewire(ListBoardLists::class)
        ->callAction(TestAction::make('delete')->table($this->one), ['destination' => $this->one->id])
        ->assertHasFormErrors(['destination']);
    livewire(ListBoardLists::class)
        ->callAction(TestAction::make('delete')->table($this->two))
        ->assertHasFormErrors(['destination' => 'required']);
    livewire(ListBoardLists::class)
        ->callAction(TestAction::make('delete')->table($this->one), ['destination' => $this->three->id])
        ->assertHasNoFormErrors();

    expect($card->fresh()->list_id)->toBe($this->three->id)->and(listNames())->toBe(['Two', 'Three']);
});

it('deletes an empty list without asking', function () {
    livewire(ListBoardLists::class)
        ->callAction(TestAction::make('delete')->table($this->two))
        ->assertHasNoFormErrors();

    expect(listNames())->toBe(['One', 'Three']);
});
