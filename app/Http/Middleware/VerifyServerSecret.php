<?php

namespace App\Http\Middleware;

use App\Services\ServerLink;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate for the endpoints iDesk Server calls (docs/server-link.md):
 * bearer token equal to IDESK_SERVER_SECRET. 404 while no secret is set,
 * so the endpoints do not exist on an unlinked console.
 */
class VerifyServerSecret
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! ServerLink::configured()) {
            return response()->json(['error' => 'Server link is not configured.'], 404);
        }

        if (! hash_equals(ServerLink::secret(), (string) $request->bearerToken())) {
            return response()->json(['error' => 'Invalid server secret.'], 401);
        }

        if ($request->is('api/server/policy')) {
            // Keep the existing 600/minute budget off the default DB cache.
            try {
                $limiter = new RateLimiter(Cache::store('relay_runtime'));
                $key = 'idesk:policy:'.sha1((string) $request->ip());
                if ($limiter->tooManyAttempts($key, 600)) {
                    return response()->json(['error' => 'rate-limited'], 429, [
                        'Retry-After' => $limiter->availableIn($key),
                    ]);
                }
                $limiter->hit($key, 60);
            } catch (\Throwable) {
                // An authenticated hbbs still needs the latest revocations.
            }
        }

        return $next($request);
    }
}
