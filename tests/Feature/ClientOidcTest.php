<?php

use App\Models\ClientToken;
use App\Models\Device;
use App\Models\LoginLog;
use App\Models\OidcAuthRequest;
use App\Models\Setting;
use App\Models\User;
use App\Services\DeviceEnrollment;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/*
|--------------------------------------------------------------------------
| RustDesk client SSO (PLAN D3 client half, docs/client-api.md §2, §6–7)
|--------------------------------------------------------------------------
| Contract tests. The stock client drives this unmodified, and the Rust paths
| ignore HTTP status while matching error strings literally, so the exact
| response shapes below are the whole contract — getting one wrong either
| aborts the client or hangs it until its 180s timeout.
|
| Shares fixtures with OidcTest (configureOidc/fakeProvider/oidcIdToken).
*/

function completeClientFlow(OidcAuthRequest $pending): TestResponse
{
    $response = reachClientApproval($pending);

    return $response->isRedirect(route('login.oidc.client-approve')) ? answerClientApproval('approve') : $response;
}

function answerClientApproval(string $decision, ?string $token = null): TestResponse
{
    return test()->post(route('login.oidc.client-approve'), [
        'decision' => $decision,
        'token' => $token ?? session('oidc_client_approval.token'),
    ]);
}

/** The browser has authenticated with the provider but has not approved a device. */
function reachClientApproval(OidcAuthRequest $pending): TestResponse
{
    // The shared fixture signs a fixed nonce, so align the row with it. The
    // real check (row nonce vs token nonce) still runs — see the mismatch test.
    $pending->forceFill(['nonce' => 'test-nonce'])->save();

    return test()->get(route('login.oidc.client-callback', [
        'code' => 'auth-code',
        'state' => $pending->state,
    ]));
}

// --- login-options: the client's SSO button ---------------------------------

it('advertises no providers when SSO is off', function () {
    $this->getJson('/api/login-options')->assertOk()->assertExactJson([]);
});

it('advertises the provider once SSO is on', function () {
    configureOidc();

    $response = $this->getJson('/api/login-options')->assertOk();

    $options = $response->json();

    expect($options)->toHaveCount(1)
        ->and($options[0])->toStartWith('common-oidc/');

    // The client parses the embedded JSON array and reads `name` per entry.
    $providers = json_decode(substr($options[0], strlen('common-oidc/')), true);

    // The client renders "Continue with {name}", so name IS the wording.
    expect($providers)->toBeArray()
        ->and($providers[0]['name'])->toBe('SSO');
});

it('derives the client button wording from the console label', function () {
    // "Continue with Sign in with Keycloak" would be nonsense — the leading
    // verb is stripped so the client reads "Continue with Keycloak".
    configureOidc(['oidc_button_label' => 'Sign in with Keycloak']);

    $providers = json_decode(substr($this->getJson('/api/login-options')->json()[0], strlen('common-oidc/')), true);

    expect($providers[0]['name'])->toBe('Keycloak');
});

it('falls back to SSO when the label is only a verb phrase', function () {
    configureOidc(['oidc_button_label' => 'Log in with']);

    $providers = json_decode(substr($this->getJson('/api/login-options')->json()[0], strlen('common-oidc/')), true);

    expect($providers[0]['name'])->toBe('SSO');
});

it('answers HEAD on login-options (the client TLS probe)', function () {
    $this->head('/api/login-options')->assertOk();
});

// --- /api/oidc/auth ---------------------------------------------------------

it('starts a flow and returns a code and absolute URL', function () {
    configureOidc();
    fakeProvider();

    $response = $this->postJson('/api/oidc/auth', [
        'op' => 'sso',
        'id' => '123456789',
        'uuid' => 'bWFjaGluZS11dWlk',
        'deviceInfo' => ['os' => 'macos', 'type' => 'client', 'name' => 'test-mac'],
    ])->assertOk();

    $code = $response->json('code');
    $url = $response->json('url');

    expect($code)->not->toBeEmpty()
        // url::Url in the client requires an absolute URL.
        ->and($url)->toStartWith('https://')
        ->and($url)->toContain('code_challenge_method=S256');

    $pending = OidcAuthRequest::query()->where('code', $code)->first();

    expect($pending)->not->toBeNull()
        ->and($pending->device_id)->toBe('123456789')
        ->and($pending->device_uuid)->toBe('bWFjaGluZS11dWlk')
        // The state in the URL must be the one we persisted.
        ->and($url)->toContain('state='.$pending->state);
});

