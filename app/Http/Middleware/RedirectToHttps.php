<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RedirectToHttps
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isSecure() || ! app()->isProduction()) {
            return $next($request);
        }

        // A path starting with // would be taken as another site's address.
        $path = '/'.ltrim($request->getRequestUri(), '/');

        return redirect()->secure($path, Response::HTTP_PERMANENTLY_REDIRECT);
    }
}
