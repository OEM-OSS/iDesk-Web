<?php

use App\Livewire\AccountProfile;
use App\Livewire\InvitationManager;
use App\Livewire\UserList;
use App\Models\ApiToken;
use App\Models\Invitation;
use App\Models\PasswordReset;
use App\Models\Setting;
use App\Models\User;
use App\Services\OidcUserResolver;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

it('reserves account email regardless of case across console forms', function () {
    $owner = User::factory()->create(['email' => 'Owner@Example.com']);
    $admin = User::factory()->admin()->create();
    $otherCase = 'owner@example.com';
    expect(User::emailTaken($otherCase))->toBeTrue()
        ->and(User::emailTaken($otherCase, $owner->id))->toBeFalse();

    Livewire::actingAs($admin)->test(AccountProfile::class)
        ->set('email', $otherCase)->call('saveProfile')->assertHasErrors('email');
    Livewire::actingAs($admin)->test(UserList::class)
        ->call('create')->set('username', 'new-account')->set('password', 'example-password')
        ->set('email', $otherCase)->call('save')->assertHasErrors('email');
    Livewire::actingAs($admin)->test(InvitationManager::class)
        ->set('username', 'new-invite')->set('email', $otherCase)->call('save')->assertHasErrors('email');
    expect(Invitation::count())->toBe(0);

    Livewire::actingAs($owner)->test(AccountProfile::class)
        ->set('email', $otherCase)->call('saveProfile')->assertHasNoErrors();
    expect($owner->fresh()->email)->toBe($otherCase);
});

it('refuses a case-only email collision through the bearer-authenticated admin API', function () {
    $admin = User::factory()->admin()->create(['email' => 'Owner@Example.com']);
    [, $token] = ApiToken::issue($admin, 'User manager', ['user' => 'rw']);
    $this->postJson('/api/v1/users', [
        'username' => 'api-new', 'email' => 'owner@example.com', 'password' => 'example-password',
    ], ['Authorization' => 'Bearer '.$token])->assertUnprocessable()->assertJsonValidationErrors('email');
    expect(User::sole()->id)->toBe($admin->id);
});

it('refuses case variants of a live invitation and rechecks its email before redemption and resend', function () {
    Mail::fake();
    $admin = User::factory()->admin()->create();
    [$invitation, $plain] = Invitation::issue([
        'email' => 'Newbie@example.com', 'username' => 'newbie',
    ], $admin);
    Livewire::actingAs($admin)->test(InvitationManager::class)
        ->set('email', 'newbie@example.com')->set('username', 'another')
        ->call('save')->assertHasErrors('email');
    User::factory()->create(['email' => 'NEWBIE@example.com']);
    Livewire::actingAs($admin)->test(InvitationManager::class)
        ->call('resend', $invitation->id)->assertHasErrors('email');
    expect($invitation->fresh()->token_hash)->toBe($invitation->token_hash);
    Mail::assertNothingSent();

    auth()->logout();
    $this->from(route('invite.show', $plain))->post(route('invite.accept', $plain), [
        'password' => 'good-password', 'password_confirmation' => 'good-password',
    ])->assertSessionHasErrors('password');
    expect($invitation->fresh()->accepted_at)->toBeNull()
        ->and(User::where('username', 'newbie')->exists())->toBeFalse();
});

it('rejects ambiguous email identifiers in the database or at first linking and reset', function () {
    $owner = User::factory()->create(['username' => 'first', 'email' => 'Shared@example.com']);
    $duplicate = fn () => User::factory()->create(['username' => 'second', 'email' => 'shared@example.com']);
    if (DB::connection()->getDriverName() !== 'sqlite') {
        expect($duplicate)->toThrow(UniqueConstraintViolationException::class);
        expect(User::sole()->id)->toBe($owner->id)
            ->and($owner->fresh()->email)->toBe('Shared@example.com')
            ->and($owner->fresh()->oidc_sub)->toBeNull();

        return;
    }

    // Older SQLite databases can already contain both spellings.
    $duplicate();
    Mail::fake();
    Setting::put('smtp_enabled', '1');
    Setting::put('smtp_host', 'smtp.example.com');
    Setting::put('smtp_from_address', 'console@example.com');
    Setting::put('oidc_new_user_policy', 'active');
    $result = app(OidcUserResolver::class)->resolve([
        'iss' => 'https://idp.example.com', 'sub' => 'ambiguous',
        'email' => 'shared@example.com', 'email_verified' => true,
    ]);
    expect($result['status'])->toBe('denied')
        ->and(User::whereNotNull('oidc_sub')->exists())->toBeFalse()
        ->and(User::count())->toBe(2);
    foreach (['shared@example.com', 'first'] as $login) {
        $this->post(route('password.email'), compact('login'))->assertSessionHas('status', __('messages.reset_neutral'));
    }
    Mail::assertNothingSent();
    expect(PasswordReset::count())->toBe(0);
});
