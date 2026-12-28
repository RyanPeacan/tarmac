<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Passport skips the approval page for an app that already has access. Any program on
 * someone's computer could pose as that app, so the person always has to approve.
 */
class AlwaysAskToConnect
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Passport also accepts "plain", which shows the secret half in the address.
        abort_unless($request->query('code_challenge_method') === 'S256', 400, 'This app must use PKCE with S256.');

        $request->query->set('prompt', 'consent');

        return $next($request);
    }
}
