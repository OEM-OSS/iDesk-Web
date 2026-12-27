<?php

use App\Models\AddressBook;
use App\Models\AddressBookRule;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Testing\TestResponse;

const AB_PEER = '123456789';
const AB_SALT = 'Zx8pQ2';
const AB_PASSWORD = 'Escrowed-Pa55'; // gitleaks:allow (made up for the test)

function abUser(bool $admin = false): User
{
    $name = 'u-'.uniqid();

    return User::create([
        'username' => $name,
        'name' => $name,
        'email' => $name.'@example.com',
        'password' => 'secret-password',
        'is_admin' => $admin,
        'is_active' => true,
    ]);
}

/** A shared book owned by $owner holding AB_PEER with an escrowed password. */
function escrowBook(User $owner, string $password = AB_PASSWORD, string $name = 'Fleet'): AddressBook
{
    $book = AddressBook::create(['name' => $name, 'owner_user_id' => $owner->id, 'is_personal' => false]);
    $book->entries()->create([
        'rustdesk_id' => AB_PEER,
        'alias' => 'Front desk',
        'password_enc' => Crypt::encryptString($password),
    ]);

    return $book;
}

function askPassword(User $user, array $body = []): TestResponse
{
    return test()->actingAs($user)->postJson('/webclient/address-book-password', $body + [
        'id' => AB_PEER,
        'salt' => AB_SALT,
        'challenge' => 'chal-2',
    ]);
}

beforeEach(function () {
    $this->owner = abUser(admin: true);
    Device::create(['rustdesk_id' => AB_PEER, 'uuid' => 'registered-peer']);
});

function abProof(string $password, string $salt = AB_SALT): string
{
    return hash('sha256', hash('sha256', $password.$salt, true).'chal-2');
}