it('reports an error body when SSO is off', function () {
    $this->postJson('/api/oidc/auth', ['id' => '1', 'uuid' => 'u'])
        ->assertOk()
        ->assertJsonStructure(['error']);
});

it('rejects malformed client sign-in fields before starting a flow', function () {
    configureOidc();
    Http::fake();

    foreach ([
        ['id' => ['1']], ['uuid' => ['u']], ['op' => ['sso']], ['deviceInfo' => 'text'], ['deviceInfo' => ['x']],
        ['deviceInfo' => ['os' => ['android']]], ['deviceInfo' => ['name' => ['desk']]],
        ['deviceInfo' => ['type' => ['client']]], ['deviceInfo' => ['type' => str_repeat('x', 33)]],
        ['op' => str_repeat('x', 65)],
    ] as $input) {
        $this->postJson('/api/oidc/auth', $input + ['id' => '1', 'uuid' => 'u'])
            ->assertOk()->assertExactJson(['error' => DeviceEnrollment::INVALID_DEVICE]);
    }

    Http::assertNothingSent();
    expect(OidcAuthRequest::count())->toBe(0);
});

it('does not leave a pending row when the provider is unreachable', function () {
    configureOidc();
    Illuminate\Support\Facades\Http::fake([OIDC_ISSUER.'/.well-known/*' => Illuminate\Support\Facades\Http::response(null, 500)]);

    $this->postJson('/api/oidc/auth', ['id' => '1', 'uuid' => 'u'])
        ->assertOk()
        ->assertJsonStructure(['error']);

    expect(OidcAuthRequest::query()->count())->toBe(0);
});

// --- /api/oidc/auth-query: the polling contract -----------------------------

it('returns the exact pending sentinel while unauthorized', function () {
    configureOidc();
    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);

    // This exact string is what keeps the client polling. Anything else aborts.
    $this->getJson('/api/oidc/auth-query?code='.$pending->code.'&id=1&uuid=u')
        ->assertOk()
        ->assertExactJson(['error' => 'No authed oidc is found']);
});

it('treats an unknown code as pending rather than an error', function () {
    $this->getJson('/api/oidc/auth-query?code=nope&id=1&uuid=u')
        ->assertOk()
        ->assertJsonPath('error', 'No authed oidc is found');
});

it('keeps malformed polls pending without consuming a result', function () {
    configureOidc();
    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    $pending->forceFill(['failure' => 'Cancelled'])->save();
    $url = '/api/oidc/auth-query?code=';

    foreach ([
        '/api/oidc/auth-query?code[]=x&id=1&uuid=u',
        $url.$pending->code.'&id[]=1&uuid=u',
        $url.$pending->code.'&id=1&uuid[]=u',
    ] as $poll) {
        $this->getJson($poll)->assertOk()->assertExactJson(['error' => 'No authed oidc is found']);
    }

    $this->getJson($url.$pending->code.'&id=1&uuid=u')->assertExactJson(['error' => 'Cancelled']);
});

it('treats an expired code as pending', function () {
    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    $pending->forceFill(['expires_at' => now()->subMinute()])->save();

    $this->getJson('/api/oidc/auth-query?code='.$pending->code.'&id=1&uuid=u')
        ->assertJsonPath('error', 'No authed oidc is found');
});

it('requests three transaction attempts when consuming a client result and delivers it once', function () {
    configureOidc();
    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    $pending->forceFill(['failure' => 'Cancelled'])->save();
    $url = '/api/oidc/auth-query?code='.$pending->code.'&id=1&uuid=u';

    $db = DB::getFacadeRoot();
    $probe = Mockery::mock($db);
    $probe->shouldReceive('transaction')->once()->with(Mockery::type(Closure::class), 3)
        ->andReturnUsing($db->connection()->transaction(...));
    DB::swap($probe);
    try {
        $this->getJson($url)->assertOk()->assertExactJson(['error' => 'Cancelled']);
    } finally {
        DB::swap($db);
    }
    $this->getJson($url)->assertExactJson(['error' => 'No authed oidc is found']);
});

