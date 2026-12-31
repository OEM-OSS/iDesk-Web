<?php

use App\Livewire\AddressBookManager;
use App\Models\AddressBook;
use App\Models\AddressBookRule;
use App\Models\ClientToken;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\BookGrants;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->member = User::factory()->create();
    $this->caller = Device::create(['rustdesk_id' => '100001', 'uuid' => 'caller']);
    $this->peer = Device::create(['rustdesk_id' => '200002', 'uuid' => 'controlled']);
    $this->book = AddressBook::create(['name' => 'Studio', 'owner_user_id' => $this->owner->id]);
    $this->password = bin2hex(random_bytes(16));
    $this->entry = $this->book->entries()->create([
        'rustdesk_id' => $this->peer->rustdesk_id, 'alias' => 'Shared name',
        'password_enc' => Crypt::encryptString($this->password),
    ]);
    $this->rule = $this->book->rules()->create([
        'subject_type' => 'user', 'subject_id' => $this->member->id, 'permission' => AddressBookRule::PERM_READ,
    ]);
    [$this->session, $this->plain] = ClientToken::issue($this->member, ['id' => '100001', 'uuid' => 'caller']);
    $this->headers = ['Authorization' => 'Bearer '.$this->plain];
    $this->body = ['guid' => $this->book->guid, 'id' => '200002'];
    $this->challenge = ['id' => '200002', 'salt' => 'salt', 'challenge' => 'once'];
});

function teamConnection(): string
{
    $response = test()->postJson('/api/ab/connect', test()->body, test()->headers)
        ->assertOk()->assertJsonPath('expires_in', 60)->assertJsonMissingPath('password');
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->json('grant'))->toMatch('/^[0-9a-f]{64}$/');

    return $response->json('grant');
}

it('requires explicit connection and credential rights even for full editors', function (int $level) {
    $this->rule->update(['permission' => $level]);
    $this->postJson('/api/ab/shared/profiles', [], $this->headers)
        ->assertOk()->assertJsonPath('data.0.authorization_version', 1)
        ->assertJsonPath('data.0.can_connect', false)->assertJsonPath('data.0.can_use_credential', false);
    $this->postJson('/api/ab/peers?ab='.$this->book->guid, [], $this->headers)
        ->assertOk()->assertJsonMissingPath('data.0.password')->assertJsonMissingPath('data.0.hash')
        ->assertDontSee($this->password)->assertDontSee($this->entry->password_enc);
    $this->postJson('/api/ab/connect', $this->body, $this->headers)->assertForbidden();
    $this->rule->update(['can_connect' => true]);
    $this->postJson('/api/ab/credential', $this->challenge + ['grant' => teamConnection()], $this->headers)
        ->assertOk()->assertExactJson(['proof' => null]);
    expect(ConsoleAudit::where('action', 'address-book.password-use')->count())->toBe(0);
})->with([1, 2, 3]);

it('uses a grant once for one client session and returns only the challenge response', function () {
    $this->rule->update(['can_connect' => true, 'can_use_credential' => true]);
    $grant = teamConnection();
    $body = $this->challenge + ['grant' => $grant];
    [, $another] = ClientToken::issue($this->member, ['id' => '100001', 'uuid' => 'caller']);
    $this->postJson('/api/ab/credential', $body, ['Authorization' => 'Bearer '.$another])->assertConflict();
    $h1 = hash('sha256', $this->password.'salt', true);
    $proof = hash('sha256', $h1.'once');
    $response = $this->postJson('/api/ab/credential', $body, $this->headers)
        ->assertOk()->assertExactJson(['proof' => $proof]);
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $this->postJson('/api/ab/credential', $body, $this->headers)->assertConflict();
    $audit = ConsoleAudit::where('action', 'address-book.password-use')->sole();
    expect($audit->user_id)->toBe($this->member->id)
        ->and($audit->target_id)->toBe('200002');
    foreach ([$this->password, $grant, $proof, bin2hex($h1), $this->plain, $this->session->token_hash] as $value) {
        expect(ConsoleAudit::all()->toJson())->not->toContain($value);
    }
    $this->postJson('/api/ab/credential', $this->challenge + ['grant' => teamConnection(), 'use_credential' => false], $this->headers)
        ->assertOk()->assertExactJson(['proof' => null]);
});

