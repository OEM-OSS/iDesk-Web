<?php

use App\Jobs\SendPasswordResetLink;
use App\Livewire\AccountProfile;
use App\Livewire\UserList;
use App\Mail\PasswordResetLink;
use App\Models\ApiToken;
use App\Models\ClientToken;
use App\Models\ConsoleAudit;
use App\Models\LoginLog;
use App\Models\PasswordReset;
use App\Models\Setting;
use App\Models\User;
use App\Services\OidcUserResolver;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| Self-service password reset
|--------------------------------------------------------------------------
| Offered only with a working relay. The request form is the one place an
| outsider can probe for accounts, so every outcome must look identical.
*/

beforeEach(function () {
    Mail::fake();
    Setting::put('smtp_enabled', '1');
    Setting::put('smtp_host', 'smtp.example.com');
    Setting::put('smtp_from_address', 'console@example.com');
});

/** Ask for a link and return the plaintext token that was emailed. */
function requestReset(string $login): ?string
{
    test()->post(route('password.email'), ['login' => $login]);

    $token = null;
    Mail::assertSent(PasswordResetLink::class, function ($mail) use (&$token) {
        preg_match('/reset-password\/([A-Za-z0-9_]+)/', $mail->resetUrl, $m);
        $token = $m[1] ?? null;

        return true;
    });

    return $token;
}

it('retires only unused pre-upgrade links and never revives them on rollback', function () {
    $user = User::factory()->create();
    [$used] = PasswordReset::issue($user);
    expect($used->claim())->toBeTrue();
    [, $live] = PasswordReset::issue($user);
    [, $other] = PasswordReset::issue(User::factory()->create());
    $expired = PasswordReset::create([
        'user_id' => $user->id, 'token_hash' => hash('sha256', 'expired-before-upgrade'),
        'expires_at' => now()->subMinute(),
    ]);
    expect(PasswordReset::findValid($live))->not->toBeNull()
        ->and(PasswordReset::findValid($other))->not->toBeNull();

    $migration = require database_path('migrations/2026_12_29_000004_retire_unused_password_resets.php');
    $migration->up();
    $migration->up();
    expect(PasswordReset::findValid($live))->toBeNull()
        ->and(PasswordReset::findValid($other))->toBeNull()
        ->and($expired->fresh())->toBeNull()
        ->and($used->fresh()->used_at)->not->toBeNull();
    [, $new] = PasswordReset::issue($user);
    $migration->down();
    expect(PasswordReset::findValid($new))->not->toBeNull()
        ->and(PasswordReset::findValid($other))->toBeNull()
        ->and($used->fresh()->used_at)->not->toBeNull();
});

it('uses the configured public URL for reset links regardless of the request host', function () {
    config(['app.url' => 'https://console.example.com:8443/support/']);
    User::factory()->create(['username' => 'alice', 'email' => 'alice@example.com']);

    $this->post('http://other.example.net/forgot-password', ['login' => 'alice'], [
        'X-Forwarded-Host' => 'other.example.net',
    ]);

    Mail::assertSent(PasswordResetLink::class, fn ($mail) => str_starts_with(
        $mail->resetUrl, 'https://console.example.com:8443/support/reset-password/',
    ));
});

it('warns about local reset link addresses in email settings', function (string $url) {
    $this->actingAs(User::factory()->admin()->create());
    config(['app.url' => $url]);
    $this->get(route('settings', ['tab' => 'email']))->assertOk()->assertSee('Password reset links are built from APP_URL');

    config(['app.url' => 'https://console.example.com']);
    $this->get(route('settings', ['tab' => 'email']))->assertOk()->assertDontSee('Password reset links are built from APP_URL');
})->with(['http://localhost', 'http://127.0.0.1:8080', 'http://[::1]']);

// --- Availability ----------------------------------------------------------

