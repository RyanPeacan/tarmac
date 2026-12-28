<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Http\Middleware\SecurityHeaders;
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

        // Browsers also apply form-action to the redirect that follows the form.
        $request->attributes->set(SecurityHeaders::FORM_TARGET, parse_url($address, PHP_URL_SCHEME)."://{$host}".($port === null ? '' : ":{$port}"));

        return response()->view('oauth.approve', [
            ...$this->parameters,
            'address' => $address,
            'host' => $host,
            'isThisComputer' => in_array($host, ['localhost', '127.0.0.1', '[::1]'], true),
        ]);
    }
}
