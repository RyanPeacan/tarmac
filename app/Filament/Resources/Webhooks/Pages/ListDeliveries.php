<?php

declare(strict_types=1);

namespace App\Filament\Resources\Webhooks\Pages;

use App\Actions\Webhooks\SendDeliveryAgain;
use App\Enums\DeliveryStatus;
use App\Enums\WebhookEvent;
use App\Filament\Pages\ShowCard;
use App\Filament\Resources\Webhooks\WebhookResource;
use App\Jobs\SendWebhook;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * @extends ManageRelatedRecords<Webhook>
 */
class ListDeliveries extends ManageRelatedRecords
{
    protected static string $resource = WebhookResource::class;

    protected static string $relationship = 'deliveries';

    protected static ?string $title = 'Deliveries';

    public function getSubheading(): string
    {
        $webhook = $this->getRecord();

        return implode(' · ', array_filter([
            $webhook->name,
            $webhook->isPaused() ? 'Paused' : null,
            $webhook->pause_reason,
            'Kept for '.WebhookDelivery::DAYS_KEPT.' days',
        ]));
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')
                    ->label('Time')
                    ->since()
                    ->description(fn (WebhookDelivery $record): string => $record->created_at->format('M j, H:i:s').' UTC')
                    ->extraAttributes(['class' => 'has-mono-description']),
                TextColumn::make('event_type')
                    ->label('Event')
                    ->state(fn (WebhookDelivery $record): string => $record->event_type->value)
                    ->extraAttributes(['class' => 'is-mono']),
                TextColumn::make('card')
                    ->state(fn (WebhookDelivery $record): ?string => $record->card?->key)
                    ->url(fn (WebhookDelivery $record): ?string => $record->card === null ? null : ShowCard::getUrl(['cardKey' => $record->card->key]))
                    ->placeholder('None')
                    ->extraAttributes(['class' => 'is-mono']),
                TextColumn::make('answer')
                    ->state(fn (WebhookDelivery $record): string => match (true) {
                        $record->response_status !== null => (string) $record->outcome(),
                        $record->attempts === 0 && $record->status === DeliveryStatus::Pending => 'Waiting',
                        $record->status === DeliveryStatus::Failed => 'Not delivered',
                        default => 'No answer',
                    })
                    ->badge()
                    ->color(fn (WebhookDelivery $record): string => match ($record->status) {
                        DeliveryStatus::Delivered => 'success',
                        DeliveryStatus::Failed => 'danger',
                        DeliveryStatus::Pending => $record->attempts === 0 ? 'gray' : 'warning',
                    })
                    ->description(fn (WebhookDelivery $record): ?string => $record->error)
                    ->wrap(),
                TextColumn::make('attempts')
                    ->formatStateUsing(fn (WebhookDelivery $record): string => $record->attempts.' / '.($record->event_type === WebhookEvent::Test ? 1 : count(SendWebhook::DELAYS) + 1)),
                TextColumn::make('next_attempt_at')
                    ->label('Next try')
                    ->state(fn (WebhookDelivery $record): ?string => $record->status === DeliveryStatus::Pending && $record->attempts > 0
                        ? Str::ucfirst((string) $record->next_attempt_at?->diffForHumans())
                        : null)
                    ->placeholder('None'),
            ])
            ->modifyQueryUsing(fn ($query) => $query->with(['card', 'webhook']))
            ->defaultSort('id', 'desc')
            ->poll('10s')
            ->stackedOnMobile()
            ->paginated([25])
            ->recordAction(null)
            ->recordUrl(null)
            ->emptyStateHeading('No deliveries yet')
            ->emptyStateDescription('Send a test to see whether the address answers.')
            ->recordActions([
                Action::make('body')
                    ->label('View body')
                    ->link()
                    ->color('gray')
                    ->modalHeading('What was sent')
                    ->modalDescription(fn (WebhookDelivery $record): string => $record->webhook->includes_text && $record->card !== null
                        ? 'The text of the card is added when it is sent, and not kept here.'
                        : 'Agents read the card itself over MCP.')
                    ->modalWidth(Width::TwoExtraLarge)
                    ->modalContent(fn (WebhookDelivery $record): HtmlString => new HtmlString('<pre class="code-block" tabindex="0">'.e(self::readable($record->body)).'</pre>'))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
                Action::make('sendAgain')
                    ->label('Send again')
                    ->button()
                    ->color('gray')
                    ->authorize('sendAgain')
                    ->authorizationTooltip()
                    ->action(function (WebhookDelivery $record, SendDeliveryAgain $sendAgain): void {
                        $sendAgain->handle(WebhookResource::actor(), $record);
                        WebhookResource::notifyDone('Sent again, with a new id');
                    }),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label('Back to webhooks')
                ->link()
                ->color('gray')
                ->url(WebhookResource::getUrl()),
            WebhookResource::testAction()->color('gray'),
            WebhookResource::pauseAction()->color('gray'),
            WebhookResource::resumeAction(),
        ];
    }

    private static function readable(string $body): string
    {
        return (string) json_encode(json_decode($body), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