it('discards all unused recovery links on access revocation, password change or mailbox replacement', function (string $change) {
    $user = User::factory()->create(['email' => 'old@example.com', 'password' => 'old-password-123']);
    [$used] = PasswordReset::issue($user);
    expect($used->claim())->toBeTrue();
    [, $plain] = PasswordReset::issue($user);
    PasswordReset::create([
        'user_id' => $user->id, 'token_hash' => hash('sha256', 'expired-link'),
        'expires_at' => now()->subMinute(),
    ]);
    [, $other] = PasswordReset::issue(User::factory()->create());
    [$client] = ClientToken::issue($user);
    [$api] = ApiToken::issue($user, 'Automation', ['device' => 'r']);

    switch ($change) {
        case 'revocation':
            $user->revokeAllAccess();
            break;
        case 'password':
            Livewire::actingAs($user)->test(AccountProfile::class)
                ->set('currentPassword', 'old-password-123')
                ->set('password', 'changed-password-456')->set('passwordConfirmation', 'changed-password-456')
                ->call('updatePassword')->assertHasNoErrors()->assertSet('passwordSaved', true);
            break;
        case 'profile':
            Livewire::actingAs($user)->test(AccountProfile::class)
                ->set('email', 'new@example.com')->call('saveProfile')->assertHasNoErrors();
            break;
        case 'administrator':
            Livewire::actingAs(User::factory()->admin()->create())->test(UserList::class)
                ->call('edit', $user->id)->set('email', 'new@example.com')->call('save')->assertHasNoErrors();
            break;
        case 'directory':
            $user->forceFill(['oidc_iss' => 'https://issuer.test', 'oidc_sub' => 'known'])->save();
            $result = app(OidcUserResolver::class)->resolve([
                'iss' => 'https://issuer.test', 'sub' => 'known', 'email' => 'new@example.com',
            ]);
            expect($result['status'])->toBe('ok');
            break;
    }
    expect(PasswordReset::findValid($plain))->toBeNull()
        ->and(PasswordReset::where('user_id', $user->id)->whereNull('used_at')->count())->toBe(0)
        ->and($used->fresh()->used_at)->not->toBeNull()
        ->and(PasswordReset::findValid($other))->not->toBeNull()
        ->and($client->fresh() !== null)->toBe($change !== 'revocation')
        ->and($api->fresh() !== null)->toBe($change !== 'revocation');
    if (in_array($change, ['profile', 'administrator', 'directory'], true)) {
        expect($user->fresh()->email)->toBe('new@example.com');
    }
})->with(['revocation', 'password', 'profile', 'administrator', 'directory']);

it('preserves recovery links for a display name change alone', function () {
    $user = User::factory()->create(['email' => 'kept@example.com']);
    [, $plain] = PasswordReset::issue($user);
    Livewire::actingAs($user)->test(AccountProfile::class)
        ->set('name', 'New display name')->call('saveProfile')->assertHasNoErrors();
    expect(PasswordReset::findValid($plain))->not->toBeNull();
});

it('does not issue a link to a mailbox changed after the recovery lookup', function () {
    $user = User::factory()->create(['username' => 'lookup', 'email' => 'old@example.com']);
    User::retrieved(function (User $found) use ($user) {
        if ($found->is($user) && $found->email === 'old@example.com') {
            User::whereKey($found->id)->update(['email' => 'new@example.com']);
        }
    });
    $this->post(route('password.email'), ['login' => $user->username])
        ->assertSessionHas('status', __('messages.reset_neutral'));
    expect(PasswordReset::count())->toBe(0);
    Mail::assertNothingSent();
});

it('is not offered when email is unconfigured', function () {
    Setting::put('smtp_enabled', '0');

    $this->get(route('login'))->assertDontSee('Forgot password?');
    $this->get(route('password.request'))->assertRedirect(route('login'));
});

it('is offered once email is configured', function () {
    $this->get(route('login'))->assertSee('Forgot password?');
    $this->get(route('password.request'))->assertOk();
});

it('is withdrawn when password sign-in is disabled', function () {
    // Resetting a password you are not allowed to use is noise.
    Setting::put('oidc_enabled', '1');
    Setting::put('oidc_discovery_url', 'https://idp.test');
    Setting::put('oidc_client_id', 'client');
    Setting::put('oidc_client_secret', \Illuminate\Support\Facades\Crypt::encryptString('s'));
    Setting::put('oidc_disable_local_login', '1');

    $this->get(route('password.request'))->assertRedirect(route('login'));
});

// --- Account enumeration ---------------------------------------------------

