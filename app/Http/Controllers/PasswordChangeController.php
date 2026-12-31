<?php

namespace App\Http\Controllers;

use App\Models\ConsoleAudit;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PasswordChangeController extends Controller
{
    public function show(Request $request): View|RedirectResponse
    {
        return $request->user()->needsNewPassword()
            ? view('auth.password-change')
            : redirect()->route('overview');
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (! $user->needsNewPassword()) {
            return redirect()->route('overview');
        }

        $validated = $request->validate([
            'password' => ['required', 'string', 'min:8', 'confirmed', Rule::notIn([User::DEFAULT_PASSWORD])],
        ], [
            'password.confirmed' => __('messages.new_passwords_mismatch'),
            'password.not_in' => __('messages.password_is_default'),
        ]);

        $current = DB::transaction(function () use ($user, $validated) {
            $current = User::lockForUpdate()->find($user->id);
            abort_unless($current?->is_active && ! $current->isSsoPending()
                && $current->browser_session_version === $user->browser_session_version
                && $current->needsNewPassword(), 403);

            $current->forceFill(['password' => $validated['password']])->revokeAllAccess();
            ConsoleAudit::record('account.password', 'Changed own password', 'user', (string) $current->id, $current);

            return $current;
        }, 3);

        Auth::setUser($current);
        $request->session()->regenerate(true);
        $request->session()->put(User::BROWSER_SESSION, $current->browser_session_version);

        return redirect()->intended(route('overview'));
    }
}
