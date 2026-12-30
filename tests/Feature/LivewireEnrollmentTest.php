<?php

use App\Models\Setting;
use App\Models\User;
use App\Services\MailSettings;
use App\Services\OidcService;
use Livewire\Livewire;

// Livewire::test() mounts on a synthetic route without the web middleware.
// Use the signed root snapshot issued to the browser by each real page.
function enrollmentUpdate(string $route, string $method, array $params = [], array $updates = []): array
{
    $html = test()->get(route($route))->assertOk()->getContent();
    $snapshot = (string) str($html)->betweenFirst('wire:snapshot="', '"');

    return [
        'snapshot' => htmlspecialchars_decode($snapshot, ENT_QUOTES | ENT_SUBSTITUTE),
        'calls' => [compact('method', 'params')],
        'updates' => $updates,
    ];
}

function requireEnrollmentEmail(): void
{
    Setting::put('smtp_enabled', '1');
    Setting::put('smtp_host', 'smtp.example.com');
    Setting::put('smtp_from_address', 'console@example.com');
    Setting::put('email_login_verification', '1');
}

it('rechecks the original page when 2FA becomes mandatory after opening it', function () {
    $user = User::factory()->create(['name' => 'Original']);
    $this->actingAs($user);
    $profile = enrollmentUpdate('account', 'saveProfile', updates: ['name' => 'Changed']);
    Setting::put('two_factor_required', '1');

    $this->postJson(Livewire::getUpdateUri(), ['components' => [$profile]], ['X-Livewire' => 'true'])
        ->assertRedirect(route('account.two-factor'));
    expect($user->fresh()->name)->toBe('Original');
});

it('lets the two-factor wizard start even with both requirements active', function () {
    Setting::put('two_factor_required', '1');
    requireEnrollmentEmail();
    $this->actingAs(User::factory()->create(['email' => null]));
    $setup = enrollmentUpdate('account.two-factor', 'startSetup');

    $this->postJson(Livewire::getUpdateUri(), ['components' => [$setup]], ['X-Livewire' => 'true'])
        ->assertOk()->assertSessionHas('2fa_setup_secret');
});

it('checks each bundled page when an email becomes mandatory', function () {
    $user = User::factory()->create(['email' => null]);
    $this->actingAs($user);
    $devices = enrollmentUpdate('devices', 'sortBy', ['alias']);
    requireEnrollmentEmail();
    $setup = enrollmentUpdate('account.two-factor', 'cancelSetup');

    $this->postJson(Livewire::getUpdateUri(), ['components' => [$setup, $devices]], ['X-Livewire' => 'true'])
        ->assertRedirect(route('account'));
    expect($user->fresh()->devices_sort)->toBeNull();
});

it('rechecks mail repair restrictions for every signed page in a bundled update', function () {
    $admin = User::factory()->admin()->create(['email' => 'repair@example.com']);
    $this->actingAs($admin);
    $devices = enrollmentUpdate('devices', 'sortBy', ['alias']);
    $profile = enrollmentUpdate('account', 'saveProfile', updates: ['name' => 'Repairer']);
    requireEnrollmentEmail();
    app(MailSettings::class)->recordFailure('Connection refused');
    $this->withSession(['mail_repair' => true])
        ->postJson(Livewire::getUpdateUri(), ['components' => [$profile, $devices]], ['X-Livewire' => 'true'])
        ->assertRedirect(route('settings', ['tab' => 'email']));
    expect($admin->fresh()->devices_sort)->toBeNull();
});

it('allows the missing email to be saved through the account page', function () {
    requireEnrollmentEmail();
    $user = User::factory()->create(['email' => null]);
    $this->actingAs($user);
    $profile = enrollmentUpdate('account', 'saveProfile', updates: ['email' => 'updated@example.com']);

    $this->postJson(Livewire::getUpdateUri(), ['components' => [$profile]], ['X-Livewire' => 'true'])
        ->assertOk();
    expect($user->fresh()->email)->toBe('updated@example.com');
});

it('preserves the SSO session exemption on Livewire updates', function () {
    Setting::put('two_factor_required', '1');
    requireEnrollmentEmail();
    $user = User::factory()->create(['email' => null]);
    $this->actingAs($user)->withSession([OidcService::SESSION_PROVIDER => true]);
    $devices = enrollmentUpdate('devices', 'sortBy', ['alias']);

    $this->postJson(Livewire::getUpdateUri(), ['components' => [$devices]], ['X-Livewire' => 'true'])
        ->assertOk();
    expect($user->fresh()->devices_sort)->toBe('alias');
});
