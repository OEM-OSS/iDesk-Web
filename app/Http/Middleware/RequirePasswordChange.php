<?php

namespace App\Http\Middleware;

use App\Support\LivewireRequest;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePasswordChange
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->needsNewPassword()
            || $request->routeIs('password.change', 'password.change.save', 'logout', 'locale', 'login.oidc.client-*')) {
            return $next($request);
        }

        // The change form is a plain POST. No Livewire action is needed here.
        abort_if($request->expectsJson() || LivewireRequest::isComponentUpdate($request), 403);

        return redirect()->route('password.change');
    }
}
