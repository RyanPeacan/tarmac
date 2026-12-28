<?php

declare(strict_types=1);

namespace App\Filament\Resources\Tokens\Pages;

use App\Actions\Tokens\CreateToken;
use App\Filament\Forms\ConfirmPasswordInput;
use App\Filament\Resources\Tokens\TokenResource;
use App\Models\McpClient;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use SensitiveParameter;

class ListTokens extends ListRecords
{
    protected static string $resource = TokenResource::class;

    protected ?string $subheading = 'What agents use to connect to Tarmac.';

    private ?string $newSecret = null;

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

    public function showSecret(#[SensitiveParameter] string $secret): void
    {
        // Not an argument of the action, because a link to this page can set those.
        $this->newSecret = $secret;
        $this->replaceMountedAction('secret');
    }

    public function secretAction(): Action
    {
        return Action::make('secret')
            ->modalHeading('Copy this token now')
            ->modalDescription("You won't see it again. If you lose it, replace the token.")
            ->modalWidth(Width::TwoExtraLarge)
            ->closeModalByClickingAway(false)
            ->closeModalByEscaping(false)
            ->beforeFormFilled(function (Action $action): void {
                if ($this->newSecret === null) {
                    $action->cancel();
                }
            })
            ->fillForm(fn (): array => [
                'secret' => $this->newSecret,
                'address' => url('/mcp'),
            ])
            ->schema([
                TextInput::make('secret')
                    ->label('Token')
                    ->readOnly()
                    ->extraAttributes(['class' => 'is-mono'])
                    ->copyable(),
                TextInput::make('address')
                    ->label('MCP address')
                    ->helperText('Connect over HTTP, with the header "Authorization: Bearer" and the token.')
                    ->readOnly()
                    ->extraAttributes(['class' => 'is-mono'])
                    ->copyable(),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('I have copied it');
    }
}
