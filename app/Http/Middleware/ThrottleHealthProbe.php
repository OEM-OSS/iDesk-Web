<?php

namespace App\Http\Middleware;

use App\Contracts\HealthProbeLimiter;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ThrottleHealthProbe
{
    public const DIRECT_LOOPBACK = 'health.direct_loopback';

    public function handle(Request $request, Closure $next, string $endpoint): Response
    {
        $local = $this->isDirectLoopback($request);
        $request->attributes->set(self::DIRECT_LOOPBACK, $local);
        try {
            $maximumAttempts = (int) config('health.probe_limits.'.$endpoint, 1);
            // Never let a forwarded address allocate another public bucket
            // or spend the container healthcheck's independent allowance.
            $allowed = app(HealthProbeLimiter::class)->allows($endpoint, $local ? 'loopback' : 'global', $maximumAttempts);
        } catch (Throwable) {
            $allowed = true;
        }

        if (! $allowed) {
            return $this->tooManyRequests($endpoint);
        }

        return $next($request);
    }

    private function isDirectLoopback(Request $request): bool
    {
        // ip() may resolve to a client-supplied address behind a trusted proxy.
        if (! in_array($request->server->get('REMOTE_ADDR'), ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true)) {
            return false;
        }

        // A same-host proxy may preserve the public host but omit client IP headers.
        if (! in_array($request->getHost(), ['localhost', '127.0.0.1', '[::1]', '[::ffff:127.0.0.1]'], true)) {
            return false;
        }

        foreach ($request->headers->keys() as $header) {
            if (str_starts_with($header, 'x-forwarded-') || in_array($header, [
                'forwarded', 'via', 'x-forwarded', 'x-real-ip', 'x-original-forwarded-for', 'cf-connecting-ip', 'true-client-ip',
            ], true)) {
                return false;
            }
        }

        return true;
    }

    private function tooManyRequests(string $endpoint): JsonResponse
    {
        return response()->json(
            $endpoint === 'live'
                ? ['live' => false]
                : ['ready' => false, 'database' => false, 'id_server' => false, 'relay_server' => false],
            429,
            ['Retry-After' => '60'],
        );
    }
}
