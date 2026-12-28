<?php

declare(strict_types=1);

namespace App\Filament\Resources\Webhooks\Pages;

use App\Actions\Webhooks\CreateWebhook;
use App\Filament\Concerns\ShowsSecretOnce;
use App\Filament\Resources\Webhooks\WebhookResource;
use App\Models\Webhook;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

class ListWebhooks extends ListRecords
{
    use ShowsSecretOnce;

    protected static string $resource = WebhookResource::class;

    protected ?string $subheading = 'Tell other services when a card lands in a list or someone comments.';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label('New webhook')
                ->icon(Heroicon::Plus)
                ->authorize('create', Webhook::class)
                ->modalWidth(Width::Large)
                ->modalSubmitActionLabel('Create webhook')
                ->schema(WebhookResource::fields())
                ->action(function (array $data, CreateWebhook $createWebhook): void {
                    $webhook = WebhookResource::save($data, fn (array $new): Webhook => $createWebhook->handle(WebhookResource::actor(), ...$new));
                    $this->showSecret($webhook->secret);
                }),
        ];
    }

    public function secretAction(): Action
    {
        return $this->secretDialog()
            ->modalHeading('Copy this secret now')
            ->modalDescription("You won't see it again. If you lose it, delete the webhook and make a new one.")
            ->fillForm(fn (): array => ['secret' => $this->newSecret])
            ->schema([
                TextInput::make('secret')
                    ->helperText('The receiver checks each delivery with it. It fits Standard Webhooks, and services that check a sha256 signature in the X-Tarmac-Signature header.')
                    ->readOnly()
                    ->extraAttributes(['class' => 'is-mono'])
                    ->copyable(),
            ]);
    }
}
