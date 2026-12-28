<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Slows down an address that keeps sending wrong tokens. Valid tokens from the same
 * address still work, so one badly set up agent can't lock out the others.
 */
class ThrottleFailedTokens
{
    private const int MAX_PER_MINUTE = 20;

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Passport removes a wrong token from the request.
        $hasToken = $request->bearerToken() !== null;
        $response = $next($request);

        if ($response->getStatusCode() !== Response::HTTP_UNAUTHORIZED || ! $hasToken) {
            return $response;
        }

        $key = "failed-token:{$request->ip()}";

        if (RateLimiter::tooManyAttempts($key, self::MAX_PER_MINUTE)) {
            return self::tooMany('Too many wrong tokens.', RateLimiter::availableIn($key));
        }

        RateLimiter::hit($key);

        return $response;
    }

    public static function tooMany(string $problem, int $seconds): JsonResponse
    {
        return response()->json(
            ['message' => "{$problem} Try again in {$seconds} seconds."],
            Response::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) $seconds],
        );
    }
}
