<?php

declare(strict_types=1);

namespace App\Filament\Resources\Tokens\Pages;

use App\Actions\Tokens\CreateToken;
use App\Filament\Concerns\ShowsSecretOnce;
use App\Filament\Forms\ConfirmPasswordInput;
use App\Filament\Resources\AdminTokens\AdminTokenResource;
use App\Filament\Resources\Tokens\TokenResource;
use App\Models\McpClient;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ListTokens extends ListRecords
{
    use ShowsSecretOnce;

    protected static string $resource = TokenResource::class;

    protected ?string $subheading = 'What agents use to connect to Tarmac.';

    public function getTabs(): array
    {
        return [
            'all' => Tab::make()
                ->badge(fn (): int => McpClient::query()->count()),
            'active' => Tab::make()
                ->badge(fn (): int => McpClient::query()->active()->count())
                ->modifyQueryUsing($this->onlyActive(...)),
            'expired' => Tab::make()
                ->badge(fn (): int => McpClient::query()->expired()->count())
                ->modifyQueryUsing($this->onlyExpired(...)),
        ];
    }

    /**
     * @param  Builder<McpClient>  $query
     * @return Builder<McpClient>
     */
    private function onlyActive(Builder $query): Builder
    {
        return $query->active();
    }

    /**
     * @param  Builder<McpClient>  $query
     * @return Builder<McpClient>
     */
    private function onlyExpired(Builder $query): Builder
    {
        return $query->expired();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('adminTokens')
                ->label('Admin tokens')
                ->link()
                ->color('gray')
                ->visible(fn (): bool => AdminTokenResource::canAccess())
                ->url(fn (): string => AdminTokenResource::getUrl()),
            Action::make('create')
                ->label('New token')
                ->icon(Heroicon::Plus)
                ->authorize('create', McpClient::class)
                ->modalDescription('Choose which agents and projects this token can act for.')
                ->modalWidth(Width::Large)
                ->modalSubmitActionLabel('Create token')
                ->schema([...TokenResource::fields(), TokenResource::lifetimeField(), ConfirmPasswordInput::make()])
                ->action(function (array $data, CreateToken $createToken): void {
                    $this->showSecret($createToken->handle(
                        TokenResource::actor(),
                        ...TokenResource::arguments($data),
                        lifetime: $data['lifetime'],
                    ));
                }),
        ];
    }

    public function secretAction(): Action
    {
        return $this->tokenDialog('/mcp');
    }
}
