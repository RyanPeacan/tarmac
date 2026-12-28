<?php

declare(strict_types=1);

namespace App\Filament\Resources\Activities;

use App\Enums\ActivityEvent;
use App\Enums\ActivityKind;
use App\Filament\Concerns\IsForAdmins;
use App\Filament\Resources\Activities\Pages\ListActivities;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ActivityResource extends Resource
{
    use IsForAdmins;

    protected static ?string $model = Activity::class;

    protected static ?string $slug = 'activity';

    protected static ?string $navigationLabel = 'Activity';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static ?int $navigationSort = 11;

    private const string SERVER = 'server';

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')
                    ->label('When')
                    ->since()
                    ->description(fn (Activity $record): string => $record->created_at->format('M j, H:i').' UTC'),
                TextColumn::make('actor_name')
                    ->label('Who')
                    ->state(fn (Activity $record): string => $record->actor_name ?? 'Server')
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (Activity $record): ?string => match (true) {
                        $record->actor_type !== 'agent' => $record->via === null ? null : "Via {$record->via}",
                        $record->via === null => 'Agent',
                        default => "Agent, via {$record->via}",
                    })
                    ->wrap()
                    ->searchable(),
                TextColumn::make('event')
                    ->label('Action')
                    ->description(fn (Activity $record): ?string => $record->detail())
                    ->wrap(),
                TextColumn::make('subject_name')
                    ->label('On')
                    ->state(fn (Activity $record): ?string => $record->event === ActivityEvent::ListsReordered ? null : $record->subject_name)
                    ->wrap()
                    ->searchable(),
            ])
            ->searchPlaceholder('Search card, name or project')
            ->filters([
                SelectFilter::make('who')
                    ->placeholder('All people and agents')
                    ->options(self::actors(...))
                    ->query(self::filterByActor(...)),
                SelectFilter::make('kind')
                    ->placeholder('All kinds')
                    ->options(ActivityKind::class)
                    ->query(fn (Builder $query, array $data) => $query->when(
                        ActivityKind::tryFrom((string) $data['value']),
                        fn (Builder $query, ActivityKind $kind) => $query->whereIn('event', $kind->events()),
                    )),
                SelectFilter::make('since')
                    ->placeholder('All time')
                    ->options(['1' => 'Last 24 hours', '7' => 'Last 7 days', '30' => 'Last 30 days'])
                    ->default('7')
                    ->query(fn (Builder $query, array $data) => $query->when(
                        (int) $data['value'],
                        fn (Builder $query, int $days) => $query->where('created_at', '>=', now()->subDays($days)),
                    )),
            ], layout: FiltersLayout::AboveContent)
            ->filtersFormColumns(3)
            ->deferFilters(false)
            ->hiddenFilterIndicators()
            ->defaultSort('id', 'desc')
            ->stackedOnMobile()
            ->paginated([25])
            ->emptyStateHeading('Nothing found')
            ->emptyStateDescription('Try a longer period or fewer filters.');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListActivities::route('/'),
        ];
    }

    /**
     * @return array<string, string|array<string, string>>
     */
    private static function actors(): array
    {
        $names = fn (string $model, string $type): array => $model::query()
            ->orderBy('name')
            ->pluck('name', 'id')
            ->mapWithKeys(fn (string $name, int $id): array => ["{$type}:{$id}" => $name])
            ->all();

        return array_filter([
            'People' => $names(User::class, 'user'),
            'Agents' => $names(Agent::class, 'agent'),
            self::SERVER => 'Server',
        ]);
    }

    /**
     * @param  Builder<Activity>  $query
     * @param  array{value: string|null}  $data
     */
    private static function filterByActor(Builder $query, array $data): void
    {
        if (blank($data['value'])) {
            return;
        }

        if ($data['value'] === self::SERVER) {
            $query->whereNull('actor_type');

            return;
        }

        [$type, $id] = explode(':', $data['value'], 2) + [1 => ''];

        $query->where(['actor_type' => $type, 'actor_id' => $id]);
    }
}