it('refuses to hand a token to a different device', function () {
    configureOidc();
    fakeProvider();
    User::factory()->create(['email' => 'ssouser@example.com']);

    $pending = OidcAuthRequest::start(['id' => 'device-a', 'uuid' => 'uuid-a']);
    completeClientFlow($pending);

    // Right code, wrong device: must not reveal the token.
    $this->getJson('/api/oidc/auth-query?code='.$pending->code.'&id=device-b&uuid=uuid-b')
        ->assertJsonPath('error', 'No authed oidc is found')
        ->assertJsonMissing(['type' => 'access_token']);
});

// --- The full round trip ----------------------------------------------------

it('cuts off an in-flight client flow when SSO is switched off before callback', function () {
    configureOidc();
    fakeProvider();
    $user = User::factory()->create(['email' => 'ssouser@example.com']);
    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    Setting::put('oidc_enabled', '0');
    completeClientFlow($pending)->assertForbidden();
    Illuminate\Support\Facades\Http::assertNothingSent();
    $this->getJson('/api/oidc/auth-query?code='.$pending->code.'&id=1&uuid=u')
        ->assertOk()->assertExactJson(['error' => 'Single sign-on is not enabled on this server.']);
    expect($user->fresh()->oidc_sub)->toBeNull()
        ->and(ClientToken::count())->toBe(0)
        ->and(Device::count())->toBe(0);
});

it('retires the unclaimed client credential when SSO is disabled before polling', function () {
    configureOidc();
    fakeProvider();
    $user = User::factory()->create(['email' => 'ssouser@example.com']);
    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    completeClientFlow($pending)->assertOk();
    $issued = ClientToken::sole();
    [$other] = ClientToken::issue($user);
    Setting::put('oidc_enabled', '0');
    $url = '/api/oidc/auth-query?code='.$pending->code.'&id=1&uuid=u';
    $this->getJson($url)->assertOk()->assertExactJson(['error' => 'Single sign-on is not enabled on this server.']);
    expect($issued->fresh())->toBeNull()->and($other->fresh())->not->toBeNull();
    Setting::put('oidc_enabled', '1');
    $this->getJson($url)->assertOk()->assertExactJson(['error' => 'No authed oidc is found']);
});

it('completes the flow and returns a usable AuthBody', function () {
    config(['idesk.server_secret' => 'test-only-device-ticket']);
    configureOidc();
    fakeProvider();

    $user = User::factory()->create(['username' => 'ssouser', 'email' => 'ssouser@example.com']);

    $pending = OidcAuthRequest::start(['id' => '123456789', 'uuid' => 'bWFjaGluZQ==', 'type' => 'client']);

    completeClientFlow($pending)->assertOk()
        ->assertSee('You can close this tab and return to the client where you started signing in.')
        ->assertDontSee('return to iDesk');

    $issued = ClientToken::sole();
    $pending->refresh();
    $encrypted = DB::table('oidc_auth_requests')->where('id', $pending->id)->value('access_token');
    expect($issued->token)->toBeNull()
        ->and($pending->client_token_id)->toBe($issued->id)
        ->and($pending->toArray())->not->toHaveKey('access_token');

    $response = $this->getJson('/api/oidc/auth-query?code='.$pending->code.'&id=123456789&uuid=bWFjaGluZQ==')
        ->assertOk()->assertJsonStructure(['device_ticket', 'device_ticket_exp']);
    expect($response->json('device_ticket'))->toStartWith('idt1.');

    // `type` must be access_token or the client discards the token, and
    // `user.info` must exist or Rust deserialization fails and it hangs.
    $response->assertJsonPath('type', 'access_token')
        ->assertJsonStructure(['access_token', 'type', 'user' => ['info']]);

    $token = $response->json('access_token');

    expect($token)->toHaveLength(48)
        ->and($encrypted)->not->toContain($token)
        ->and(Crypt::decryptString($encrypted))->toBe($token)
        ->and($issued->token_hash)->toBe(hash('sha256', $token))
        ->and(ClientToken::findValid($token)?->id)->toBe($issued->id)
        ->and($pending->fresh())->toBeNull();

    // And the token actually works against the client API.
    $this->withToken($token)->postJson('/api/currentUser', [])->assertOk();
});

