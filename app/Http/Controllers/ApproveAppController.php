<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Apps\ConnectApp;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Laravel\Passport\Http\Controllers\ConvertsPsrResponses;
use Laravel\Passport\Http\Controllers\HandlesOAuthErrors;
use Laravel\Passport\Http\Controllers\RetrievesAuthRequestFromSession;
use League\OAuth2\Server\AuthorizationServer;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Passport's own controller, with the access the person chose.
 */
class ApproveAppController
{
    use ConvertsPsrResponses, HandlesOAuthErrors, RetrievesAuthRequestFromSession;

    public function __invoke(Request $request, #[CurrentUser('web')] User $user, ResponseInterface $psrResponse, AuthorizationServer $server, ConnectApp $connectApp): Response
    {
        $access = $request->validate(['access' => ['required', 'in:read,full']])['access'];

        $authRequest = $this->getAuthRequestFromSession($request);
        $authRequest->setAuthorizationApproved(true);

        $connectApp->handle(
            $user,
            $authRequest->getClient()->getIdentifier(),
            $authRequest->getRedirectUri() ?? $authRequest->getClient()->getRedirectUri()[0],
            $access === 'read',
        );

        return $this->withErrorHandling(fn (): Response => $this->convertResponse(
            $server->completeAuthorizationRequest($authRequest, $psrResponse),
        ));
    }
}