it('denies stale and misdirected grants at the point of use', function (string $change, int $code) {
    $this->rule->update(['can_connect' => true, 'can_use_credential' => true]);
    $body = $this->challenge + ['grant' => teamConnection()];
    match ($change) {
        'expire' => $this->travel(61)->seconds(),
        'revoke' => $this->rule->delete(),
        'downgrade' => $this->rule->update(['can_use_credential' => false]),
        'rotate' => $this->entry->update(['password_enc' => Crypt::encryptString('replacement')]),
        'rotate-default' => $this->book->update(['default_password_enc' => Crypt::encryptString('replacement')]),
        'logout' => $this->session->delete(),
        'disable' => $this->member->update(['is_active' => false]),
        'incoming-only' => $this->caller->update(['can_initiate' => false]),
        'replaced' => $this->peer->update(['uuid' => 'replacement']),
        'pending' => $this->peer->update(['status' => Device::STATUS_PENDING]),
        'trash' => $this->peer->delete(),
        'retarget' => $body['id'] = 'other',
    };
    Auth::forgetGuards();
    $this->postJson('/api/ab/credential', $body, $this->headers)->assertStatus($code)->assertJsonMissingPath('proof');
    expect(ConsoleAudit::where('action', 'address-book.password-use')->count())->toBe(0);
})->with([
    ['expire', 409], ['revoke', 403], ['downgrade', 409], ['rotate', 409], ['rotate-default', 409],
    ['logout', 401], ['disable', 401], ['incoming-only', 403], ['replaced', 403],
    ['pending', 403], ['trash', 403], ['retarget', 409],
]);

it('denies an account-only token and rechecks membership after the grant is issued', function () {
    $group = UserGroup::create(['name' => 'Field']);
    $this->member->groups()->attach($group->id);
    $this->rule->update(['subject_type' => 'group', 'subject_id' => $group->id,
        'can_connect' => true, 'can_use_credential' => true]);
    [, $accountOnly] = ClientToken::issue($this->member);
    $this->postJson('/api/ab/connect', $this->body,
        ['Authorization' => 'Bearer '.$accountOnly])->assertForbidden();
    $body = $this->challenge + ['grant' => teamConnection()];
    $this->member->groups()->detach();
    $this->postJson('/api/ab/credential', $body, $this->headers)->assertForbidden();
    $this->postJson('/api/ab/connect', $this->body, $this->headers)->assertForbidden();
});

it('rechecks web connections and cannot fall through to a different authorized book', function () {
    $user = $this->member;
    $other = AddressBook::create(['name' => 'Other', 'owner_user_id' => $user->id]);
    $other->entries()->create(['rustdesk_id' => '200002', 'password_enc' => Crypt::encryptString('other secret')]);
    $url = '/webclient?id=200002&book='.$this->book->guid;
    $body = $this->challenge + ['book' => $this->book->guid];
    $this->actingAs($user)->get($url)->assertForbidden();
    $this->postJson('/webclient/address-book-password', $body)->assertNotFound();
    $this->rule->update(['can_connect' => true]);
    $this->get($url)->assertOk()->assertSee('"available":false', false);
    $this->postJson('/webclient/address-book-password', $body)->assertNotFound();
    $this->rule->update(['can_use_credential' => true]);
    $this->get($url)->assertOk()->assertSee('"available":true', false)->assertDontSee($this->password);
    $this->postJson('/webclient/address-book-password', $body)
        ->assertExactJson(['proof' => hash('sha256', hash('sha256', $this->password.'salt', true).'once')]);
    $ticket = ['book' => $this->book->guid, 'id' => '200002', 'my_id' => 'web-'.$user->id];
    $this->postJson('/webclient/ticket', $ticket)->assertOk();
    $this->rule->delete();
    $this->postJson('/webclient/ticket', $ticket)->assertForbidden();
    $this->postJson('/webclient/address-book-password', $body)->assertNotFound();
});