it('binds the issued token to the device that asked', function () {
    configureOidc();
    fakeProvider();
    User::factory()->create(['email' => 'ssouser@example.com']);

    $pending = OidcAuthRequest::start(['id' => '987654321', 'uuid' => 'dXVpZA==', 'os' => 'macos']);
    completeClientFlow($pending);

    $token = $this->getJson('/api/oidc/auth-query?code='.$pending->code.'&id=987654321&uuid=dXVpZA==')
        ->json('access_token');

    $record = ClientToken::findValid($token);

    expect($record->device_id)->toBe('987654321')
        ->and($record->device_uuid)->toBe('dXVpZA==')
        ->and($record->device_os)->toBe('macos');
});

it('registers the device that signed in through SSO (issue #110)', function () {
    configureOidc();
    fakeProvider();
    $user = User::factory()->create(['email' => 'ssouser@example.com']);

    $pending = OidcAuthRequest::start(['id' => '987654322', 'uuid' => 'dXVpZA==', 'os' => 'android', 'name' => 'Pixel']);
    completeClientFlow($pending);

    expect(Device::where('rustdesk_id', '987654322')->first())
        ->not->toBeNull()
        ->status->toBe(Device::STATUS_ACTIVE)
        ->user_id->toBe($user->id)
        ->os->toBe('android');
});

it('checks device ownership again at approval and reports a failed binding to the poller', function () {
    configureOidc();
    fakeProvider();
    User::factory()->create(['email' => 'ssouser@example.com']);
    Setting::put(DeviceEnrollment::SETTING_AUTO_APPROVE, '1');
    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'wrong']);
    reachClientApproval($pending)->assertRedirect(route('login.oidc.client-approve'));
    $device = Device::create(['rustdesk_id' => '1', 'uuid' => 'real', 'status' => Device::STATUS_PENDING]);
    answerClientApproval('approve')->assertForbidden();
    $this->getJson('/api/oidc/auth-query?code='.$pending->code.'&id=1&uuid=wrong')
        ->assertOk()->assertExactJson(['error' => DeviceEnrollment::INVALID_DEVICE]);
    expect(ClientToken::count())->toBe(0)
        ->and($device->refresh()->isPending())->toBeTrue()
        ->and($device->user_id)->toBeNull();
});

it('rechecks the enrolled UUID before delivering an OIDC token', function () {
    configureOidc();
    fakeProvider();
    User::factory()->create(['email' => 'ssouser@example.com']);
    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    completeClientFlow($pending)->assertOk();
    Device::where('rustdesk_id', '1')->update(['uuid' => 'replaced']);
    $this->getJson('/api/oidc/auth-query?code='.$pending->code.'&id=1&uuid=u')
        ->assertOk()->assertExactJson(['error' => 'That account is no longer available.']);
    expect(ClientToken::count())->toBe(0);
});

it('redeems a code only once', function () {
    configureOidc();
    fakeProvider();
    User::factory()->create(['email' => 'ssouser@example.com']);

    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    completeClientFlow($pending);

    $this->getJson('/api/oidc/auth-query?code='.$pending->code.'&id=1&uuid=u')
        ->assertJsonPath('type', 'access_token');

    // Replaying the same code must not mint a second session.
    $this->getJson('/api/oidc/auth-query?code='.$pending->code.'&id=1&uuid=u')
        ->assertJsonPath('error', 'No authed oidc is found');
});

it('returns no credential if another poll consumes the result after this poll reads it', function () {
    configureOidc();
    fakeProvider();
    User::factory()->create(['email' => 'ssouser@example.com']);
    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    completeClientFlow($pending)->assertOk();
    $hash = ClientToken::sole()->token_hash;

    // Deterministic interleaving on all three databases. The competing poll
    // wins the DELETE while this controller still holds the authorized model.
    OidcAuthRequest::retrieved(function (OidcAuthRequest $row) use ($pending) {
        if ($row->id === $pending->id) {
            OidcAuthRequest::query()->whereKey($row->id)->delete();
        }
    });
    $this->getJson('/api/oidc/auth-query?code='.$pending->code.'&id=1&uuid=u')
        ->assertOk()->assertExactJson(['error' => 'No authed oidc is found']);
    expect(ClientToken::sole()->token_hash)->toBe($hash);
});

