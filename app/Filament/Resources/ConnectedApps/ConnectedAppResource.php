<?php

declare(strict_types=1);

namespace App\Filament\Resources\ConnectedApps;

use App\Actions\Apps\DisconnectApp;
use App\Filament\Concerns\RunsActions;
use App\Filament\Resources\ConnectedApps\Pages\ListConnectedApps;
use App\Models\ConnectedApp;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class ConnectedAppResource extends Resource
{
    use RunsActions;

    protected static ?string $model = ConnectedApp::class;

    protected static ?string $slug = 'connected-apps';

    protected static ?string $modelLabel = 'connected app';

    protected static bool $shouldRegisterNavigation = false;

    /**
     * @return Builder<ConnectedApp>
     */
    public static function getEloquentQuery(): Builder
    {
        return ConnectedApp::query()->active()->whereBelongsTo(self::actor());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('App')
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (ConnectedApp $record): string => 'Connected '.$record->created_at->format('M j, Y'))
                    ->wrap(),
                TextColumn::make('access')
                    ->state(fn (ConnectedApp $record): string => $record->accessLabel())
                    ->badge()
                    ->color(fn (ConnectedApp $record): string => $record->is_read_only ? 'gray' : 'warning'),
                TextColumn::make('destination')
                    ->label('Sends you back to')
                    ->state(fn (ConnectedApp $record): string => (string) parse_url($record->client->redirect_uris[0], PHP_URL_HOST))
                    ->extraAttributes(['class' => 'is-mono']),
                TextColumn::make('last_used_at')
                    ->label('Last used')
                    ->since()
                    ->placeholder('Never'),
            ])
            ->defaultSort('created_at', 'desc')
            ->stackedOnMobile()
            ->paginated([25])
            ->recordAction(null)
            ->emptyStateHeading('No connected apps')
            ->emptyStateDescription('To connect Claude or ChatGPT, add '.url('/mcp').' as a connector in the app.')
            ->recordActions([self::disconnectAction()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListConnectedApps::route('/'),
        ];
    }

    private static function disconnectAction(): Action
    {
        return Action::make('disconnect')
            ->button()
            ->outlined()
            ->color('danger')
            ->authorize('disconnect')
            ->requiresConfirmation()
            ->modalHeading(fn (ConnectedApp $record): string => 'Disconnect '.Str::limit($record->name, 60).'?')
            ->modalDescription("It can't use Tarmac as you any more. You can connect it again from the app.")
            ->modalSubmitActionLabel('Disconnect')
            ->action(function (ConnectedApp $record, DisconnectApp $disconnectApp): void {
                $disconnectApp->handle(self::actor(), $record);
                self::notifyDone("{$record->name} disconnected");
            });
    }
}
