<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Webhooks\CountOutcome;
use App\Enums\DeliveryStatus;
use App\Enums\WebhookEvent;
use App\Exceptions\InvalidWebhookAddressException;
use App\Models\WebhookDelivery;
use App\Webhooks\SignatureHeaders;
use App\Webhooks\WebhookAddress;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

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
        if (! $this->delivery->startAttempt($this->timeout)) {
            return;
        }

        if (! $this->delivery->isAllowed()) {
            $this->finish(DeliveryStatus::Failed, 'The webhook is no longer allowed to know about this project.');

            return;
        }

        try {
            $status = $this->send($webhookAddress);
        } catch (InvalidWebhookAddressException $exception) {
            $exception->canChange
                ? $this->tryAgainLater($exception->getMessage())
                : $this->finishAndCount(DeliveryStatus::Failed, $exception->getMessage());

            return;
        } catch (ConnectionException) {
            // Its message holds the address, which must not be stored or logged.
            $this->tryAgainLater('No connection, or no answer in time.');

            return;
        }

        $this->delivery->response_status = $status;

        match (true) {
            $status >= 200 && $status < 300 => $this->finishAndCount(DeliveryStatus::Delivered),
            $status >= 500, $status === 408, $status === 429 => $this->tryAgainLater(),
            $status >= 300 && $status < 400 => $this->finishAndCount(DeliveryStatus::Failed, 'The address redirects to another one. Redirects are not followed.'),
            default => $this->finishAndCount(DeliveryStatus::Failed),
        };
    }

    public function failed(): void
    {
        if ($this->delivery->status === DeliveryStatus::Pending) {
            $this->finish(DeliveryStatus::Failed, 'Sending stopped unexpectedly.');
        }
    }

    /**
     * @return int The HTTP status of the answer.
     *
     * @throws ConnectionException
     * @throws InvalidWebhookAddressException
     */
    private function send(WebhookAddress $webhookAddress): int
    {
        $webhook = $this->delivery->webhook;
        ['host' => $host, 'port' => $port, 'ips' => $ips] = $webhookAddress->check($webhook->address);
        $ips = array_map(fn (string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip, $ips);
        $body = $this->delivery->bodyToSend();
        $status = null;

        try {
            return Http::withHeaders([
                'User-Agent' => 'Tarmac',
                ...SignatureHeaders::for($webhook->secret, $this->delivery->event_id, now()->getTimestamp(), $body),
            ])
                ->withBody($body, 'application/json')
                ->connectTimeout(self::SECONDS_TO_CONNECT)
                ->timeout(self::SECONDS_TO_ANSWER)
                ->withoutRedirecting()
                ->withOptions([
                    // A proxy would look the name up itself, past the check above.
                    'proxy' => '',
                    // The answer isn't used, and could be endless.
                    'sink' => '/dev/null',
                    'on_headers' => function (ResponseInterface $response) use (&$status): void {
                        $status = $response->getStatusCode();
                    },
                    'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:".implode(',', $ips)]],
                ])
                ->post($webhook->address)
                ->status();
        } catch (RequestException $exception) {
            return $exception->response->status();
        } catch (ConnectionException $exception) {
            // The status had already arrived when the rest of the answer went wrong.
            return $status ?? throw $exception;
        }
    }

    private function tryAgainLater(?string $error = null): void
    {
        $delay = self::DELAYS[$this->delivery->attempts - 1] ?? null;

        // Someone is waiting for the result of a test.
        if ($delay === null || $this->delivery->event_type === WebhookEvent::Test) {
            $this->finishAndCount(DeliveryStatus::Failed, $error);

            return;
        }

        $this->delivery->update(['error' => $error, 'next_attempt_at' => now()->addSeconds($delay)]);
        $this->release($delay);
    }

    /**
     * For an outcome that says something about the receiver.
     */
    private function finishAndCount(DeliveryStatus $status, ?string $error = null): void
    {
        $this->finish($status, $error);
        app(CountOutcome::class)->handle($this->delivery);
    }

    private function finish(DeliveryStatus $status, ?string $error = null): void
    {
        $this->delivery->update(['status' => $status, 'error' => $error, 'next_attempt_at' => null]);
    }
}