it('rejects a delayed poll after the account or its client token became unavailable', function (string $change) {
    configureOidc();
    fakeProvider();
    $user = User::factory()->create(['email' => 'ssouser@example.com']);
    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    completeClientFlow($pending)->assertOk();
    $token = ClientToken::sole();

    match ($change) {
        'disabled' => $user->update(['is_active' => false]),
        'revoked' => $token->delete(),
        'corrupt' => $pending->forceFill(['access_token' => 'invalid'])->save(),
        'swapped' => $pending->forceFill(['access_token' => Crypt::encryptString(str_repeat('x', 48))])->save(),
        'expired' => $token->update(['expires_at' => now()->subMinute()]),
    };

    if ($change === 'revoked') {
        expect($pending->fresh()->client_token_id)->toBeNull();
    }
    $url = '/api/oidc/auth-query?code='.$pending->code.'&id=1&uuid=u';
    $this->getJson($url)->assertOk()->assertExactJson(['error' => 'That account is no longer available.']);
    $this->getJson($url)->assertExactJson(['error' => 'No authed oidc is found']);
    expect(ClientToken::count())->toBe(0);
})->with(['disabled', 'revoked', 'expired', 'corrupt', 'swapped']);

it('does not let a repeated browser callback replace a completed result', function () {
    configureOidc();
    fakeProvider();
    User::factory()->create(['email' => 'ssouser@example.com']);
    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    completeClientFlow($pending)->assertOk();
    $token = Crypt::decryptString($pending->fresh()->access_token);

    $this->get(route('login.oidc.client-callback', ['state' => $pending->state, 'error' => 'denied']))
        ->assertStatus(400)
        ->assertSee('This sign-in request has expired.')
        ->assertSee('Return to the client where you started signing in');
    $this->getJson('/api/oidc/auth-query?code='.$pending->code.'&id=1&uuid=u')
        ->assertOk()->assertJsonPath('access_token', $token);
    expect(ClientToken::count())->toBe(1);
});

it('logs the client SSO sign-in', function () {
    configureOidc();
    fakeProvider();
    User::factory()->create(['username' => 'ssouser', 'email' => 'ssouser@example.com']);

    $pending = OidcAuthRequest::start(['id' => '55', 'uuid' => 'u', 'os' => 'windows', 'type' => 'client']);
    completeClientFlow($pending);

    $log = LoginLog::query()->latest('id')->first();

    expect((bool) $log->successful)->toBeTrue()
        ->and($log->username)->toBe('ssouser')
        ->and($log->device_id)->toBe('55');
});

// --- Browser approval -------------------------------------------------------

it('shows the device and account without enrolling or issuing before approval', function () {
    configureOidc();
    fakeProvider();
    $user = User::factory()->create(['email' => 'ssouser@example.com']);
    $pending = OidcAuthRequest::start(['id' => '424242', 'uuid' => 'u', 'os' => 'windows', 'name' => 'DESK-42']);

    reachClientApproval($pending)->assertRedirect(route('login.oidc.client-approve'))
        ->assertSessionHas('oidc_client_approval.browser_session_version', $user->browser_session_version);
    $page = $this->get(route('login.oidc.client-approve'))->assertOk()
        ->assertSee('DESK-42')->assertSee('windows')->assertSee('424242')
        ->assertSee(__('auth.client_wants_to_sign_in', ['name' => $user->refresh()->displayName()]))
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'; object-src 'none'; base-uri 'self'");
    expect($page->headers->get('Cache-Control'))->toContain('no-store')
        ->and(ClientToken::count())->toBe(0)->and(Device::count())->toBe(0);
    $this->getJson('/api/oidc/auth-query?code='.$pending->code.'&id=424242&uuid=u')
        ->assertExactJson(['error' => 'No authed oidc is found']);
});

it('records a denial once and delivers the refusal to the client', function () {
    configureOidc();
    fakeProvider();
    User::factory()->create(['email' => 'ssouser@example.com']);
    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    reachClientApproval($pending)->assertRedirect(route('login.oidc.client-approve'));
    $approval = session('oidc_client_approval');
    answerClientApproval('deny')->assertForbidden();
    $this->withSession(['oidc_client_approval' => $approval]);
    answerClientApproval('approve')->assertStatus(400);
    expect(ClientToken::count())->toBe(0)->and(Device::count())->toBe(0)
        ->and(LoginLog::sole()->successful)->toBeFalsy();
    $this->getJson('/api/oidc/auth-query?code='.$pending->code.'&id=1&uuid=u')
        ->assertExactJson(['error' => 'The sign-in was rejected.']);
});

