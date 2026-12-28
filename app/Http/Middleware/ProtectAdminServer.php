<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hides /mcp/admin while it is off. It replaces laravel/mcp's own header for a wrong token,
 * which would send clients to OAuth.
 */
class ProtectAdminServer
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config()->boolean('tarmac.admin_mcp'), Response::HTTP_NOT_FOUND);

        $response = $next($request);

        if ($response->getStatusCode() === Response::HTTP_UNAUTHORIZED) {
            $response->headers->set('WWW-Authenticate', 'Bearer realm="mcp-admin"');
        }

        return $response;
    }
}
