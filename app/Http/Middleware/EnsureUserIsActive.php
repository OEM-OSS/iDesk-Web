<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Kick disabled accounts out of live console sessions. Login already refuses
 * inactive users; this closes the rest — sessions that were open when the
 * account was disabled, and remember-me cookie re-authentication.
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && (! $user->is_active
            || ! is_string($user->browser_session_version) || $user->browser_session_version === ''
            || $request->session()->get(User::BROWSER_SESSION) !== $user->browser_session_version)) {
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            $login = redirect()->route('login');

            return $user->is_active ? $login : $login->withErrors(['username' => __('messages.account_disabled')]);
        }

        return $next($request);
    }
}
