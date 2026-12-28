<?php

declare(strict_types=1);

namespace App\Filament\Resources\AdminTokens\Pages;

use App\Actions\AdminTokens\CreateAdminToken;
use App\Filament\Concerns\ShowsSecretOnce;
use App\Filament\Forms\ConfirmPasswordInput;
use App\Filament\Resources\AdminTokens\AdminTokenResource;
use App\Filament\Resources\Tokens\TokenResource;
use App\Models\AdminToken;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

class ListAdminTokens extends ListRecords
{
    use ShowsSecretOnce;

    protected static string $resource = AdminTokenResource::class;

    protected static ?string $title = 'Admin tokens';

    protected ?string $subheading = 'What trusted agents use to manage members, lists and webhooks. Every call is in the activity.';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label('Back to tokens')
                ->link()
                ->color('gray')
                ->url(TokenResource::getUrl()),
            Action::make('create')
                ->label('New admin token')
                ->icon(Heroicon::Plus)
                ->authorize('create', AdminToken::class)
                ->modalDescription('It acts as you. It is revoked when you stop being an admin, your password changes or your two-factor login is reset.')
                ->modalWidth(Width::Large)
                ->modalSubmitActionLabel('Create token')
                ->schema([...AdminTokenResource::fields(), AdminTokenResource::lifetimeField(), ConfirmPasswordInput::make()])
                ->action(function (array $data, CreateAdminToken $createToken): void {
                    $this->showSecret($createToken->handle(
                        AdminTokenResource::actor(),
                        ...AdminTokenResource::arguments($data),
                        lifetime: $data['lifetime'],
                    ));
                }),
        ];
    }

    public function secretAction(): Action
    {
        return $this->tokenDialog('/mcp/admin');
    }
}
