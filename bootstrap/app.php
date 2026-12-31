<?php

use App\Http\Controllers\HealthController;
use App\Http\Middleware\ApiTokenCan;
use App\Http\Middleware\ConsoleCan;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\RequireEmailAddress;
use App\Http\Middleware\RequireMailHealthy;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\RequireTwoFactor;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SessionCookieFollowsScheme;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\ThrottleHealthProbe;
use App\Http\Middleware\TrustConfiguredProxies;
use App\Models\TrustedDevice;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        then: function (): void {
            // These public probes intentionally bypass the web middleware group.
            // Their dedicated limiter explicitly uses the persistent file cache,
            // never the configured default store (which can be database-backed).
            Route::get('/health/live', [HealthController::class, 'live'])->middleware('health-probe:live');
            Route::get('/health/ready', [HealthController::class, 'ready'])->middleware('health-probe:ready');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(SecurityHeaders::class);
        $middleware->alias([
            'admin' => EnsureAdmin::class,
            'api-token-can' => ApiTokenCan::class,
            // Delegated console roles (PLAN D4). `admin` stays the super-admin
            // gate; `console-can` is the per-area one.
            'console-can' => ConsoleCan::class,
            'health-probe' => ThrottleHealthProbe::class,
        ]);
        $middleware->prependToGroup('web', SessionCookieFollowsScheme::class);
        $middleware->appendToGroup('web', SetLocale::class);
        $middleware->appendToGroup('web', EnsureUserIsActive::class);
        $middleware->appendToGroup('web', RequirePasswordChange::class);
        $middleware->appendToGroup('web', RequireTwoFactor::class);
        $middleware->appendToGroup('web', RequireEmailAddress::class);
        $middleware->appendToGroup('web', RequireMailHealthy::class);

        // The trusted-device cookie (PLAN D1) is an opaque random id whose
        // sha256 is what the server actually checks, so encrypting it buys
        // nothing — and leaving it in the clear keeps the value stable for
        // anything that has to read it back verbatim.
        $middleware->encryptCookies(except: [TrustedDevice::COOKIE]);

        // Honor X-Forwarded-* from a TLS-terminating reverse proxy (Traefik,
        // Caddy, nginx-proxy-manager, Cloudflare, …). Without this Laravel sees
        // the plain-HTTP hop from the proxy and generates http:// asset URLs,
        // which browsers block as mixed content on an https page.
        //
        // The proxy list and the header policy live in TrustConfiguredProxies /
        // config/trustedproxy.php, NOT here: this closure runs outside a config
        // file, where env() returns null once `config:cache` has run — which
        // the Docker image does on every start. Configuring it
        // here meant TRUSTED_PROXIES in .env was silently ignored in production
        // (reported in #7).
        $middleware->replace(
            TrustProxies::class,
            TrustConfiguredProxies::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Both web client fetches need status codes and JSON on session expiry.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*', 'webclient/address-book-password', 'webclient/ticket'),
        );

        // HTTPS-only cookies over plain HTTP: the browser drops the session
        // cookie, so every form POST fails CSRF with a bare 419. Send the user
        // back to the login page, which says why (#78).
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() === 419 && SessionCookieFollowsScheme::blocksSignIn($request) && ! $request->expectsJson()) {
                return redirect()->route('login');
            }
        });

        $exceptions->render(function (Throwable $e, Request $request) {
            // Leave form errors, sign-in redirects and explicit application responses intact.
            if (! app()->environment('production') || $e instanceof ValidationException
                || $e instanceof AuthenticationException || $e instanceof HttpResponseException) {
                return null;
            }

            $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
            $headers = $e instanceof HttpExceptionInterface ? $e->getHeaders() : [];
            $message = $status === 419 ? 'Page Expired' : (Response::$statusTexts[$status] ?? 'Request failed');
            // Only render the two translated notices issued by the invitation controller.
            $notice = match (true) {
                $status === 403 && $request->routeIs('invite.show', 'invite.accept') => __('messages.invite_invalid'),
                $status === 410 && $request->routeIs('invite.accept') => __('messages.invite_used'),
                default => null,
            };
            if ($notice !== null && $e->getMessage() === $notice) {
                $message = $notice;
            }
            $headers['Cache-Control'] = 'private, no-store';
            $headers['X-Robots-Tag'] = 'noindex, nofollow';

            if ($request->expectsJson() || $request->is('api/*', 'webclient/address-book-password', 'webclient/ticket')) {
                return response()->json(['message' => $message], $status, $headers);
            }

            $title = e($status.' '.$message);

            return response("<!doctype html><title>{$title}</title><h1>{$title}</h1>", $status, $headers);
        });
    })->create();
