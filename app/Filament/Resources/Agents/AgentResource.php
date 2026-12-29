<?php

declare(strict_types=1);

namespace App\Filament\Resources\Agents;

use App\Actions\Agents\SaveAgent;
use App\Exceptions\AgentExistsException;
use App\Filament\Concerns\IsForAdmins;
use App\Filament\Concerns\IsFoundByName;
use App\Filament\Concerns\RunsActions;
use App\Filament\Forms\ColorPicker;
use App\Filament\Resources\Agents\Pages\ListAgents;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\Card;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AgentResource extends Resource
{
    use IsForAdmins;
    use IsFoundByName;
    use RunsActions;

    protected static ?string $model = Agent::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCpuChip;

    protected static ?int $navigationSort = 6;

    protected static ?int $globalSearchSort = 2;

    /**
     * @return Builder<Agent>
     */
    public static function getEloquentQuery(): Builder
    {
        return Agent::query()
            ->with(['mcpClients' => fn ($clients) => $clients->active()])
            ->withCount(['claimedCards' => self::onlyClaimed(...)])
            ->addSelect(['last_active_at' => Activity::query()
                ->selectRaw('max(created_at)')
                ->where('actor_type', 'agent')
                ->whereColumn('actor_id', 'agents.id')])
            ->withCasts(['last_active_at' => 'datetime']);
    }

    /**
     * Without what only the table shows, because it runs while someone types.
     *
     * @return Builder<Agent>
     */
    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return Agent::query();
    }

    /**
     * @param  Builder<Card>  $query
     */
    private static function onlyClaimed(Builder $query): void
    {
        $query->claimed();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Agent')
                    ->weight(FontWeight::SemiBold)
                    ->extraAttributes(fn (Agent $record): array => ['class' => 'has-dot', 'data-color' => $record->color->value])
                    ->searchable()
                    ->sortable(),
                TextColumn::make('description')
                    ->placeholder('None')
                    ->wrap(),
                TextColumn::make('mcpClients.name')
                    ->label('Tokens covering it')
                    ->badge()
                    ->color('gray')
                    ->wrap()
                    ->placeholder('No active tokens'),
                TextColumn::make('last_active')
                    ->state(self::lastActive(...))
                    ->badge(self::isWorking(...))
                    ->color(fn (Agent $record): ?string => self::isWorking($record) ? 'info' : null),
            ])
            ->searchPlaceholder('Search agents')
            ->defaultSort('name')
            ->stackedOnMobile()
            ->paginated([25])
            ->recordAction(null)
            ->emptyStateHeading(fn (ListAgents $livewire): string => filled($livewire->getTableSearch()) ? 'No agents match your search' : 'No agents yet')
            ->emptyStateDescription(fn (ListAgents $livewire): ?string => filled($livewire->getTableSearch()) ? null : 'Add one, then make a token it can connect with.')
            ->recordActions([self::editAction()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAgents::route('/'),
        ];
    }

    /**
     * @return list<Component>
     */
    public static function fields(): array
    {
        return [
            TextInput::make('name')
                ->required()
                ->maxLength(255)
                ->helperText('Agents give this name when they make a change.'),
            ColorPicker::make(),
            Textarea::make('description')
                ->rows(3)
                ->maxLength(1000)
                ->helperText('What it does. The agent can read this too.'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function save(Agent $agent, array $data): void
    {
        try {
            app(SaveAgent::class)->handle(self::actor(), $agent, $data['name'], $data['color'], $data['description']);
        } catch (AgentExistsException $exception) {
            throw ValidationException::withMessages(['mountedActions.0.data.name' => $exception->getMessage()]);
        }
    }

    private static function editAction(): Action
    {
        return Action::make('edit')
            ->button()
            ->color('gray')
            ->authorize('update')
            ->modalHeading('Edit agent')
            ->modalDescription(fn (Agent $record): string => $record->name)
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Save changes')
            ->fillForm(fn (Agent $record): array => $record->only(['name', 'color', 'description']))
            ->schema(self::fields())
            ->action(function (Agent $record, array $data): void {
                self::save($record, $data);
                self::notifyDone('Agent saved');
            });
    }

    private static function isWorking(Agent $agent): bool
    {
        return $agent->getAttribute('claimed_cards_count') > 0;
    }

    private static function lastActive(Agent $record): string
    {
        if (self::isWorking($record)) {
            return 'Active now · '.Str::plural('card', (int) $record->getAttribute('claimed_cards_count'), prependCount: true);
        }

        $lastActive = $record->getAttribute('last_active_at');

        return $lastActive instanceof Carbon ? Str::ucfirst($lastActive->diffForHumans()) : 'Never';
    }
}
