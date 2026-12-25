<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    // Keep microphone, clipboard and fullscreen available to the web client.
    public const PERMISSIONS_POLICY = 'accelerometer=(), bluetooth=(), camera=(), geolocation=(), gyroscope=(), hid=(), magnetometer=(), midi=(), payment=(), serial=(), usb=()';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;
        // Keep the share page's DENY and no-referrer. Browsers enforce
        // frame-ancestors in preference to X-Frame-Options.
        $ancestors = $headers->get('X-Frame-Options') === 'DENY' ? "'none'" : "'self'";
        foreach ([
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Content-Type-Options' => 'nosniff',
            'Permissions-Policy' => self::PERMISSIONS_POLICY,
            'Referrer-Policy' => 'same-origin',
            'Content-Security-Policy' => "frame-ancestors {$ancestors}; object-src 'none'; base-uri 'self'",
        ] as $name => $value) {
            if (! $headers->has($name)) {
                $headers->set($name, $value);
            }
        }

        return $response;
    }
}
