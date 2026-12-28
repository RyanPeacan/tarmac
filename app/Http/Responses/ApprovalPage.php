<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Http\Middleware\SecurityHeaders;
use Filament\Pages\SimplePage;
use Illuminate\Http\Request;
use Laravel\Passport\Client;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where someone decides whether a chat app may use Tarmac as them.
 */
class ApprovalPage implements AuthorizationViewResponse
{
    /** @var array<string, mixed> */
    private array $parameters = [];

    /**
     * @param  array<string, mixed>  $parameters
     */
    public function withParameters(array $parameters = []): static
    {
        $this->parameters = $parameters;

        return $this;
    }

    /**
     * @param  Request  $request
     */
    public function toResponse($request): Response
    {
        /** @var Client $client */
        $client = $this->parameters['client'];
        // Passport has checked that the address is one the app registered.
        $address = (string) ($request->query('redirect_uri') ?? $client->redirect_uris[0]);
        $host = (string) parse_url($address, PHP_URL_HOST);
        $port = parse_url($address, PHP_URL_PORT);

        // Browsers also apply form-action to every redirect that follows the form, and
        // ignore an IPv6 address in it.
        $request->attributes->set(SecurityHeaders::FORM_TARGET, implode(' ', array_unique([
            str_starts_with($host, '[') ? 'http:' : parse_url($address, PHP_URL_SCHEME)."://{$host}".($port === null ? '' : ":{$port}"),
            ...array_filter(config()->array('mcp.redirect_domains'), fn (string $site): bool => str_starts_with($site, 'https://')),
        ])));

        return response()->view('oauth.approve', [
            ...$this->parameters,
            'page' => new class($client->name) extends SimplePage
            {
                public function __construct(private string $app) {}

                public function getTitle(): string
                {
                    return "Connect {$this->app}";
                }
            },
            'address' => $address,
            'host' => $host,
            'isThisComputer' => in_array($host, ['localhost', '127.0.0.1', '[::1]'], true),
        ]);
    }
}