it('requires the matching browser session and approval token', function () {
    configureOidc();
    fakeProvider();
    User::factory()->create(['email' => 'ssouser@example.com']);
    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    $this->get(route('login.oidc.client-approve'))->assertStatus(400);
    reachClientApproval($pending)->assertRedirect(route('login.oidc.client-approve'));
    answerClientApproval('approve', 'wrong')->assertStatus(400);
    $token = session('oidc_client_approval.token');
    $this->flushSession();
    answerClientApproval('approve', $token)->assertStatus(400);
    expect(ClientToken::count())->toBe(0)->and(Device::count())->toBe(0);
});

it('refuses approval after a change to the sign-in or account', function (string $change) {
    configureOidc();
    fakeProvider();
    $user = User::factory()->create(['email' => 'ssouser@example.com']);
    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    reachClientApproval($pending)->assertRedirect(route('login.oidc.client-approve'));
    match ($change) {
        'expired' => $pending->refresh()->forceFill(['expires_at' => now()->subMinute()])->save(),
        'logout' => $user->refresh()->revokeAllAccess(),
        'disabled' => $user->update(['is_active' => false]),
        'password' => $user->forceFill(['must_change_password' => true])->save(),
        'provider' => Setting::put('oidc_enabled', '0'),
    };
    answerClientApproval('approve')->assertStatus(400);
    expect(ClientToken::count())->toBe(0)->and(Device::count())->toBe(0);
})->with(['expired', 'logout', 'disabled', 'password', 'provider']);

it('keeps a duplicate callback from superseding the original browser approval', function () {
    configureOidc();
    fakeProvider();
    $user = User::factory()->create(['email' => 'ssouser@example.com']);
    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    reachClientApproval($pending)->assertRedirect(route('login.oidc.client-approve'));
    $approval = session('oidc_client_approval');
    $this->get(route('login.oidc.client-callback', ['state' => $pending->state, 'error' => 'denied']))
        ->assertStatus(400);
    expect(session('oidc_client_approval'))->toBe($approval)
        ->and($pending->refresh()->user_id)->toBe($user->id)->and($pending->failure)->toBeNull();
    answerClientApproval('approve')->assertOk();
    $this->withSession(['oidc_client_approval' => $approval]);
    answerClientApproval('approve')->assertStatus(400);
    expect(ClientToken::count())->toBe(1);
});

it('cannot claim a pending identity already bound during the provider exchange', function () {
    configureOidc();
    fakeProvider();
    User::factory()->create(['email' => 'ssouser@example.com']);
    $winner = User::factory()->create();
    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    OidcAuthRequest::retrieved(function (OidcAuthRequest $row) use ($pending, $winner) {
        if ($row->id === $pending->id && $row->user_id === null) {
            OidcAuthRequest::query()->whereKey($row->id)->update(['user_id' => $winner->id]);
        }
    });
    reachClientApproval($pending)->assertStatus(400)->assertSessionMissing('oidc_client_approval');
    expect($pending->refresh()->user_id)->toBe($winner->id)
        ->and(ClientToken::count())->toBe(0)->and(Device::count())->toBe(0);
});

// --- Browser-half failures --------------------------------------------------

it('rejects array-valued callback fields without contacting the provider or consuming state', function () {
    configureOidc();
    Http::fake();
    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    $callback = '/login/oidc/client-callback?';

    foreach ([
        'state[]=x', 'state[]=x&code=x',
        'state='.$pending->state.'&code[]=x',
        'state='.$pending->state.'&error[]=x',
    ] as $query) {
        $this->get($callback.$query)->assertStatus(400)->assertSee(__('messages.oidc_request_expired'));
    }

    Http::assertNothingSent();
    expect($pending->refresh()->failure)->toBeNull()->and($pending->user_id)->toBeNull();
});

