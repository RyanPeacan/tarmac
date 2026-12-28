<?php

declare(strict_types=1);

namespace App\Filament\Resources\Tokens;

use App\Actions\Tokens\ReplaceToken;
use App\Actions\Tokens\RevokeToken;
use App\Actions\Tokens\UpdateToken;
use App\Enums\TokenLifetime;
use App\Filament\Concerns\IsForAdmins;
use App\Filament\Concerns\RunsActions;
use App\Filament\Forms\ConfirmPasswordInput;
use App\Filament\Resources\Agents\AgentResource;
use App\Filament\Resources\Projects\ProjectResource;
use App\Filament\Resources\Tokens\Pages\ListTokens;
use App\Models\Agent;
use App\Models\McpClient;
use App\Models\Project;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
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

class TokenResource extends Resource
{
    use IsForAdmins;
    use RunsActions;

    protected static ?string $model = McpClient::class;

    protected static ?string $slug = 'tokens';

    protected static ?string $modelLabel = 'token';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static ?int $navigationSort = 7;

    private const int WARN_DAYS_BEFORE_EXPIRY = 14;

    /**
     * @return Builder<McpClient>
     */
    public static function getEloquentQuery(): Builder
    {
        return McpClient::query()->with(['token', 'agents', 'limitedProjects']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Token')
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (McpClient $record): string => config()->string('sanctum.token_prefix')."…{$record->token?->hint}")
                    ->extraAttributes(['class' => 'has-mono-description'])
                    ->searchable()
                    ->sortable(),
                TextColumn::make('agents.name')
                    ->label('Agents')
                    ->wrap(),
                TextColumn::make('projects')
                    ->state(self::projects(...))
                    ->wrap(),
                TextColumn::make('access')
                    ->state(fn (McpClient $record): string => $record->accessLabel())
                    ->badge()
                    ->color(fn (McpClient $record): string => $record->is_read_only ? 'gray' : 'warning'),
                TextColumn::make('last_used')
                    ->state(fn (McpClient $record): string => Str::ucfirst($record->token?->last_used_at?->diffForHumans() ?? 'Never'))
                    ->description(fn (McpClient $record): ?string => $record->token?->last_used_ip)
                    ->wrap()
                    ->extraAttributes(['class' => 'has-mono-description']),
                TextColumn::make('expiry')
                    ->state(self::expiry(...))
                    ->badge(fn (McpClient $record): bool => self::expiryColor($record) !== null)
                    ->color(self::expiryColor(...)),
            ])
            ->searchPlaceholder('Search tokens')
            ->defaultSort('name')
            ->stackedOnMobile()
            ->paginated([25])
            ->recordAction(null)
            ->emptyStateHeading(fn (ListTokens $livewire): string => match (true) {
                filled($livewire->getTableSearch()) => 'No tokens match your search',
                $livewire->activeTab === 'expired' => 'No expired tokens',
                $livewire->activeTab === 'active' => 'No active tokens',
                default => 'No tokens yet',
            })
            ->emptyStateDescription(fn (ListTokens $livewire): ?string => filled($livewire->getTableSearch()) || $livewire->activeTab === 'expired'
                ? null
                : 'An agent needs one to connect.')
            ->recordActions([
                ActionGroup::make([
                    self::editAction(),
                    self::replaceAction(),
                    self::revokeAction(),
                ])->label(fn (McpClient $record): string => "Actions for {$record->name}"),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTokens::route('/'),
        ];
    }

    /**
     * @return list<Component>
     */
    public static function fields(): array
    {
        return [
            TextInput::make('name')
                ->label('Token name')
                ->placeholder('Such as Builder CI')
                ->helperText('Shown next to what agents do with it.')
                ->required()
                ->maxLength(255),
            CheckboxList::make('agents')
                ->label('Agents covered')
                ->options(fn (): array => Agent::query()->orderBy('name')->pluck('name', 'id')->all())
                ->helperText(fn (CheckboxList $component): string|HtmlString => $component->getOptions() === []
                    ? self::addFirst('There are no agents yet.', 'Add an agent', AgentResource::getUrl())
                    : 'With more than one, the agent says which it is each time it changes something.')
                ->columns(2)
                ->required(),
            Radio::make('project_scope')
                ->label('Projects')
                ->options(['all' => 'All projects', 'selected' => 'Selected projects'])
                ->descriptions([
                    'all' => 'Includes future projects, and cards without a project.',
                    'selected' => 'Hides every other project, and cards without a project.',
                ])
                ->default('all')
                ->required()
                ->live(),
            CheckboxList::make('projects')
                ->label('Projects it can see')
                ->options(fn (): array => Project::query()->orderBy('name')->pluck('name', 'id')->all())
                ->helperText(fn (CheckboxList $component): ?HtmlString => $component->getOptions() === []
                    ? self::addFirst('There are no projects yet.', 'Add a project', ProjectResource::getUrl())
                    : null)
                ->columns(2)
                ->required()
                ->visible(fn (Get $get): bool => $get('project_scope') === 'selected'),
            Select::make('access')
                ->label('Access level')
                ->options(['full' => 'Full access', 'read' => 'Read-only'])
                ->default('full')
                ->selectablePlaceholder(false)
                ->required(),
        ];
    }

    private static function addFirst(string $problem, string $label, string $url): HtmlString
    {
        return new HtmlString(e($problem).' <a href="'.e($url).'" class="fi-link">'.e($label).'</a>');
    }

    public static function lifetimeField(): Select
    {
        return Select::make('lifetime')
            ->label('Expires after')
            ->options(TokenLifetime::class)
            ->default(TokenLifetime::Year)
            ->selectablePlaceholder(false)
            ->required();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string, agentIds: list<int>, projectIds: list<int>|null, isReadOnly: bool}
     */
    public static function arguments(array $data): array
    {
        return [
            'name' => $data['name'],
            'agentIds' => array_values(array_map(intval(...), $data['agents'])),
            'projectIds' => $data['project_scope'] === 'all' ? null : array_values(array_map(intval(...), $data['projects'])),
            'isReadOnly' => $data['access'] === 'read',
        ];
    }

    private static function editAction(): Action
    {
        return Action::make('edit')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->authorize('update')
            ->modalHeading('Edit token')
            ->modalDescription('Changes apply from the next call. The token itself stays the same.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Save changes')
            ->fillForm(fn (McpClient $record): array => [
                'name' => $record->name,
                'agents' => $record->agents->modelKeys(),
                'project_scope' => $record->has_project_limits ? 'selected' : 'all',
                'projects' => $record->limitedProjects->modelKeys(),
                'access' => $record->is_read_only ? 'read' : 'full',
            ])
            ->schema([...self::fields(), ConfirmPasswordInput::make()])
            ->action(function (McpClient $record, array $data, UpdateToken $updateToken): void {
                $updateToken->handle(self::actor(), $record, ...self::arguments($data));
                self::notifyDone('Token saved');
            });
    }

    private static function replaceAction(): Action
    {
        return Action::make('replace')
            ->icon(Heroicon::OutlinedArrowPath)
            ->authorize('replace')
            ->modalHeading(fn (McpClient $record): string => "Replace {$record->name}?")
            ->modalDescription('You get a new token with the same agents, projects and access. The old one stops working at once.')
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel('Replace token')
            ->schema([self::lifetimeField(), ConfirmPasswordInput::make()])
            ->action(function (McpClient $record, array $data, ListTokens $livewire, ReplaceToken $replaceToken): void {
                $livewire->showSecret($replaceToken->handle(self::actor(), $record, $data['lifetime']));
            });
    }

    private static function revokeAction(): Action
    {
        return Action::make('revoke')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->authorize('revoke')
            ->requiresConfirmation()
            ->modalHeading(fn (McpClient $record): string => "Revoke {$record->name}?")
            ->modalDescription(fn (McpClient $record): string => self::lastUse($record)." Agents using it can't connect any more. This can't be undone.")
            ->modalSubmitActionLabel('Revoke token')
            ->action(function (McpClient $record, RevokeToken $revokeToken): void {
                $revokeToken->handle(self::actor(), $record);
                self::notifyDone("{$record->name} revoked");
            });
    }

    private static function lastUse(McpClient $record): string
    {
        $token = $record->token;

        return $token?->last_used_at === null
            ? 'It was never used.'
            : "It was last used {$token->last_used_at->diffForHumans()} from {$token->last_used_ip}.";
    }

    private static function projects(McpClient $record): string
    {
        if (! $record->has_project_limits) {
            return 'All projects';
        }

        return $record->limitedProjects->pluck('name')->implode(', ') ?: 'No projects';
    }

    private static function expiry(McpClient $record): string
    {
        $expiresAt = $record->token?->expires_at;

        return match (true) {
            $expiresAt === null => 'Expired',
            $expiresAt->isPast() => 'Expired '.$expiresAt->diffForHumans(),
            default => (self::expiryColor($record) === null ? 'In ' : 'Expires in ')
                .Str::plural('day', (int) ceil(now()->diffInDays($expiresAt)), prependCount: true),
        };
    }

    private static function expiryColor(McpClient $record): ?string
    {
        $expiresAt = $record->token?->expires_at;

        return match (true) {
            $expiresAt === null, $expiresAt->isPast() => 'danger',
            $expiresAt->isBefore(now()->addDays(self::WARN_DAYS_BEFORE_EXPIRY)) => 'warning',
            default => null,
        };
    }
}
