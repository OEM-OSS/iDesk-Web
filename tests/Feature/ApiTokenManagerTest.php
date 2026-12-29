<?php

use App\Livewire\ApiTokenManager;
use App\Models\ApiToken;
use App\Models\ConsoleAudit;
use App\Models\User;
use Livewire\Livewire;

function tokenAdmin(): User
{
    return User::factory()->admin()->create();
}

it('creates a token, shows the plaintext once, and audits it', function () {
    $admin = tokenAdmin();

    $component = Livewire::actingAs($admin)
        ->test(ApiTokenManager::class)
        ->call('create')
        ->set('name', 'CI pipeline')
        ->set('permissions.device', 'rw')
        ->set('permissions.audit', 'r')
        ->call('save')
        ->assertHasNoErrors();

    $plain = $component->viewData('plaintext');
    expect(get_object_vars($component->instance()))->not->toHaveKey('plaintext');
    $component->assertSee($plain)->call('$refresh')->assertDontSee($plain);
    expect($plain)->toStartWith('idk_')->toHaveLength(44);

    $token = ApiToken::first();
    expect($token)->not->toBeNull()
        ->and($token->name)->toBe('CI pipeline')
        ->and($token->token_prefix)->toBe(substr($plain, 0, 12))
        ->and($token->token_hash)->toBe(hash('sha256', $plain))
        ->and($token->levelFor('device'))->toBe('rw')
        ->and($token->levelFor('audit'))->toBe('r')
        ->and($token->levelFor('user'))->toBe('none');

    expect(ConsoleAudit::where('action', 'api-token.create')->exists())->toBeTrue();
});

it('rejects token issuance with a stale browser session despite a current authenticated user', function () {
    $admin = tokenAdmin();
    $admin->forceFill(['browser_session_version' => str_repeat('b', 32)])->save();
    $form = Livewire::actingAs($admin)->test(ApiTokenManager::class)->call('create')
        ->set('name', 'Stale browser')->set('permissions.device', 'rw');

    // Keep this session on the request instead of dispatching a new Livewire test request.
    request()->setLaravelSession(app('session')->driver());
    request()->session()->put(User::BROWSER_SESSION, str_repeat('a', 32));
    expect(request()->hasSession())->toBeTrue()
        ->and(auth()->user()->browser_session_version)->toBe($admin->fresh()->browser_session_version);

    try {
        $form->instance()->save();
        $this->fail('A stale browser session must not issue a token.');
    } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
        expect($e->getStatusCode())->toBe(403);
    }
    expect(ApiToken::count())->toBe(0)
        ->and(ConsoleAudit::where('action', 'api-token.create')->exists())->toBeFalse();
});

it('refuses token issuance overtaken by a logout or password change', function (string $action) {
    $admin = tokenAdmin();
    $form = Livewire::actingAs($admin)->test(ApiTokenManager::class)->call('create')
        ->set('name', 'Interrupted')->set('permissions.device', 'rw');
    $current = $admin->fresh();
    if ($action === 'logout') {
        $current->revokeAllAccess();
    } else {
        $current->forceFill(['password' => 'new-test-password'])->revokeBrowserSessions();
    }
    $form->call('save')->assertForbidden();
    expect(ApiToken::count())->toBe(0)
        ->and(ConsoleAudit::where('action', 'api-token.create')->exists())->toBeFalse();
})->with(['logout', 'password']);

it('reads the issuing account again after a token form was opened', function () {
    $admin = tokenAdmin();
    $form = Livewire::actingAs($admin)->test(ApiTokenManager::class)->call('create')
        ->set('name', 'Revoked')->set('permissions.device', 'rw');
    User::whereKey($admin->id)->update(['is_admin' => false]);
    $form->call('save')->assertForbidden();
    expect(ApiToken::count())->toBe(0);
});

it('stores an expiry when a lifetime is given', function () {
    Livewire::actingAs(tokenAdmin())
        ->test(ApiTokenManager::class)
        ->call('create')
        ->set('name', 'temp')
        ->set('permissions.user', 'r')
        ->set('expiresDays', 7)
        ->call('save')
        ->assertHasNoErrors();

    expect(ApiToken::first()->expires_at)->not->toBeNull();
});

it('rejects a token with no permissions granted', function () {
    Livewire::actingAs(tokenAdmin())
        ->test(ApiTokenManager::class)
        ->call('create')
        ->set('name', 'useless')
        ->call('save')
        ->assertHasErrors('permissions');

    expect(ApiToken::count())->toBe(0);
});

it('requires a name', function () {
    Livewire::actingAs(tokenAdmin())
        ->test(ApiTokenManager::class)
        ->call('create')
        ->set('permissions.user', 'r')
        ->call('save')
        ->assertHasErrors('name');
});

it('revokes a token and audits it', function () {
    $admin = tokenAdmin();
    [$token] = ApiToken::issue($admin, 'to-revoke', ['user' => 'r']);

    Livewire::actingAs($admin)
        ->test(ApiTokenManager::class)
        ->call('revoke', $token->id);

    expect(ApiToken::find($token->id))->toBeNull()
        ->and(ConsoleAudit::where('action', 'api-token.revoke')->exists())->toBeTrue();
});

it('renders the token manager on the settings page for an admin', function () {
    $admin = tokenAdmin();
    ApiToken::issue($admin, 'visible-token', ['device' => 'rw']);

    $this->actingAs($admin)
        ->get(route('settings'))
        ->assertOk()
        ->assertSeeLivewire(ApiTokenManager::class)
        ->assertSee('visible-token');
});

it('forbids a non-admin from the API token manager', function () {
    \Livewire\Livewire::actingAs(\App\Models\User::factory()->create())
        ->test(\App\Livewire\ApiTokenManager::class)
        ->assertForbidden();
});

it('scopes token lists, revocation, book choices and add-only grants to the delegate', function () {
    $role = \App\Models\Role::create(['name' => 'Delegate', 'permissions' => ['address_book' => 'rw', 'token' => 'rw']]);
    $user = User::factory()->create(['role_id' => $role->id]);
    $admin = tokenAdmin();
    $own = \App\Models\AddressBook::create(['name' => 'Visible', 'owner_user_id' => $user->id]);
    $other = \App\Models\AddressBook::create(['name' => 'Hidden', 'owner_user_id' => $admin->id]);
    [$foreign] = ApiToken::issue($admin, 'Other automation', ['address_book' => 'rw']);
    [$mine] = ApiToken::issue($user, 'Mine', [], null, [$own->id, $other->id]);
    $ui = Livewire::actingAs($user)->test(ApiTokenManager::class)->call('create');
    expect($mine->address_book_add)->toBe([$own->id])
        ->and($ui->viewData('tokens')->pluck('id')->all())->toBe([$mine->id])
        ->and($ui->viewData('sharedBooks')->pluck('id')->all())->toBe([$own->id]);
    $ui->call('revoke', $foreign->id);
    expect(ApiToken::find($foreign->id))->not->toBeNull()
        ->and(ConsoleAudit::where('action', 'api-token.revoke')->count())->toBe(0);
    $ui->call('revoke', $mine->id);
    expect(ApiToken::find($mine->id))->toBeNull();
});