it('delivers a provider refusal without a code to the polling client', function () {
    configureOidc();
    Http::fake();
    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    $this->get(route('login.oidc.client-callback', ['state' => $pending->state, 'error' => 'access_denied']))
        ->assertForbidden();
    $this->getJson('/api/oidc/auth-query?code='.$pending->code.'&id=1&uuid=u')
        ->assertOk()->assertExactJson(['error' => __('messages.idp_rejected')]);
    Http::assertNothingSent();
});

it('limits client callbacks separately from approval pages and submissions', function () {
    $callback = route('login.oidc.client-callback');
    $approval = route('login.oidc.client-approve');
    foreach (range(1, 30) as $_) {
        $this->get($callback)->assertStatus(400);
    }
    $this->get($callback)->assertStatus(429);

    foreach (range(1, 29) as $_) {
        $this->get($approval)->assertStatus(400);
    }
    $this->post($approval)->assertStatus(400);
    $this->post($approval)->assertStatus(429);
});

it('reports a rejected identity to the polling client', function () {
    // deny policy + no matching account = refused.
    configureOidc(['oidc_new_user_policy' => 'deny']);
    fakeProvider();

    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);

    completeClientFlow($pending)->assertForbidden();

    // A real error (not the sentinel) so the client stops and shows it.
    $response = $this->getJson('/api/oidc/auth-query?code='.$pending->code.'&id=1&uuid=u');

    expect($response->json('error'))->not->toBe('No authed oidc is found')
        ->and($response->json('error'))->toContain('No console account');
});

it('refuses an unverified email for the client flow too', function () {
    // With the operator's opt-in requirement on; ignored by default.
    configureOidc(['oidc_new_user_policy' => 'active', 'oidc_require_verified_email' => '1']);
    fakeProvider(['id_token' => oidcIdToken(['email_verified' => false])]);
    User::factory()->create(['email' => 'ssouser@example.com']);

    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    completeClientFlow($pending)->assertForbidden();

    expect(ClientToken::query()->count())->toBe(0);
});

it('rejects a token whose nonce does not match the pending row', function () {
    configureOidc();
    fakeProvider();

    // Row keeps its own random nonce; the fixture token carries 'test-nonce'.
    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);

    $this->get(route('login.oidc.client-callback', ['code' => 'auth-code', 'state' => $pending->state]))
        ->assertForbidden();

    expect(ClientToken::query()->count())->toBe(0);
});

it('rejects a callback with an unknown state', function () {
    configureOidc();
    fakeProvider();

    $this->get(route('login.oidc.client-callback', ['code' => 'x', 'state' => 'never-issued']))
        ->assertStatus(400);
});

it('keeps a disabled account out of the client flow', function () {
    configureOidc();
    fakeProvider();

    $user = User::factory()->create(['email' => 'ssouser@example.com', 'is_active' => false]);
    $user->forceFill(['oidc_iss' => OIDC_ISSUER, 'oidc_sub' => 'subject-abc-123'])->save();

    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    completeClientFlow($pending)->assertForbidden();

    expect(ClientToken::query()->count())->toBe(0);
});

it('holds a pending-approval account out of the client flow', function () {
    configureOidc(['oidc_new_user_policy' => 'pending']);
    fakeProvider();

    $pending = OidcAuthRequest::start(['id' => '1', 'uuid' => 'u']);
    completeClientFlow($pending)->assertForbidden();

    expect(ClientToken::query()->count())->toBe(0)
        ->and(User::query()->first()->oidc_status)->toBe('pending');
});

it('answers with an error, not a 500, when the provider refuses the connection', function () {
    configureOidc();
    Illuminate\Support\Facades\Http::fake(fn () => throw new Illuminate\Http\Client\ConnectionException('Connection refused'));

    $this->postJson('/api/oidc/auth', ['id' => '1', 'uuid' => 'u'])
        ->assertOk()
        ->assertJsonPath('error', fn ($e) => str_starts_with($e, "Could not read the provider's configuration"));

    expect(OidcAuthRequest::query()->count())->toBe(0);
});

it('sends the console back to sign-in when the provider refuses the connection', function () {
    configureOidc();
    Illuminate\Support\Facades\Http::fake(fn () => throw new Illuminate\Http\Client\ConnectionException('Connection refused'));

    $this->get(route('login.oidc'))->assertRedirect(route('login'));
});
