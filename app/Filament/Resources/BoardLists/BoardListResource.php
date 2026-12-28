<?php

declare(strict_types=1);

namespace App\Filament\Resources\BoardLists;

use App\Actions\Lists\DeleteList;
use App\Actions\Lists\ReorderLists;
use App\Actions\Lists\UpdateList;
use App\Enums\Color;
use App\Exceptions\ListNotEmptyException;
use App\Exceptions\ListsChangedException;
use App\Filament\Concerns\IsForAdmins;
use App\Filament\Concerns\RunsActions;
use App\Filament\Forms\ColorPicker;
use App\Filament\Forms\TextWithLink;
use App\Filament\Resources\BoardLists\Pages\ListBoardLists;
use App\Filament\Resources\Webhooks\WebhookResource;
use App\Models\BoardList;
use App\Models\Card;
use App\Models\Webhook;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

class BoardListResource extends Resource
{
    use IsForAdmins, RunsActions;

    private const string NO_WEBHOOK = 'No webhook covers it';

    protected static ?string $model = BoardList::class;

    protected static ?string $slug = 'lists';

    protected static ?string $modelLabel = 'list';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static ?int $navigationSort = 5;

    /**
     * Everyone sees lists on the board. This screen is for changing them.
     */
    public static function canAccess(): bool
    {
        return Gate::allows('reorder', BoardList::class);
    }

