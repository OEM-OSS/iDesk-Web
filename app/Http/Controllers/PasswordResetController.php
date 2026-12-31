<?php

namespace App\Http\Controllers;

use App\Mail\PasswordResetLink;
use App\Models\ConsoleAudit;
use App\Models\PasswordReset;
use App\Models\User;
use App\Services\MailSettings;
use App\Services\OidcService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;

/**
 * Self-service password reset.
 *
 * Only reachable when a relay is configured — without one the link could never
 * arrive, and offering a dead "forgot password" is worse than offering none.
 */
class PasswordResetController extends Controller
{
    public function __construct(
        private readonly MailSettings $mail,
        private readonly OidcService $oidc,
    ) {}

    public function showRequest(): View|RedirectResponse
    {
        if (! $this->available()) {
            return redirect()->route('login');
        }

        return view('auth.password-request');
    }

    public function sendLink(Request $request): RedirectResponse
    {
        if (! $this->available()) {
            return redirect()->route('login');
        }

        $request->validate(['login' => ['required', 'string', 'max:255']]);
        $login = trim((string) $request->input('login'));
        $ip = $request->ip();

        // Defer lookup and issuance as well as SMTP for every valid request.
        // Keep the HTTP request, credentials and reset token out of the job.
        dispatch(static function (PasswordResetController $controller) use ($login, $ip): void {
            $controller->sendRequestedLink($login, $ip);
        })->afterResponse();

        return back()->with('status', __('messages.reset_neutral'));
    }

    public function sendRequestedLink(string $login, ?string $ip): void
    {
        $user = User::forLogin($login);
        if (! $user) {
            $matches = User::query()->whereRaw('LOWER(email) = LOWER(?)', [$login])->limit(2)->get();
            $user = $matches->count() === 1 ? $matches->first() : null;
        } elseif ($user->email && User::emailTaken($user->email, $user->id)) {
            // A username must not bypass an ambiguous delivery address either.
            $user = null;
        }

        if ($user && $this->mayReset($user)) {
            $this->dispatchLink($user, $ip);
        } elseif ($user) {
            Log::info('Password reset refused', ['reason' => $this->refusal($user)]);
        }
    }

    public function showReset(Request $request, string $token): View|RedirectResponse
    {
        if (! $this->available() || ! PasswordReset::findValid($token)) {
            return redirect()->route('login')
                ->withErrors(['username' => __('messages.reset_invalid')]);
        }

        return view('auth.password-reset', ['token' => $token]);
    }

    public function reset(Request $request, string $token): RedirectResponse
    {
        if (! $this->available()) {
            return redirect()->route('login');
        }

        $request->validate([
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $reset = PasswordReset::findValid($token);

        if (! $reset || ! $reset->user || ! $this->mayReset($reset->user)) {
            return redirect()->route('login')
                ->withErrors(['username' => __('messages.reset_invalid')]);
        }

        $user = DB::transaction(function () use ($reset, $request) {
            $user = User::query()->lockForUpdate()->find($reset->user_id);
            if (! $user || ! $this->mayReset($user) || $reset->expires_at->isPast() || ! $reset->claim()) {
                return null;
            }
            $user->forceFill(['password' => $request->input('password')])->revokeAllAccess();
            ConsoleAudit::record('account.password_reset', 'Reset own password via email link', 'user', (string) $user->id, $user);

            return $user;
        }, 3);
        if (! $user) {
            return redirect()->route('login')
                ->withErrors(['username' => __('messages.reset_used')]);
        }

        return redirect()->route('login')
            ->with('status', __('messages.password_reset_done'));
    }

    /** Send the link. Failures are logged, never surfaced (see NEUTRAL). */
    private function dispatchLink(User $user, ?string $ip): void
    {
        // Serialize issuance with email changes and revocation. A lookup that
        // saw the old mailbox must never mint a link after that mailbox changed.
        $issued = DB::transaction(function () use ($user, $ip) {
            $current = User::query()->lockForUpdate()->find($user->id);
            if (! $current || ! $this->mayReset($current) || $current->email !== $user->email
                || $current->browser_session_version !== $user->browser_session_version
                || User::emailTaken($current->email, $current->id)) {
                return null;
            }

            return PasswordReset::issue($current, $ip);
        }, 3);
        if (! $issued) {
            return;
        }
        [$reset, $plain] = $issued;

        try {
            $this->mail->apply();
            Mail::to($user->email)->send(new PasswordResetLink(
                $user,
                $this->resetUrl($plain),
                PasswordReset::TTL_MINUTES,
                $ip,
            ));
        } catch (\Throwable $e) {
            // Retire the token we just minted — a link nobody received should
            // not sit valid for an hour.
            $reset->claim();
            Log::warning('Password reset email failed', ['exception' => $e::class]);
        }
    }

    /** The caller of the public reset form must never choose the link's host. */
    private function resetUrl(string $plain): string
    {
        return rtrim((string) config('app.url'), '/')
            .route('password.reset', ['token' => $plain], false);
    }

    /**
     * Can this account be reset by email at all?
     *
     * A provisioned SSO account has no usable password to reset, and a disabled
     * account must not be recoverable by its holder — that is the point of
     * disabling it.
     */
    private function mayReset(User $user): bool
    {
        return $user->is_active
            && ! $user->isSsoProvisioned()
            && ! $user->isSsoPending()
            && trim((string) $user->email) !== '';
    }

    private function refusal(User $user): string
    {
        return match (true) {
            ! $user->is_active => 'account disabled',
            $user->isSsoProvisioned() => 'SSO-provisioned account has no password',
            $user->isSsoPending() => 'account awaiting approval',
            default => 'no email address on the account',
        };
    }

    /**
     * Reset is offered only with a working relay, and never while password
     * sign-in is switched off — resetting a password you cannot use is noise.
     */
    private function available(): bool
    {
        return $this->mail->isEnabled() && ! $this->oidc->localLoginDisabled();
    }
}
