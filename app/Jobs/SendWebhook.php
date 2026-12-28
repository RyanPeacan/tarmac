<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\DeliveryStatus;
use App\Exceptions\InvalidWebhookAddressException;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Webhooks\SignatureHeaders;
use App\Webhooks\WebhookAddress;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class SendWebhook implements ShouldQueue
{
    use Queueable;

    /** How many seconds to wait after each failed attempt. */
    public const array DELAYS = [60, 300, 1800, 7200, 21600, 43200];

    private const int SECONDS_TO_CONNECT = 5;

    private const int SECONDS_TO_ANSWER = 10;

    /** Less than the queue's retry_after, or a second worker would start the same attempt. */
    public int $timeout = 60;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public WebhookDelivery $delivery) {}

    public function tries(): int
    {
        return count(self::DELAYS) + 1;
    }

    /**
     * For an unexpected exception. Failures that are expected release the job themselves.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return self::DELAYS;
    }

    public function handle(WebhookAddress $webhookAddress): void
    {
        if ($this->delivery->status !== DeliveryStatus::Pending) {
            return;
        }

        $webhook = $this->delivery->webhook;

        if (! $webhook->projectAccess()->allows($this->delivery->project_id)) {
            $this->finish(DeliveryStatus::Failed, 'The webhook is no longer allowed to know about this project.');

            return;
        }

        $this->delivery->update([
            'attempts' => $this->delivery->attempts + 1,
            'last_attempt_at' => now(),
            'next_attempt_at' => null,
            'response_status' => null,
            'error' => null,
        ]);

        try {
            $response = $this->send($webhook, $webhookAddress);
        } catch (InvalidWebhookAddressException $exception) {
            $exception->canChange
                ? $this->tryAgainLater($exception->getMessage())
                : $this->finish(DeliveryStatus::Failed, $exception->getMessage());

            return;
        } catch (ConnectionException) {
            // Its message holds the address, which must not be stored or logged.
            $this->tryAgainLater('No connection, or no answer in time.');

            return;
        }

        $this->delivery->response_status = $response->status();

        match (true) {
            $response->successful() => $this->finish(DeliveryStatus::Delivered),
            $response->serverError(), in_array($response->status(), [408, 429], true) => $this->tryAgainLater(),
            $response->redirect() => $this->finish(DeliveryStatus::Failed, 'The address redirects to another one. Redirects are not followed.'),
            default => $this->finish(DeliveryStatus::Failed),
        };
    }

    public function failed(): void
    {
        if ($this->delivery->status === DeliveryStatus::Pending) {
            $this->finish(DeliveryStatus::Failed, 'Sending stopped unexpectedly.');
        }
    }

    /**
     * @throws ConnectionException
     * @throws InvalidWebhookAddressException
     */
    private function send(Webhook $webhook, WebhookAddress $webhookAddress): Response
    {
        ['host' => $host, 'port' => $port, 'ips' => $ips] = $webhookAddress->check($webhook->address);
        $ips = array_map(fn (string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip, $ips);

        try {
            return Http::withHeaders([
                'User-Agent' => 'Tarmac',
                ...SignatureHeaders::for($webhook->secret, $this->delivery->event_id, now()->getTimestamp(), $this->delivery->body),
            ])
                ->withBody($this->delivery->body, 'application/json')
                ->connectTimeout(self::SECONDS_TO_CONNECT)
                ->timeout(self::SECONDS_TO_ANSWER)
                ->withoutRedirecting()
                ->withOptions([
                    // A proxy would look the name up itself, past the check above.
                    'proxy' => '',
                    // The answer isn't used, and could be endless.
                    'sink' => '/dev/null',
                    'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:".implode(',', $ips)]],
                ])
                ->post($webhook->address);
        } catch (RequestException $exception) {
            return $exception->response;
        }
    }

    private function tryAgainLater(?string $error = null): void
    {
        $delay = self::DELAYS[$this->attempts() - 1] ?? null;

        if ($delay === null) {
            $this->finish(DeliveryStatus::Failed, $error);

            return;
        }

        $this->delivery->update(['error' => $error, 'next_attempt_at' => now()->addSeconds($delay)]);
        $this->release($delay);
    }

    private function finish(DeliveryStatus $status, ?string $error = null): void
    {
        $this->delivery->update(['status' => $status, 'error' => $error, 'next_attempt_at' => null]);
    }
}