    /**
     * @return Builder<BoardList>
     */
    public static function getEloquentQuery(): Builder
    {
        return BoardList::query()->withCount(['cards' => function (Builder $cards): void {
            /** @var Builder<Card> $cards */
            $cards->onBoard();
        }])->withExists(['webhooks as has_webhook' => function (Builder $webhooks): void {
            /** @var Builder<Webhook> $webhooks */
            $webhooks->active();
        }]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('List')
                    ->weight(FontWeight::SemiBold)
                    ->extraAttributes(fn (BoardList $record): array => ['class' => 'has-dot', 'data-color' => $record->color->value]),
                TextColumn::make('cards_count')
                    ->label('Cards'),
                TextColumn::make('is_finished')
                    ->label('Behaviour')
                    ->state(self::behaviour(...))
                    ->placeholder('None')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Finished' => 'success',
                        self::NO_WEBHOOK => 'warning',
                        default => 'info',
                    })
                    ->wrap(),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy('position')->orderBy('id'))
            ->reorderable('position')
            ->reorderRecordsTriggerAction(fn (Action $action, bool $isReordering): Action => $action
                ->button()
                ->label($isReordering ? 'Done' : 'Reorder'))
            ->stackedOnMobile()
            ->paginated(false)
            ->recordAction(null)
            ->emptyStateHeading('No lists')
            ->recordActions([
                self::editAction()->button()->color('gray'),
                ActionGroup::make([
                    self::shiftAction('moveUp', 'Move up', Heroicon::ArrowUp, -1),
                    self::shiftAction('moveDown', 'Move down', Heroicon::ArrowDown, 1),
                    self::deleteAction(),
                ])->tooltip('More actions'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBoardLists::route('/'),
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
                ->maxLength(255),
            ColorPicker::make(),
            Toggle::make('is_finished')
                ->label('Cards here are finished')
                ->helperText('Cards that wait for one of these can go ahead.'),
            Toggle::make('sends_landing_webhooks')
                ->label('Send a webhook when a card lands here')
                ->helperText('A blocked card waits until its last blocker is finished.')
                ->live(),
            TextInput::make('resend_minutes')
                ->label('Send again until an agent claims the card')
                ->prefix('Every')
                ->suffix('minutes')
                ->integer()
                ->minValue(1)
                ->maxValue(10_080)
                ->helperText('Leave it empty to send once. Webhooks pause for a card after '.config()->integer('tarmac.card_webhook_limit').' deliveries in 24 hours.')
                ->visible(fn (Get $get): bool => (bool) $get('sends_landing_webhooks')),
            Toggle::make('sends_comment_webhooks')
                ->label('Send a webhook when someone comments on a card here')
                ->helperText('Agents that watch a card are woken either way.')
                ->live(),
            Callout::make('Nothing is sent for this list yet')
                ->description(fn (): HtmlString => new TextWithLink('No working webhook covers this list.', 'Open Webhooks', WebhookResource::getUrl()))
                ->warning()
                ->visible(fn (Get $get, ?BoardList $record): bool => ($get('sends_landing_webhooks') || $get('sends_comment_webhooks')) && ! $record?->webhooks()->active()->exists()),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string, color: Color, isFinished: bool, sendsLandingWebhooks: bool, resendMinutes: int|null, sendsCommentWebhooks: bool}
     */
    public static function arguments(array $data): array
    {
        return [
            'name' => $data['name'],
            'color' => $data['color'],
            'isFinished' => $data['is_finished'],
            'sendsLandingWebhooks' => $data['sends_landing_webhooks'],
            'resendMinutes' => filled($data['resend_minutes'] ?? null) ? (int) $data['resend_minutes'] : null,
            'sendsCommentWebhooks' => $data['sends_comment_webhooks'],
        ];
    }

    public static function editAction(): Action
    {
        return Action::make('edit')
            ->authorize('update')
            ->modalHeading('Edit list')
            ->modalDescription(fn (BoardList $record): string => $record->name)
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Save list')
            ->fillForm(fn (BoardList $record): array => $record->only(['name', 'color', 'is_finished', 'sends_landing_webhooks', 'sends_comment_webhooks', 'resend_minutes']))
            ->schema(self::fields())
            ->action(function (BoardList $record, array $data, UpdateList $updateList): void {
                $updateList->handle(self::actor(), $record, ...self::arguments($data));
                self::notifyDone('List saved');
            });
    }

    public static function deleteAction(): Action
    {
        return Action::make('delete')
            ->label('Delete list')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->authorize('delete')
            ->requiresConfirmation()
            ->modalHeading(fn (BoardList $record): string => "Delete {$record->name}?")
            ->modalDescription(fn (BoardList $record): string => self::hasCards($record)
                ? 'Its cards move to the list you choose, archived and deleted ones too. Agents working on them lose their claims.'
                : 'It has no cards.')
            ->modalSubmitActionLabel('Delete list')
            ->schema([
                Select::make('destination')
                    ->label('Move its cards to')
                    ->options(fn (BoardList $record): Collection => BoardList::query()->whereKeyNot($record->id)->ordered()->pluck('name', 'id'))
                    ->native()
                    ->visible(fn (BoardList $record): bool => self::hasCards($record))
                    ->required(),
            ])
            ->action(function (BoardList $record, array $data, Action $action, DeleteList $deleteList): void {
                try {
                    $deleteList->handle(self::actor(), $record, BoardList::query()->whereKey($data['destination'] ?? null)->first());
                } catch (ListNotEmptyException $exception) {
                    self::notifyProblem('The list was not deleted', $exception->getMessage());
                    $action->halt();
                }

                self::notifyDone("{$record->name} deleted");
            });
    }

    /**
     * @param  list<int>  $ids  Every list, in the new order.
     */
    public static function reorder(array $ids): void
    {
        try {
            app(ReorderLists::class)->handle(self::actor(), $ids);
        } catch (ListsChangedException) {
            self::notifyProblem('The order was not saved', 'Someone else changed the lists. You now see the latest version.');
        }
    }

    private static function shiftAction(string $name, string $label, Heroicon $icon, int $by): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->authorize('update')
            ->action(function (BoardList $record) use ($by): void {
                $ids = BoardList::query()->ordered()->pluck('id')->all();
                $from = (int) array_search($record->id, $ids, true);
                $to = $from + $by;

                if (isset($ids[$to])) {
                    [$ids[$from], $ids[$to]] = [$ids[$to], $ids[$from]];
                    self::reorder(array_values($ids));
                }
            });
    }

    /**
     * @return list<string>
     */
    private static function behaviour(BoardList $record): array
    {
        return array_values(array_filter([
            $record->is_finished ? 'Finished' : null,
            match (true) {
                ! $record->sends_landing_webhooks => null,
                $record->resend_minutes === null => 'Sends webhooks',
                default => "Sends webhooks · every {$record->resend_minutes} min",
            },
            $record->sends_comment_webhooks ? 'Sends comments' : null,
            ($record->sends_landing_webhooks || $record->sends_comment_webhooks) && ! $record->getAttribute('has_webhook') ? self::NO_WEBHOOK : null,
        ]));
    }

    private static function hasCards(BoardList $list): bool
    {
        return $list->cards()->withTrashed()->exists();
    }
}