it('defers lookup, token issuance and mail until after the neutral response', function (string $login) {
    User::factory()->create(['username' => 'known', 'email' => 'known@example.com']);
    Bus::fake();
    $this->post(route('password.email'), ['login' => $login])
        ->assertSessionHas('status', __('messages.reset_neutral'));
    Bus::assertDispatchedAfterResponse(SendPasswordResetLink::class);
    expect(PasswordReset::count())->toBe(0);
    Mail::assertNothingSent();
})->with(['known', 'missing']);

it('answers identically for a real and an unknown account', function () {
    User::factory()->create(['username' => 'real', 'email' => 'real@example.com']);

    $hit = $this->post(route('password.email'), ['login' => 'real']);
    $miss = $this->post(route('password.email'), ['login' => 'nobody']);

    expect(session('status'))->not->toBeNull();
    $hit->assertSessionHas('status', session('status'));
    $miss->assertSessionHas('status', session('status'));
});

it('says the same thing for an account with no email', function () {
    User::factory()->create(['username' => 'noaddr', 'email' => null]);

    $this->post(route('password.email'), ['login' => 'noaddr'])
        ->assertSessionHas('status');

    Mail::assertNothingSent();
});

it('says the same thing for a disabled account, and sends nothing', function () {
    User::factory()->create(['username' => 'off', 'email' => 'off@example.com', 'is_active' => false]);

    $this->post(route('password.email'), ['login' => 'off'])->assertSessionHas('status');

    Mail::assertNothingSent();
});

it('refuses an SSO-provisioned account', function () {
    $user = User::factory()->create(['username' => 'sso', 'email' => 'sso@example.com']);
    $user->forceFill(['auth_provider' => 'oidc'])->save();

    $this->post(route('password.email'), ['login' => 'sso'])->assertSessionHas('status');

    Mail::assertNothingSent();
});

// --- The happy path --------------------------------------------------------

it('emails a link that can be found by username or email', function () {
    User::factory()->create(['username' => 'marc', 'email' => 'marc@example.com']);

    expect(requestReset('marc'))->not->toBeNull();

    Mail::fake();
    expect(requestReset('MARC@EXAMPLE.COM'))->not->toBeNull();
});

it('resets the password through the link', function () {
    $user = User::factory()->create(['username' => 'marc', 'email' => 'marc@example.com', 'password' => 'old-password-1']);
    $token = requestReset('marc');

    $this->get(route('password.reset', ['token' => $token]))->assertOk();
    Mail::assertSentCount(1);

    $this->post(route('password.update', ['token' => $token]), [
        'password' => 'brand-new-password',
        'password_confirmation' => 'brand-new-password',
    ])->assertRedirect(route('login'))->assertSessionHas('status', __('messages.password_reset_done'));

    $audit = ConsoleAudit::where('action', 'account.password_reset')->sole();
    expect(Hash::check('brand-new-password', $user->fresh()->password))->toBeTrue()
        ->and(LoginLog::count())->toBe(0)
        ->and($audit->user_id)->toBe($user->id)
        ->and($audit->target_type)->toBe('user')
        ->and($audit->target_id)->toBe((string) $user->id);
    $this->assertGuest();
});

it('lets the user sign in with the new password', function () {
    $user = User::factory()->create(['username' => 'marc', 'email' => 'marc@example.com', 'password' => 'old-password-1']);
    $token = requestReset('marc');

    $this->post(route('password.update', ['token' => $token]), [
        'password' => 'brand-new-password',
        'password_confirmation' => 'brand-new-password',
    ]);

    $this->post(route('login.attempt'), ['username' => 'marc', 'password' => 'brand-new-password'])
        ->assertRedirect(route('overview'));

    $this->assertAuthenticatedAs($user->fresh());
});

// --- Token discipline ------------------------------------------------------

it('rejects a reused link', function () {
    User::factory()->create(['username' => 'marc', 'email' => 'marc@example.com']);
    $token = requestReset('marc');

    $this->post(route('password.update', ['token' => $token]), [
        'password' => 'first-new-password',
        'password_confirmation' => 'first-new-password',
    ]);

    $this->post(route('password.update', ['token' => $token]), [
        'password' => 'second-new-password',
        'password_confirmation' => 'second-new-password',
    ])->assertRedirect(route('login'));

    expect(Hash::check('first-new-password', User::first()->password))->toBeTrue()
        ->and(ConsoleAudit::where('action', 'account.password_reset')->count())->toBe(1);
});