it('answers a challenge without returning the password or a reusable hash', function () {
    escrowBook($this->owner);

    $response = askPassword($this->owner)
        ->assertOk()
        ->assertExactJson(['proof' => abProof(AB_PASSWORD)]);

    expect($response->getContent())->not->toContain(AB_PASSWORD)
        ->and($response->getContent())->not->toContain(hash('sha256', AB_PASSWORD.AB_SALT));
    $response->assertJsonMissingPath('hash');
    askPassword($this->owner, ['challenge' => 'other'])->assertOk()->assertJsonMissing(['proof' => $response->json('proof')]);
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

// Fixed vector shared with webclient/src/core/session.address-book.test.ts: the
// The final login bytes match the result of typing the password directly.
it('matches the web client response for a fixed vector', function () {
    escrowBook($this->owner);

    askPassword($this->owner)->assertOk()
        ->assertExactJson(['proof' => 'd650dada78a542a115d1fdb8094819d8fecfa0b79f78e58e057ee67aee88a2ec']);
});

it('gives a different hash for a different salt', function () {
    escrowBook($this->owner);

    askPassword($this->owner, ['salt' => 'OtherSalt'])
        ->assertOk()
        ->assertExactJson(['proof' => abProof(AB_PASSWORD, 'OtherSalt')]);
});

it('serves a user with explicit credential access through a group rule', function () {
    $book = escrowBook($this->owner);
    $member = abUser();
    $group = UserGroup::create(['name' => 'Technicians']);
    $member->groups()->attach($group->id);
    $book->rules()->create(['subject_type' => 'group', 'subject_id' => $group->id, 'permission' => AddressBookRule::PERM_READ,
        'can_connect' => true, 'can_use_credential' => true]);

    askPassword($member)->assertOk()->assertJsonPath('proof', abProof(AB_PASSWORD));
});

it('refuses a user without access to the book', function () {
    escrowBook($this->owner);

    askPassword(abUser())->assertNotFound()->assertJsonMissingPath('hash');
    expect(ConsoleAudit::where('action', 'address-book.password-use')->count())->toBe(0);
});

it('uses the owner\'s own personal-book hash', function () {
    $user = abUser();
    $h1 = hash('sha256', 'personal-pw'.AB_SALT, true);
    AddressBook::personalFor($user)->entries()->create([
        'rustdesk_id' => AB_PEER,
        'hash' => base64_encode($h1),
    ]);

    askPassword($user)->assertOk()->assertExactJson(['proof' => hash('sha256', $h1.'chal-2')]);
});

it('never hands out another user\'s personal-book hash, even to an admin', function () {
    $user = abUser();
    AddressBook::personalFor($user)->entries()->create([
        'rustdesk_id' => AB_PEER,
        'hash' => base64_encode(random_bytes(32)),
    ]);

    askPassword($this->owner)->assertNotFound();
});

it('prefers a shared escrowed password over a personal hash', function () {
    $user = abUser();
    $book = escrowBook($this->owner);
    $book->rules()->create(['subject_type' => 'user', 'subject_id' => $user->id, 'permission' => AddressBookRule::PERM_READ,
        'can_connect' => true, 'can_use_credential' => true]);
    AddressBook::personalFor($user)->entries()->create([
        'rustdesk_id' => AB_PEER,
        'hash' => base64_encode(random_bytes(32)),
    ]);

    askPassword($user)->assertOk()->assertJsonPath('proof', abProof(AB_PASSWORD));
});

it('skips a blank shared password for the user\'s own personal hash', function () {
    $user = abUser();
    $book = escrowBook($this->owner, password: '');
    $book->rules()->create(['subject_type' => 'user', 'subject_id' => $user->id, 'permission' => AddressBookRule::PERM_READ,
        'can_connect' => true, 'can_use_credential' => true]);
    $h1 = hash('sha256', 'personal-pw'.AB_SALT, true);
    AddressBook::personalFor($user)->entries()->create(['rustdesk_id' => AB_PEER, 'hash' => base64_encode($h1)]);

    askPassword($user)->assertOk()->assertExactJson(['proof' => hash('sha256', $h1.'chal-2')]);
});

it('skips an undecryptable shared password for the next shared book', function () {
    $stale = escrowBook($this->owner, name: 'Stale');
    // Encrypted under an old APP_KEY.
    $stale->entries()->update(['password_enc' => (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('old')]);
    escrowBook($this->owner, name: 'Current');

    askPassword($this->owner)->assertOk()->assertExactJson(['proof' => abProof(AB_PASSWORD)]);
    expect(ConsoleAudit::where('action', 'address-book.password-use')->sole()->summary)->toContain('Current');
});

it('reports no entry when nothing is usable, so the page does not auto-connect', function () {
    escrowBook($this->owner, password: '', name: 'Blank');
    $stale = escrowBook($this->owner, name: 'Stale');
    $stale->entries()->update(['password_enc' => (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('old')]);
    AddressBook::personalFor($this->owner)->entries()->create(['rustdesk_id' => AB_PEER, 'hash' => 'not-a-hash']);

    askPassword($this->owner)->assertNotFound();
    $this->actingAs($this->owner)->get('/webclient?id='.AB_PEER)->assertOk()->assertSee('"available":false', false);
});

it('accepts a device id with spaces, as the web client shows it', function () {
    escrowBook($this->owner);

    askPassword($this->owner, ['id' => '123 456 789'])->assertOk();
});

it('audit-logs who used which device, without the secret', function () {
    escrowBook($this->owner, name: 'Front office');

    askPassword($this->owner)->assertOk();

    $row = ConsoleAudit::where('action', 'address-book.password-use')->sole();
    expect($row->user_id)->toBe($this->owner->id)
        ->and($row->target_type)->toBe('device')
        ->and($row->target_id)->toBe(AB_PEER)
        ->and($row->summary)->toContain('Front office')
        ->and($row->summary)->not->toContain(AB_PASSWORD)
        ->and($row->summary)->not->toContain(hash('sha256', AB_PASSWORD.AB_SALT));
});

it('is not reachable signed out or with GET', function () {
    escrowBook($this->owner);

    $this->postJson('/webclient/address-book-password', ['id' => AB_PEER, 'salt' => AB_SALT])->assertUnauthorized();
    $this->actingAs($this->owner)->get('/webclient/address-book-password?id='.AB_PEER.'&salt='.AB_SALT)
        ->assertMethodNotAllowed();
});

it('validates the salt and challenge', function () {
    escrowBook($this->owner);
    askPassword($this->owner, ['challenge' => ''])->assertUnprocessable();
    askPassword($this->owner, ['challenge' => str_repeat('x', 129)])->assertUnprocessable();

    askPassword($this->owner, ['salt' => ''])->assertUnprocessable();
    askPassword($this->owner, ['salt' => str_repeat('a', 129)])->assertUnprocessable();
    askPassword($this->owner, ['salt' => "bad salt\n"])->assertUnprocessable();
});

it('can be switched off', function () {
    escrowBook($this->owner);
    config(['idesk.webclient_address_book_passwords' => false]);

    askPassword($this->owner)->assertNotFound();
});

it('tells the web client page whether the device has an entry, but not the password', function () {
    escrowBook($this->owner);

    $page = $this->actingAs($this->owner)->get('/webclient?id='.AB_PEER)->assertOk();
    $page->assertSee('"available":true', false);
    $page->assertSee('\/webclient\/address-book-password', false);
    $page->assertDontSee(AB_PASSWORD);

    $this->actingAs($this->owner)->get('/webclient?id=987654321')->assertOk()->assertSee('"available":false', false);
});

/** A shared book with a default password, holding AB_PEER without a password of its own. */
function defaultPasswordBook(User $owner, string $default, string $name = 'Site'): AddressBook
{
    $book = AddressBook::create([
        'name' => $name,
        'owner_user_id' => $owner->id,
        'is_personal' => false,
        'default_password_enc' => Crypt::encryptString($default),
    ]);
    $book->entries()->create(['rustdesk_id' => AB_PEER]);

    return $book;
}

it('uses the book\'s default password for an entry without its own', function () {
    $user = abUser();
    $book = defaultPasswordBook($this->owner, 'Book-Default-1');
    $book->rules()->create(['subject_type' => 'user', 'subject_id' => $user->id, 'permission' => AddressBookRule::PERM_READ,
        'can_connect' => true, 'can_use_credential' => true]);

    askPassword($user)->assertOk()->assertExactJson(['proof' => abProof('Book-Default-1')]);
    $this->actingAs($user)->get('/webclient?id='.AB_PEER)->assertOk()->assertSee('"available":true', false);
    expect(ConsoleAudit::where('action', 'address-book.password-use')->sole()->summary)->toContain('Site');
});

it('keeps a book\'s default password from a user who cannot read the book', function () {
    defaultPasswordBook($this->owner, 'Book-Default-1');

    askPassword(abUser())->assertNotFound();
});

it('uses a legacy empty override as a default only for authorized readers', function () {
    $book = defaultPasswordBook($this->owner, 'Book-Default-1');
    $book->entries()->update(['password_enc' => Crypt::encryptString('')]);
    $reader = abUser();
    $book->rules()->create(['subject_type' => 'user', 'subject_id' => $reader->id, 'permission' => AddressBookRule::PERM_READ,
        'can_connect' => true, 'can_use_credential' => true]);

    askPassword(abUser())->assertNotFound()->assertJsonMissingPath('hash');
    askPassword($reader)->assertOk()->assertExactJson(['proof' => abProof('Book-Default-1')]);
    expect(ConsoleAudit::where('action', 'address-book.password-use')->sole()->user_id)->toBe($reader->id);
});

it('never inherits the default when the override cannot be decrypted', function () {
    $book = defaultPasswordBook($this->owner, 'Book-Default-1');
    $otherKey = new Encrypter(random_bytes(32), 'AES-256-CBC');
    $book->entries()->update(['password_enc' => $otherKey->encryptString('')]);

    askPassword($this->owner)->assertNotFound()->assertJsonMissingPath('hash');
    expect(ConsoleAudit::where('action', 'address-book.password-use')->count())->toBe(0);
});

it('ranks a legacy empty override below a later explicit password', function () {
    $book = defaultPasswordBook($this->owner, 'Book-Default-1');
    $book->entries()->update(['password_enc' => Crypt::encryptString('')]);
    escrowBook($this->owner);

    askPassword($this->owner)->assertOk()->assertExactJson(['proof' => abProof(AB_PASSWORD)]);
});

it('prefers an entry\'s own password over an older book\'s default', function () {
    defaultPasswordBook($this->owner, 'Book-Default-1');
    escrowBook($this->owner);

    askPassword($this->owner)->assertOk()->assertExactJson(['proof' => abProof(AB_PASSWORD)]);
});

it('prefers a book\'s default password over a personal hash', function () {
    defaultPasswordBook($this->owner, 'Book-Default-1');
    AddressBook::personalFor($this->owner)->entries()->create([
        'rustdesk_id' => AB_PEER,
        'hash' => base64_encode(random_bytes(32)),
    ]);

    askPassword($this->owner)->assertOk()->assertExactJson(['proof' => abProof('Book-Default-1')]);
});
