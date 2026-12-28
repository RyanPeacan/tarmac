<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    /** The request attribute with other sites, as CSP sources, that forms on the page may lead to. */
    public const string FORM_TARGET = 'form_target';

    /** The request attribute with a policy to use instead of the one for pages. */
    public const string POLICY = 'content_security_policy';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();

        $response = $next($request);

        $response->headers->add([
            'Referrer-Policy' => 'same-origin',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);

        // Laravel's debug error page uses inline scripts without a nonce.
        if (! config('app.debug') || ! $response->isServerError()) {
            $response->headers->set('Content-Security-Policy', $request->attributes->get(self::POLICY) ?? $this->policy($nonce, (string) $request->attributes->get(self::FORM_TARGET)));
        }

        if (app()->isProduction() && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }

    private function policy(string $nonce, string $formTarget): string
    {
        return implode('; ', [
            "default-src 'self'",
            // Alpine evaluates its expressions at runtime, so Filament breaks without unsafe-eval.
            "script-src 'self' 'nonce-{$nonce}' 'unsafe-eval'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' blob: data:",
            "font-src 'self' data:",
            "object-src 'none'",
            "base-uri 'self'",
            trim("form-action 'self' {$formTarget}"),
            "frame-ancestors 'none'",
        ]);
    }
}