it('rejects an expired link', function () {
    User::factory()->create(['username' => 'marc', 'email' => 'marc@example.com', 'password' => 'old-password-1']);
    $token = requestReset('marc');

    PasswordReset::query()->update(['expires_at' => now()->subMinute()]);

    $this->post(route('password.update', ['token' => $token]), [
        'password' => 'brand-new-password',
        'password_confirmation' => 'brand-new-password',
    ])->assertRedirect(route('login'));

    expect(Hash::check('old-password-1', User::first()->password))->toBeTrue();
});

it('retires an earlier link when a new one is requested', function () {
    User::factory()->create(['username' => 'marc', 'email' => 'marc@example.com', 'password' => 'old-password-1']);
    $first = requestReset('marc');

    Mail::fake();
    requestReset('marc');

    $this->post(route('password.update', ['token' => $first]), [
        'password' => 'brand-new-password',
        'password_confirmation' => 'brand-new-password',
    ])->assertRedirect(route('login'));

    expect(Hash::check('old-password-1', User::first()->password))->toBeTrue();
});

it('rejects a made-up token', function () {
    $this->get(route('password.reset', ['token' => 'rst_nonsense']))->assertRedirect(route('login'));
});

it('stores the token only as a hash', function () {
    User::factory()->create(['username' => 'marc', 'email' => 'marc@example.com']);
    $token = requestReset('marc');

    $row = PasswordReset::first();

    expect($row->token_hash)->not->toBe($token)
        ->and($row->token_hash)->toBe(hash('sha256', $token));
});

// --- Recovery semantics ----------------------------------------------------

it('revokes existing sessions and client tokens on reset', function () {
    // A reset is the recovery path for a compromised account: whatever the
    // attacker holds has to stop working.
    $user = User::factory()->create(['username' => 'marc', 'email' => 'marc@example.com']);
    ClientToken::issue($user, ['id' => '123', 'uuid' => 'u']);
    [$api] = \App\Models\ApiToken::issue($user, 'Before reset', ['device' => 'r']);

    $token = requestReset('marc');
    $this->post(route('password.update', ['token' => $token]), [
        'password' => 'brand-new-password',
        'password_confirmation' => 'brand-new-password',
    ]);

    expect(ClientToken::query()->where('user_id', $user->id)->count())->toBe(0);
    expect($api->fresh())->toBeNull();
    expect($user->fresh()->browser_session_version)->toHaveLength(32);
});

it('enforces a minimum length on the new password', function () {
    User::factory()->create(['username' => 'marc', 'email' => 'marc@example.com', 'password' => 'old-password-1']);
    $token = requestReset('marc');

    $this->post(route('password.update', ['token' => $token]), [
        'password' => 'short',
        'password_confirmation' => 'short',
    ])->assertSessionHasErrors('password');

    expect(Hash::check('old-password-1', User::first()->password))->toBeTrue();
});

it('requires the confirmation to match', function () {
    User::factory()->create(['username' => 'marc', 'email' => 'marc@example.com', 'password' => 'old-password-1']);
    $token = requestReset('marc');

    $this->post(route('password.update', ['token' => $token]), [
        'password' => 'brand-new-password',
        'password_confirmation' => 'something-else',
    ])->assertSessionHasErrors('password');

    expect(Hash::check('old-password-1', User::first()->password))->toBeTrue();
});

it('still requires the second factor afterwards', function () {
    // A reset must not be a way around 2FA.
    $user = User::factory()->create(['username' => 'marc', 'email' => 'marc@example.com']);
    [$user] = enableTwoFactor($user);

    $token = requestReset('marc');
    $this->post(route('password.update', ['token' => $token]), [
        'password' => 'brand-new-password',
        'password_confirmation' => 'brand-new-password',
    ]);

    $this->post(route('login.attempt'), ['username' => 'marc', 'password' => 'brand-new-password'])
        ->assertRedirect(route('login.2fa'));

    $this->assertGuest();
});
