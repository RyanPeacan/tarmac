<?php

declare(strict_types=1);

use App\Enums\Color;
use App\Filament\Resources\Labels\Pages\ListLabels;
use App\Models\Card;
use App\Models\Label;
use App\Models\Project;
use App\Models\User;
use Filament\Actions\Testing\TestAction;

use function Pest\Laravel\actingAs;
use function Pest\Livewire\livewire;

it('creates, edits and deletes a label', function () {
    actingAs(User::factory()->create());

    livewire(ListLabels::class)
        ->callAction('create', ['name' => 'bug', 'color' => 'red'])
        ->assertHasNoFormErrors();
    $label = Label::sole();
    expect($label)->name->toBe('bug')->color->toBe(Color::Red);

    livewire(ListLabels::class)
        ->callAction(TestAction::make('edit')->table($label), ['name' => 'Bug', 'color' => 'orange'])
        ->assertHasNoFormErrors();
    expect($label->fresh())->name->toBe('Bug')->color->toBe(Color::Orange);

    livewire(ListLabels::class)->callAction(TestAction::make('delete')->table($label));
    expect(Label::count())->toBe(0);
});

it('explains a name that is taken', function () {
    actingAs(User::factory()->create());
    Label::factory()->create(['name' => 'Needs design']);
    $label = Label::factory()->create(['name' => 'bug']);
    $error = ['name' => 'A label with this name already exists.'];

    livewire(ListLabels::class)
        ->callAction('create', ['name' => ' needs  DESIGN', 'color' => 'red'])
        ->assertHasFormErrors($error);
    livewire(ListLabels::class)
        ->callAction(TestAction::make('edit')->table($label), ['name' => 'needs design', 'color' => 'red'])
        ->assertHasFormErrors($error);

    expect(Label::count())->toBe(2)->and($label->fresh()->name)->toBe('bug');
});

it('refuses a name of invisible characters', function () {
    actingAs(User::factory()->create());

    livewire(ListLabels::class)
        ->callAction('create', ['name' => "\u{200B}\u{3164}", 'color' => 'red'])
        ->assertHasFormErrors(['name']);

    expect(Label::count())->toBe(0);
});

it('counts only the cards a limited person can see, and keeps labels as they are', function () {
    $label = Label::factory()->create();
    $mine = Project::factory()->create();
    $label->cards()->attach([
        Card::factory()->for($mine)->create()->id,
        Card::factory()->for(Project::factory())->create()->id,
        Card::factory()->create()->id,
    ]);

    actingAs(User::factory()->create());
    livewire(ListLabels::class)->assertTableColumnStateSet('cards_count', 3, $label);

    $limited = User::factory()->create();
    $limited->limitedProjects()->attach($mine);
    $limited->forceFill(['has_project_limits' => true])->save();
    actingAs($limited);

    livewire(ListLabels::class)
        ->assertTableColumnStateSet('cards_count', 1, $label)
        ->assertActionHidden(TestAction::make('edit')->table($label))
        ->assertActionHidden(TestAction::make('delete')->table($label));
});
