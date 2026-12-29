<?php

declare(strict_types=1);

namespace App\Filament\Resources\Webhooks;

use App\Actions\Webhooks\DeleteWebhook;
use App\Actions\Webhooks\PauseWebhook;
use App\Actions\Webhooks\ResumeWebhook;
use App\Actions\Webhooks\SendTest;
use App\Actions\Webhooks\UpdateWebhook;
use App\Enums\DeliveryStatus;
use App\Exceptions\InvalidWebhookAddressException;
use App\Filament\Concerns\IsForAdmins;
use App\Filament\Concerns\IsFoundByName;
use App\Filament\Concerns\RunsActions;
use App\Filament\Forms\ConfirmPasswordInput;
use App\Filament\Forms\ProjectLimitFields;
use App\Filament\Forms\TextWithLink;
use App\Filament\Resources\BoardLists\BoardListResource;
use App\Filament\Resources\Webhooks\Pages\ListDeliveries;
use App\Filament\Resources\Webhooks\Pages\ListWebhooks;
use App\Models\Agent;
use App\Models\BoardList;
use App\Models\Webhook;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WebhookResource extends Resource
{
    use IsForAdmins, IsFoundByName, RunsActions;

    protected static ?string $model = Webhook::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBolt;

    protected static ?int $navigationSort = 8;

    protected static ?int $globalSearchSort = 3;

    /**
     * @return Builder<Webhook>
     */
    public static function getEloquentQuery(): Builder
    {
        return Webhook::query()->with(['lists', 'agents', 'limitedProjects', 'latestDelivery']);
    }

    /**
     * Without what only the table shows, because it runs while someone types.
     *
     * @return Builder<Webhook>
     */
    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return Webhook::query();
    }

    /**
     * How many Tarmac paused because they kept failing.
     */
    public static function getNavigationBadge(): ?string
    {
        $count = Webhook::query()->whereNotNull('pause_reason')->count();

        return $count === 0 ? null : (string) $count;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): string
    {
        return 'Paused because they kept failing';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Webhook')
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (Webhook $record): string => $record->host().($record->includes_text ? ' · with card text' : ''))
                    ->extraAttributes(['class' => 'has-mono-description'])
                    ->width('24%')
                    ->wrap()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('lists.name')
                    ->label('Lists')
                    ->placeholder('None')
                    ->wrap(),
                TextColumn::make('agents.name')
                    ->label('Agents')
                    ->placeholder('None')
                    ->wrap(),
                TextColumn::make('projects')
                    ->state(fn (Webhook $record): string => $record->has_project_limits
                        ? $record->limitedProjects->pluck('name')->implode(', ') ?: 'No projects'
                        : 'All projects')
                    ->wrap(),
                TextColumn::make('status')
                    ->state(fn (Webhook $record): string => self::status($record)[0])
                    ->badge()
                    ->color(fn (Webhook $record): string => self::status($record)[1])
                    ->description(fn (Webhook $record): ?string => $record->pause_reason)
                    ->wrap(),
                TextColumn::make('latestDelivery.created_at')
                    ->label('Last delivery')
                    ->state(fn (Webhook $record): ?string => $record->latestDelivery === null
                        ? null
                        : Str::ucfirst($record->latestDelivery->created_at->diffForHumans()))
                    ->description(fn (Webhook $record): ?string => $record->latestDelivery?->outcome())
                    ->placeholder('Never')
                    ->wrap(),
            ])
            ->searchPlaceholder('Search webhooks')
            ->defaultSort('name')
            ->stackedOnMobile()
            ->paginated([25])
            ->recordAction(null)
            ->emptyStateHeading(fn (ListWebhooks $livewire): string => filled($livewire->getTableSearch()) ? 'No webhooks match your search' : 'No webhooks yet')
            ->emptyStateDescription(fn (ListWebhooks $livewire): ?string => filled($livewire->getTableSearch()) ? null : 'Add one to wake an agent when a card lands in a list or someone comments.')
            ->recordActions([
                Action::make('deliveries')
                    ->link()
                    ->color('gray')
                    ->url(fn (Webhook $record): string => self::getUrl('deliveries', ['record' => $record])),
                self::editAction(),
                ActionGroup::make([
                    self::testAction()->icon(Heroicon::OutlinedPaperAirplane),
                    self::pauseAction()->icon(Heroicon::OutlinedPause),
                    self::resumeAction()->icon(Heroicon::OutlinedPlay),
                    self::deleteAction(),
                ])->label(fn (Webhook $record): string => "Actions for {$record->name}"),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWebhooks::route('/'),
            'deliveries' => ListDeliveries::route('/{record}/deliveries'),
        ];
    }

    /**
     * @return list<Component>
     */
    public static function fields(): array
    {
        return [
            TextInput::make('name')
                ->placeholder('Such as Wake Builder')
                ->required()
                ->maxLength(255),
            TextInput::make('address')
                ->placeholder('https://agents.example.com/hooks/builder')
                ->helperText(fn (?Webhook $record): string => $record === null
                    ? 'Where Tarmac sends the events. It has to start with https://.'
                    : 'Changing it makes a new secret, and the old one stops working.')
                ->required()
                ->maxLength(2048)
                ->autocomplete(false)
                ->extraAttributes(['class' => 'is-mono'])
                ->live(onBlur: true),
            CheckboxList::make('lists')
                ->options(fn (): array => BoardList::query()->ordered()->pluck('name', 'id')->all())
                ->helperText(fn (): HtmlString => new TextWithLink('Each list also has switches of its own for what it sends.', 'Open Lists', BoardListResource::getUrl()))
                ->columns(2),
            CheckboxList::make('agents')
                ->options(fn (): array => Agent::query()->orderBy('name')->pluck('name', 'id')->all())
                ->helperText('The agents this webhook wakes. It gets the comments on every card they watch in the projects below.')
                ->visible(fn (): bool => Agent::query()->exists())
                ->columns(2),
            ...ProjectLimitFields::make('Projects it is told about', 'Cards from other projects, and cards without one, are not sent.'),
            Toggle::make('includes_text')
                ->label('Include card text')
                ->helperText('Also sends the title of the card and the text of the comment, for services that can’t read them over MCP.'),
            ConfirmPasswordInput::make()
                ->visible(fn (Get $get, ?Webhook $record): bool => $record?->address !== $get('address')),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  Closure(array{name: string, address: string, listIds: list<int>, agentIds: list<int>, projectIds: list<int>|null, includesText: bool}): Webhook  $save
     */
    public static function save(array $data, Closure $save): Webhook
    {
        $ids = fn (string $field): array => array_values(array_map(intval(...), $data[$field] ?? []));

        try {
            return $save([
                'name' => $data['name'],
                'address' => $data['address'],
                'listIds' => $ids('lists'),
                'agentIds' => $ids('agents'),
                'projectIds' => ProjectLimitFields::ids($data),
                'includesText' => $data['includes_text'],
            ]);
        } catch (InvalidWebhookAddressException $exception) {
            throw ValidationException::withMessages(['mountedActions.0.data.address' => $exception->getMessage()]);
        }
    }

    private static function editAction(): Action
    {
        return Action::make('edit')
            ->button()
            ->color('gray')
            ->authorize('update')
            ->modalHeading('Edit webhook')
            ->modalDescription(fn (Webhook $record): string => $record->name)
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Save webhook')
            ->fillForm(fn (Webhook $record): array => [
                'name' => $record->name,
                'address' => $record->address,
                'lists' => $record->lists->modelKeys(),
                'agents' => $record->agents->modelKeys(),
                'project_scope' => $record->has_project_limits ? 'selected' : 'all',
                'projects' => $record->limitedProjects->modelKeys(),
                'includes_text' => $record->includes_text,
            ])
            ->schema(self::fields())
            ->action(function (Webhook $record, array $data, ListWebhooks $livewire, UpdateWebhook $updateWebhook): void {
                $webhook = self::save($data, fn (array $changes): Webhook => $updateWebhook->handle(self::actor(), $record, ...$changes));

                if ($webhook->wasChanged('address')) {
                    $livewire->showSecret($webhook->secret);
                } else {
                    self::notifyDone('Webhook saved');
                }
            });
    }

    public static function testAction(): Action
    {
        return Action::make('test')
            ->label('Send test')
            ->authorize('update')
            ->action(function (Webhook $record, SendTest $sendTest, ListWebhooks|ListDeliveries $livewire): void {
                $sendTest->handle(self::actor(), $record);
                self::notifyDone('Test sent. Its result shows in the deliveries.');

                if ($livewire instanceof ListWebhooks) {
                    $livewire->redirect(self::getUrl('deliveries', ['record' => $record]));
                }
            });
    }

    public static function pauseAction(): Action
    {
        return Action::make('pause')
            ->authorize('update')
            ->visible(fn (Webhook $record): bool => ! $record->isPaused())
            ->requiresConfirmation()
            ->modalHeading(fn (Webhook $record): string => "Pause {$record->name}?")
            ->modalDescription('Cards that land and comments made meanwhile are not sent to it, not even later. The deliveries still waiting are not sent either.')
            ->modalSubmitActionLabel('Pause webhook')
            ->action(function (Webhook $record, PauseWebhook $pauseWebhook, ListWebhooks|ListDeliveries $livewire): void {
                $pauseWebhook->handle(self::actor(), $record);
                $record->refresh();
                self::notifyDone("{$record->name} paused");
                self::refreshNavigation($livewire);
            });
    }

    public static function resumeAction(): Action
    {
        return Action::make('resume')
            ->authorize('update')
            ->visible(fn (Webhook $record): bool => $record->isPaused())
            ->action(function (Webhook $record, ResumeWebhook $resumeWebhook, ListWebhooks|ListDeliveries $livewire): void {
                $resumeWebhook->handle(self::actor(), $record);
                $record->refresh();
                self::notifyDone("{$record->name} resumed");
                self::refreshNavigation($livewire);
            });
    }

    private static function deleteAction(): Action
    {
        return Action::make('delete')
            ->label('Delete webhook')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->authorize('delete')
            ->requiresConfirmation()
            ->modalHeading(fn (Webhook $record): string => "Delete {$record->name}?")
            ->modalDescription('Its deliveries are deleted too, and the ones still waiting are never sent.')
            ->modalSubmitActionLabel('Delete webhook')
            ->action(function (Webhook $record, DeleteWebhook $deleteWebhook, ListWebhooks $livewire): void {
                $deleteWebhook->handle(self::actor(), $record);
                self::notifyDone("{$record->name} deleted");
                self::refreshNavigation($livewire);
            });
    }

    private static function refreshNavigation(ListWebhooks|ListDeliveries $livewire): void
    {
        $livewire->dispatch('refresh-topbar');
        $livewire->dispatch('refresh-sidebar');
    }

    /**
     * @return array{string, string} The label and its colour.
     */
    private static function status(Webhook $webhook): array
    {
        $last = $webhook->latestDelivery;

        return match (true) {
            $webhook->pause_reason !== null => ['Paused', 'danger'],
            $webhook->isPaused() => ['Paused', 'gray'],
            $webhook->failures > 0 => ['Failing', 'warning'],
            $last === null => ['Not used yet', 'gray'],
            $last->status === DeliveryStatus::Failed => ['Failing', 'warning'],
            $last->status === DeliveryStatus::Delivered => ['Working', 'success'],
            $last->attempts > 0 => ['Retrying', 'warning'],
            default => ['Waiting', 'gray'],
        };
    }
}
