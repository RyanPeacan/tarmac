<?php

declare(strict_types=1);

namespace App\Filament\Resources\AdminTokens;

use App\Actions\AdminTokens\ReplaceAdminToken;
use App\Actions\AdminTokens\RevokeAdminToken;
use App\Actions\AdminTokens\UpdateAdminToken;
use App\Enums\AdminTokenLifetime;
use App\Filament\Concerns\RunsActions;
use App\Filament\Concerns\ShowsTokenUse;
use App\Filament\Forms\ConfirmPasswordInput;
use App\Filament\Resources\AdminTokens\Pages\ListAdminTokens;
use App\Models\AdminToken;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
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
use Illuminate\Support\Str;

/**
 * Opened from Tokens, and only there while /mcp/admin is on.
 */
class AdminTokenResource extends Resource
{
    use RunsActions, ShowsTokenUse;

    protected static ?string $model = AdminToken::class;

    protected static ?string $slug = 'tokens/admin';

    protected static ?string $modelLabel = 'admin token';

    protected static bool $shouldRegisterNavigation = false;

    public static function canAccess(): bool
    {
        return config()->boolean('tarmac.admin_mcp') && parent::canAccess();
    }

    /**
     * @return Builder<AdminToken>
     */
    public static function getEloquentQuery(): Builder
    {
        return AdminToken::query()->with(['token', 'user']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Token')
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (AdminToken $record): string => AdminToken::PREFIX."…{$record->token?->hint}")
                    ->extraAttributes(['class' => 'has-mono-description'])
                    ->wrap()
                    ->sortable(),
                TextColumn::make('user.name')
                    ->label('Acts as')
                    ->wrap(),
                TextColumn::make('allowed_ips')
                    ->label('IP addresses')
                    ->state(fn (AdminToken $record): string => implode(', ', $record->allowed_ips) ?: 'Any')
                    ->wrap(),
                self::lastUsedColumn(),
                self::expiryColumn(),
            ])
            ->defaultSort('name')
            ->stackedOnMobile()
            ->paginated([25])
            ->recordAction(null)
            ->emptyStateHeading('No admin tokens yet')
            ->emptyStateDescription('An agent needs one to manage members, lists and webhooks.')
            ->recordActions([
                ActionGroup::make([
                    self::editAction(),
                    self::replaceAction(),
                    self::revokeAction(),
                ])->label(fn (AdminToken $record): string => "Actions for {$record->name}"),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAdminTokens::route('/'),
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
                ->placeholder('Such as Ops agent')
                ->helperText('Shown next to what the agent does with it.')
                ->required()
                ->maxLength(255),
            Textarea::make('allowed_ips')
                ->label('Allowed IP addresses')
                ->placeholder("203.0.113.4\n2001:db8::/32")
                ->helperText('One address or range on each line. Leave it empty to allow any.')
                ->rows(3)
                ->maxLength(2000)
                ->extraInputAttributes(['class' => 'is-mono'])
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    foreach (self::ips($value) as $ip) {
                        if (! self::isAddressOrRange($ip)) {
                            $fail('"'.Str::limit($ip, 50).'" is not an IP address or range.');

                            return;
                        }
                    }
                }),
        ];
    }

    public static function lifetimeField(): Select
    {
        return Select::make('lifetime')
            ->label('Expires after')
            ->options(AdminTokenLifetime::class)
            ->default(AdminTokenLifetime::Month)
            ->selectablePlaceholder(false)
            ->required();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string, allowedIps: list<string>}
     */
    public static function arguments(array $data): array
    {
        return ['name' => $data['name'], 'allowedIps' => self::ips($data['allowed_ips'])];
    }

    /**
     * @return list<string>
     */
    private static function ips(mixed $text): array
    {
        return array_values(array_unique(preg_split('/[\s,]+/', is_string($text) ? $text : '', flags: PREG_SPLIT_NO_EMPTY) ?: []));
    }

    private static function isAddressOrRange(string $text): bool
    {
        [$ip, $bits] = [...explode('/', $text, 2), null];
        $longest = match (true) {
            filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false => 32,
            filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false => 128,
            default => null,
        };

        return $longest !== null && ($bits === null || (preg_match('/^\d{1,3}$/D', $bits) === 1 && (int) $bits <= $longest));
    }

    private static function editAction(): Action
    {
        return Action::make('edit')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->authorize('update')
            ->modalHeading('Edit admin token')
            ->modalDescription('Changes apply from the next call. The token itself stays the same.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Save changes')
            ->fillForm(fn (AdminToken $record): array => [
                'name' => $record->name,
                'allowed_ips' => implode("\n", $record->allowed_ips),
            ])
            ->schema([...self::fields(), ConfirmPasswordInput::make()])
            ->action(function (AdminToken $record, array $data, UpdateAdminToken $updateToken): void {
                $updateToken->handle(self::actor(), $record, ...self::arguments($data));
                self::notifyDone('Token saved');
            });
    }

    private static function replaceAction(): Action
    {
        return Action::make('replace')
            ->icon(Heroicon::OutlinedArrowPath)
            ->authorize('replace')
            ->modalHeading(fn (AdminToken $record): string => "Replace {$record->name}?")
            ->modalDescription('You get a new token that acts as you, with the same name and IP addresses. The old one stops working at once.')
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel('Replace token')
            ->schema([self::lifetimeField(), ConfirmPasswordInput::make()])
            ->action(function (AdminToken $record, array $data, ListAdminTokens $livewire, ReplaceAdminToken $replaceToken): void {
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
            ->modalHeading(fn (AdminToken $record): string => "Revoke {$record->name}?")
            ->modalDescription(fn (AdminToken $record): string => self::lastUse($record)." Agents using it can't connect any more. This can't be undone.")
            ->modalSubmitActionLabel('Revoke token')
            ->action(function (AdminToken $record, RevokeAdminToken $revokeToken): void {
                $revokeToken->handle(self::actor(), $record);
                self::notifyDone("{$record->name} revoked");
            });
    }
}