it('limits delegation on new grants, stronger existing rules and lost delegation', function () {
    $this->rule->update(['permission' => 3, 'can_delegate' => true, 'can_connect' => true]);
    $tooMuch = ['subject_type' => 'everyone', 'permission' => 1, 'can_connect' => true, 'can_use_credential' => true];
    expect(fn () => BookGrants::save($this->member, $this->book, $tooMuch))->toThrow(HttpException::class);
    $recipient = User::factory()->create();
    $group = UserGroup::create(['name' => 'Visible directory']);
    $group->users()->attach([$this->member->id, $this->owner->id, $recipient->id]);
    $existing = BookGrants::save($this->owner, $this->book,
        ['subject_type' => 'user', 'subject_id' => $recipient->id] + $tooMuch);
    expect(fn () => BookGrants::remove($this->member, $this->book, $existing->id))->toThrow(HttpException::class);
    // A separate grant must not manufacture delegation from a numeric tier.
    $existing->delete();
    $lower = BookGrants::save($this->member, $this->book, ['subject_type' => 'everyone', 'permission' => 1]);
    expect($lower->can_connect)->toBeFalse();
    $this->rule->update(['can_delegate' => false]);
    expect(fn () => BookGrants::remove($this->member, $this->book, $lower->id))->toThrow(HttpException::class);
});

it('separates management from use and clears write-only form state', function () {
    $this->rule->update(['permission' => 2]);
    $url = '/api/ab/peer/update/'.$this->book->guid;
    $this->putJson($url, ['id' => '200002', 'password' => ''], $this->headers)->assertForbidden();
    $this->deleteJson('/api/ab/peer/'.$this->book->guid, ['200002'], $this->headers)->assertForbidden();
    $this->rule->update(['can_manage_credential' => true]);
    $this->putJson($url, ['id' => '200002', 'password' => 'replacement-credential-unique'], $this->headers)->assertOk();
    expect(Crypt::decryptString($this->entry->fresh()->password_enc))->toBe('replacement-credential-unique');
    $this->postJson('/api/ab/connect', $this->body, $this->headers)->assertForbidden();
    Livewire::actingAs($this->member, 'web')->test(AddressBookManager::class)
        ->call('selectBook', $this->book->id)->call('openEditEntry', $this->entry->id)
        ->assertSet('entryPassword', '')->assertDontSee('replacement-credential-unique')
        ->set('entryPassword', $this->password)->call('saveEntry')->assertHasNoErrors()
        ->assertSet('entryPassword', '')->assertSet('pendingPassword', null)->assertDontSee($this->password);
    expect(Crypt::decryptString($this->entry->fresh()->password_enc))->toBe($this->password);
});

it('requires a credential manager to attach a new target that inherits the book default', function () {
    $this->book->update(['default_password_enc' => Crypt::encryptString('default')]);
    $this->rule->update(['permission' => 2]);
    $url = '/api/ab/peer/add/'.$this->book->guid;
    $this->postJson($url, ['id' => '100001'], $this->headers)->assertForbidden();
    $this->rule->update(['can_manage_credential' => true]);
    $this->postJson($url, ['id' => '100001'], $this->headers)->assertOk()->assertContent('');
    expect($this->book->entries()->count())->toBe(2);
});

it('links each independent view without transferring ownership or recycling a credential', function () {
    $personal = AddressBook::personalFor($this->member);
    $local = $personal->entries()->create(['rustdesk_id' => '200002', 'alias' => 'My view', 'note' => 'Private']);
    expect($local->device_id)->toBe($this->peer->id)->and($this->entry->device_id)->toBe($local->device_id);
    $local->delete();
    $this->rule->delete();
    expect($this->entry->fresh()->alias)->toBe('Shared name')->and($this->peer->fresh()->user_id)->toBeNull();
    $this->peer->forceDelete();
    expect($this->entry->fresh()->device_id)->toBeNull();
    Device::create(['rustdesk_id' => '200002', 'uuid' => 'reused-id']);
    $this->entry->update(['alias' => 'Metadata only']);
    expect($this->entry->fresh()->device_id)->toBeNull();
    $waiting = $personal->entries()->create(['rustdesk_id' => '300003']);
    $registered = Device::create(['rustdesk_id' => '300003', 'uuid' => 'late']);
    expect($waiting->fresh()->device_id)->toBe($registered->id);
    $this->entry->delete();
    expect(Device::where('rustdesk_id', '200002')->exists())->toBeTrue();
});
