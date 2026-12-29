<?php

namespace App\Livewire;

use App\Models\ConsoleAudit;
use App\Models\User;
use App\Support\ConsoleLocale;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Livewire\Component;

/**
 * "My Account" — the signed-in user's own profile and password (PLAN A6).
 *
 * Available to every user, not just administrators: before this existed a
 * non-admin had no route to their own settings at all, which also made the
 * "require 2FA" setting unusable for them (enforcement redirected to a screen
 * nothing linked to).
 *
 * Scope is deliberately narrow — display name, email, password. Anything that
 * grants privilege (admin flag, group membership, enable/disable) stays in the
 * admin-only Users screen so a user can never widen their own access here.
 */
class AccountProfile extends Component
{
    public string $name = '';

    public string $email = '';

    public string $currentPassword = '';

    public string $password = '';

    public string $passwordConfirmation = '';

    public bool $profileSaved = false;

    public bool $passwordSaved = false;

    /** dark, light or system (issue #94). */
    public string $theme = 'dark';

    /** Console language: a code from User::LOCALES, or '' to follow the browser. */
    public string $locale = '';

    public function boot(): void
    {
        abort_unless(auth()->user()?->is_active, 403);
    }

    public function mount(): void
    {
        $user = $this->user();

        $this->name = (string) ($user->name ?? '');
        $this->email = (string) ($user->email ?? '');
        $this->theme = $user->themePreference();
        // A saved language from an older installation now follows the browser.
        $this->locale = ConsoleLocale::fromTag($user->locale) ?? '';
    }

    public function saveProfile(): void
    {
        $user = $this->user();

        $validated = $this->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id), User::emailFree($user->id)],
        ]);

        $user = DB::transaction(function () use ($validated) {
            $current = $this->lockAccount();
            $current->forceFill([
                'name' => $validated['name'] !== '' ? $validated['name'] : null,
                'email' => $validated['email'] !== '' ? $validated['email'] : null,
            ]);
            if ($current->isDirty('email')) {
                $current->discardUnusedPasswordResets();
            }
            $current->saveOrFail();

            return $current;
        }, 3);
        Auth::setUser($user);
        ConsoleAudit::record('account.update', 'Updated own profile', 'user', (string) $user->id);

        $this->profileSaved = true;
    }

    public function updatePassword(): void
    {
        $user = $this->user();

        // Provisioned SSO accounts have no usable password to change, and the
        // form isn't rendered for them — guard the action too, since a Livewire
        // call doesn't have to come from the rendered UI.
        if ($user->isSsoProvisioned()) {
            $this->addError('currentPassword', __('messages.sso_only_account'));

            return;
        }

        $this->validate([
            'currentPassword' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'same:passwordConfirmation'],
            'passwordConfirmation' => ['required', 'string'],
        ], [
            'password.same' => __('messages.new_passwords_mismatch'),
            'passwordConfirmation.required' => __('messages.confirm_new_password'),
        ]);

        // Proving knowledge of the current password is what stops a hijacked
        // session from locking the real owner out.
        $user = DB::transaction(function () {
            $current = $this->lockAccount();
            if ($current->isSsoProvisioned() || ! Hash::check($this->currentPassword, $current->password)) {
                return null;
            }
            $current->forceFill(['password' => $this->password])->revokeBrowserSessions();
            $current->discardUnusedPasswordResets();

            return $current;
        }, 3);
        if (! $user) {
            $this->addError('currentPassword', __('messages.wrong_current_password'));

            return;
        }

        // Rotate the session id after a credential change, and keep this
        // session signed in as the same user.
        Auth::setUser($user);

        if (request()->hasSession()) {
            request()->session()->regenerate(true);
            request()->session()->put(User::BROWSER_SESSION, $user->browser_session_version);
        }

        ConsoleAudit::record('account.password', 'Changed own password', 'user', (string) $user->id);

        $this->reset('currentPassword', 'password', 'passwordConfirmation');
        $this->passwordSaved = true;
    }

    private function user(): User
    {
        return Auth::user();
    }

    private function lockAccount(): User
    {
        $session = $this->user();
        $user = User::query()->lockForUpdate()->findOrFail($session->id);
        abort_unless($user->is_active && ! $user->isSsoPending()
            && $user->browser_session_version === $session->browser_session_version, 403);

        return $user;
    }

    /** Saved as soon as it is picked, and applied to the open page. */
    public function updatedTheme(): void
    {
        $this->validate(['theme' => ['required', Rule::in(User::THEMES)]]);

        $this->user()->forceFill(['theme' => $this->theme])->save();
        $this->dispatch('rd-theme', theme: $this->theme);
    }

    /** Saved as soon as it is picked; the reload re-renders the page in the new language. */
    public function updatedLocale(): void
    {
        $this->validate(['locale' => ['nullable', Rule::in(array_keys(User::LOCALES))]]);

        $this->user()->forceFill(['locale' => $this->locale ?: null])->save();

        // "Match browser" must not be overridden by an earlier menu pick.
        $this->locale === '' ? session()->forget('locale') : session()->put('locale', $this->locale);
        $this->redirectRoute('account', navigate: false);
    }

    public function render()
    {
        return view('livewire.account-profile', [
            'user' => $this->user(),
        ]);
    }
}
