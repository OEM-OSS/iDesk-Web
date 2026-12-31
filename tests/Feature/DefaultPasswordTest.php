<?php

use App\Models\ClientToken;
use App\Models\ConsoleAudit;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DockerSeeder;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Hash;

function defaultPasswordAdmin(): User
{
    $env = Env::getRepository();
    $previous = $env->get('IDESK_ADMIN_PASSWORD');
    try {
        $env->set('IDESK_ADMIN_PASSWORD', User::DEFAULT_PASSWORD);
        test()->seed(DockerSeeder::class);
    } finally {
        $previous === null ? $env->clear('IDESK_ADMIN_PASSWORD') : $env->set('IDESK_ADMIN_PASSWORD', $previous);
    }

    return User::sole();
}

it('holds the first administrator at the password form', function () {
    $admin = defaultPasswordAdmin();
    expect($admin->must_change_password)->toBeTrue();

    $this->post(route('login.attempt'), ['username' => 'admin', 'password' => User::DEFAULT_PASSWORD]);
    $this->assertAuthenticatedAs($admin);
    foreach (['overview', 'devices', 'account', 'users', 'settings'] as $route) {
        $this->get(route($route))->assertRedirect(route('password.change'));
    }
    $this->getJson(route('devices'))->assertForbidden();
    $this->get(route('password.change'))->assertOk()->assertSee('still has the default password');
    $this->post(route('logout'));
    $this->assertGuest();
});

it('flags the administrator created by the sample seeder too', function () {
    $this->seed(DatabaseSeeder::class);
    expect(User::sole()->needsNewPassword())->toBeTrue();
});

it('revokes other access but keeps the current browser signed in after changing the password', function () {
    $admin = defaultPasswordAdmin();
    $oldVersion = $admin->browser_session_version;
    ClientToken::issue($admin);
    $this->post(route('login.attempt'), ['username' => 'admin', 'password' => User::DEFAULT_PASSWORD]);
    $session = session()->getId();
    $response = $this->post(route('password.change.save'), [
        'password' => 'a-better-one', 'password_confirmation' => 'a-better-one',
    ])->assertRedirect(route('overview'));

    $admin->refresh();
    expect($admin->must_change_password)->toBeFalse()
        ->and(Hash::check('a-better-one', $admin->password))->toBeTrue()
        ->and(ClientToken::count())->toBe(0)
        ->and(ConsoleAudit::where('action', 'account.password')->where('user_id', $admin->id)->count())->toBe(1)
        ->and($admin->browser_session_version)->not->toBe($oldVersion)
        ->and(session()->getId())->not->toBe($session);
    $response->assertSessionHas(User::BROWSER_SESSION, $admin->browser_session_version);
    $this->get(route('overview'))->assertOk();
    $this->withSession([User::BROWSER_SESSION => $oldVersion])->get(route('overview'))->assertRedirect(route('login'));
});

it('rejects the default password, short passwords and mismatches', function (string $new, string $again) {
    $admin = defaultPasswordAdmin();
    $this->actingAs($admin)->post(route('password.change.save'), [
        'password' => $new, 'password_confirmation' => $again,
    ])->assertSessionHasErrors('password');
    expect($admin->refresh()->must_change_password)->toBeTrue();
})->with([
    'default' => [User::DEFAULT_PASSWORD, User::DEFAULT_PASSWORD],
    'short' => ['short', 'short'],
    'mismatch' => ['long-enough', 'something-else'],
]);

it('refuses component actions while a password change is required', function () {
    $this->actingAs(defaultPasswordAdmin());
    $update = collect(app('router')->getRoutes())->first(fn ($route) => str_ends_with((string) $route->getName(), 'livewire.update'));
    $this->post('/'.$update->uri(), [], ['X-Livewire' => '1'])->assertForbidden();
});

it('flags an older account only after verifying its password', function () {
    $user = User::factory()->create(['username' => 'old', 'password' => User::DEFAULT_PASSWORD]);
    $this->post(route('login.attempt'), ['username' => 'old', 'password' => 'incorrect']);
    expect($user->refresh()->must_change_password)->toBeFalse();
    $this->post(route('login.attempt'), ['username' => 'old', 'password' => User::DEFAULT_PASSWORD]);
    expect($user->refresh()->must_change_password)->toBeTrue();
    $this->get(route('overview'))->assertRedirect(route('password.change'));
});

it('requires the change before enrolling a second factor', function () {
    Setting::put('two_factor_required', '1');
    $this->actingAs(defaultPasswordAdmin())->get(route('overview'))->assertRedirect(route('password.change'));
    $this->get(route('password.change'))->assertOk();
    $this->post(route('password.change.save'), [
        'password' => 'a-better-one', 'password_confirmation' => 'a-better-one',
    ])->assertRedirect(route('overview'));
    $this->get(route('overview'))->assertRedirect(route('account.two-factor'));
});

it('refuses a client token on a legacy default password until another password is set', function () {
    $user = User::factory()->create(['username' => 'old', 'password' => User::DEFAULT_PASSWORD]);
    $body = ['username' => 'old', 'password' => User::DEFAULT_PASSWORD, 'id' => '123456789', 'uuid' => 'test-device'];
    $this->postJson('/api/login', $body)->assertOk()
        ->assertJsonPath('error', fn ($error) => str_contains($error, 'needs a new password'));
    expect(ClientToken::count())->toBe(0)
        ->and($user->refresh()->must_change_password)->toBeTrue();
    $user->update(['password' => 'a-better-one']);
    expect($user->refresh()->must_change_password)->toBeFalse();
    $this->postJson('/api/login', ['password' => 'a-better-one'] + $body)->assertOk()
        ->assertJsonPath('type', 'access_token');
});

it('requires an actual pending flag to use this change form', function () {
    $user = User::factory()->admin()->create();
    $this->actingAs($user)->get(route('password.change'))->assertRedirect(route('overview'));
    $this->post(route('password.change.save'), [
        'password' => 'taken-over', 'password_confirmation' => 'taken-over',
    ])->assertRedirect(route('overview'));
    expect(Hash::check('taken-over', $user->refresh()->password))->toBeFalse();
});

it('rechecks the locked account after another browser changes its password', function () {
    $stale = defaultPasswordAdmin();
    $current = $stale->fresh();
    $current->forceFill(['password' => 'already-changed'])->revokeAllAccess();
    $stale->flagDefaultPassword(User::DEFAULT_PASSWORD);
    $this->actingAs($stale)->post(route('password.change.save'), [
        'password' => 'stale-write', 'password_confirmation' => 'stale-write',
    ])->assertForbidden();
    expect(Hash::check('already-changed', $current->refresh()->password))->toBeTrue()
        ->and($current->must_change_password)->toBeFalse();
});

it('flags only administrators with the initial password during the upgrade backfill', function () {
    $default = User::factory()->admin()->create(['password' => User::DEFAULT_PASSWORD]);
    $own = User::factory()->admin()->create();
    $other = User::factory()->create(['password' => User::DEFAULT_PASSWORD]);
    $migration = require database_path('migrations/2026_12_31_000001_add_must_change_password_to_users_table.php');
    $migration->up();

    expect($default->refresh()->must_change_password)->toBeTrue()
        ->and($own->refresh()->must_change_password)->toBeFalse()
        ->and($other->refresh()->must_change_password)->toBeFalse();
});

it('allows an explicit opt-out without discarding the flag', function () {
    config(['idesk.force_password_change' => false]);
    $admin = defaultPasswordAdmin();
    $this->actingAs($admin)->get(route('overview'))->assertOk();
    expect($admin->refresh()->must_change_password)->toBeTrue();
});
