<?php

use App\Livewire\BackupManager;
use App\Livewire\ClientDownloadManager;
use App\Models\AddressBook;
use App\Models\ApiToken;
use App\Models\ClientDownload;
use App\Models\ClientToken;
use App\Models\ConsoleAudit;
use App\Models\DeviceShare;
use App\Models\DeviceShareSession;
use App\Models\Invitation;
use App\Models\OidcAuthRequest;
use App\Models\PasswordReset;
use App\Models\RelayNode;
use App\Models\RelayNodeCredential;
use App\Models\RelaySession;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Backups\BackupService;
use App\Services\Backups\FtpTarget;
use App\Services\Backups\RemoteConflict;
use App\Services\Backups\RemoteSizeUnknown;
use App\Services\Backups\S3Target;
use App\Services\Backups\ServerRestore;
use App\Services\RelayNodeManager;
use App\Services\RelayNodeMigration;
use App\Services\RelayPool;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

function removeBackupTestTree(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}

function backupAdmin(): User
{
    $user = User::create(['username' => 'backup-admin', 'password' => 'secret-password', 'is_admin' => true]);
    test()->actingAs($user);

    return $user;
}

function backupViewer(): User
{
    $role = Role::create([
        'name' => 'Settings viewer',
        'permissions' => Role::normalizePermissions(['setting' => 'r']),
    ]);

    return User::factory()->create(['role_id' => $role->id]);
}

function backupInstaller(): ClientDownload
{
    Storage::fake(ClientDownload::DISK);
    $bytes = 'installer-content';
    $name = 'idesk-Build001.exe';
    Storage::disk(ClientDownload::DISK)->put($name, $bytes);

    return ClientDownload::create([
        'label' => 'Windows client', 'platform' => 'windows', 'filename' => $name,
        'original_name' => 'idesk.exe', 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
        'is_published' => true,
    ]);
}

/** Point the app at another APP_KEY the way a different install would have one. */
function swapAppKey(string $key): void
{
    config(['app.key' => $key]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstances();
}

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/idesk-backup-test-'.bin2hex(random_bytes(4));
    mkdir($this->dir.'/server-state', 0700, true);
    $pair = sodium_crypto_sign_keypair();
    $this->privateKey = base64_encode(sodium_crypto_sign_secretkey($pair));
    $this->publicKey = base64_encode(sodium_crypto_sign_publickey($pair));
    file_put_contents($this->dir.'/server-state/id_ed25519', $this->privateKey);
    file_put_contents($this->dir.'/server-state/id_ed25519.pub', $this->publicKey);
    $peers = new PDO('sqlite:'.$this->dir.'/server-state/db_v2.sqlite3');
    $peers->exec('CREATE TABLE peer (guid BLOB PRIMARY KEY NOT NULL, id TEXT UNIQUE NOT NULL,
        uuid BLOB NOT NULL, pk BLOB NOT NULL, user BLOB, status INTEGER, info TEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) WITHOUT ROWID');
    config([
        'idesk.backups_path' => $this->dir.'/backups',
        'idesk.server_dir' => $this->dir.'/server-state',
        'idesk.embedded_server' => false,
        'idesk.public_key' => '',
        'idesk.private_key_file' => '',
        'idesk.public_key_derived' => false,
        'idesk.mounted_public_key' => '',
    ]);
});

afterEach(function () {
    removeBackupTestTree($this->dir);
});

it('writes one archive holding the database, the app key and the server files', function () {
    Setting::put('rdgen_url', 'https://rdgen.example');

    config(['idesk.build_version' => 'test-123456789abc', 'idesk.api_version' => '1.24.2']);
    $backup = app(BackupService::class)->create();

    expect($backup['path'])->toBeFile()
        ->and($backup['name'])->toStartWith('idesk-backup-')
        ->and($backup['name'])->toMatch(BackupService::NAME_PATTERN)
        ->and($backup['path'].'.json')->toBeFile();

    $tar = new PharData($backup['path']);
    expect(isset($tar['manifest.json']))->toBeTrue()
        ->and(isset($tar['db/settings.ndjson.gz']))->toBeTrue()
        ->and(isset($tar['db/users.ndjson.gz']))->toBeTrue()
        ->and(isset($tar['files/app_key']))->toBeTrue()
        ->and(isset($tar['files/idesk-server/id_ed25519']))->toBeTrue()
        ->and((string) $tar['files/app_key']->getContent())->toBe((string) config('app.key'))
        ->and((string) $tar['files/idesk-server/id_ed25519']->getContent())->toBe($this->privateKey);

    $manifest = $backup['manifest'];
    expect($manifest['format'])->toBe(1)
        ->and($manifest['app'])->toBe('idesk')
        ->and($manifest['app_version'])->toBe('test-123456789abc')
        ->and($manifest['tables'])->toHaveKey('settings')
        ->and($manifest['tables'])->toHaveKey('migrations')
        ->and($manifest['tables'])->not->toHaveKey('cache')
        ->and($manifest['tables'])->not->toHaveKey('sessions')
        ->and($manifest['tables'])->not->toHaveKey('pending_server_restores')
        ->and($manifest['files'])->toContain('idesk-server/id_ed25519.pub');
});

it('keeps the console snapshot consistent when another connection commits between tables', function () {
    $path = $this->dir.'/console.sqlite';
    $writer = new PDO('sqlite:'.$path);
    $writer->exec('PRAGMA journal_mode=WAL');
    $writer->exec('CREATE TABLE pending_server_restores (id INTEGER PRIMARY KEY)');
    foreach (['settings', 'users'] as $table) {
        $writer->exec("CREATE TABLE {$table} (id INTEGER PRIMARY KEY, revision INTEGER)");
        $writer->exec("INSERT INTO {$table} VALUES (1, 1)");
    }
    $default = DB::getDefaultConnection();
    config(['database.connections.backup_snapshot' => ['driver' => 'sqlite', 'database' => $path]]);
    DB::setDefaultConnection('backup_snapshot');
    try {
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$writer, &$changed) {
            if ($changed || $query->connectionName !== 'backup_snapshot' || ! str_contains($query->sql, 'from "settings"')) {
                return;
            }
            $changed = true;
            $writer->exec('BEGIN; UPDATE settings SET revision = 2; UPDATE users SET revision = 2; COMMIT');
        });

        $backup = app(BackupService::class)->create();
        $archive = new PharData($backup['path']);
        expect($changed)->toBeTrue();
        foreach (['settings', 'users'] as $table) {
            $row = json_decode(gzdecode($archive["db/{$table}.ndjson.gz"]->getContent()), true, flags: JSON_THROW_ON_ERROR);
            expect((int) $row['revision'])->toBe(1)
                ->and((int) $writer->query("SELECT revision FROM {$table}")->fetchColumn())->toBe(2);
        }
    } finally {
        DB::setDefaultConnection($default);
        DB::purge('backup_snapshot');
        $writer = null;
    }
});

it('includes committed peer rows still in the WAL in the standalone snapshot', function () {
    $live = new PDO('sqlite:'.$this->dir.'/server-state/db_v2.sqlite3');
    expect($live->query('PRAGMA journal_mode=WAL')->fetchColumn())->toBe('wal');
    $live->exec('PRAGMA wal_autocheckpoint=0');
    $live->exec("INSERT INTO peer (guid, id, uuid, pk, info) VALUES (randomblob(16), 'wal-peer', randomblob(16), randomblob(32), '{}')");

    $backup = app(BackupService::class)->create();
    $tar = new PharData($backup['path']);
    file_put_contents($this->dir.'/snapshot.sqlite', $tar['files/idesk-server/db_v2.sqlite3']->getContent());
    $snapshot = new PDO('sqlite:'.$this->dir.'/snapshot.sqlite');
    expect($snapshot->query('SELECT id FROM peer')->fetchColumn())->toBe('wal-peer');
});

it('does not publish an archive if the peer database cannot be snapshotted', function () {
    file_put_contents($this->dir.'/server-state/db_v2.sqlite3', 'incomplete');
    $service = app(BackupService::class);
    expect(fn () => $service->create())->toThrow(RuntimeException::class, 'Could not create a consistent server peer database snapshot.');
    expect($service->list())->toBeEmpty()
        ->and(glob($this->dir.'/backups/.work-*'))->toBe([]);
});

it('does not silently create a partial server archive', function (string $name) {
    unlink($this->dir.'/server-state/'.$name);
    $service = app(BackupService::class);
    expect(fn () => $service->create())->toThrow(RuntimeException::class, "Cannot read server file {$name}")
        ->and($service->list())->toBeEmpty();
})->with(['id_ed25519', 'db_v2.sqlite3']);

it('writes and reads archives under a dotted path without moving the working directory', function () {
    // PR #106: PharData probes dotted components such as a domain-named
    // site root, which open_basedir hosts reject. Archives are opened by bare
    // name from their own directory; the cwd must come back afterwards.
    config(['idesk.backups_path' => $this->dir.'/example.com/backups']);
    $cwd = getcwd();

    $service = app(BackupService::class);
    $backup = $service->create();

    expect($service->readManifest($backup['path'])['app'])->toBe('idesk')
        ->and(getcwd())->toBe($cwd);
});

it('restores every data table and stages the server files', function () {
    $service = app(BackupService::class);

    Setting::put('rdgen_url', 'before');
    Setting::put(Setting::INSTALLATION_ID, str_repeat('a', 64));
    $kept = User::create(['username' => 'kept', 'password' => 'x']);
    ClientToken::issue($kept);
    $kept->forceFill(['remember_token' => 'previous-login', 'browser_session_version' => str_repeat('a', 32)])->save();
    $backup = $service->create();

    Setting::put('rdgen_url', 'after');
    Setting::put(Setting::INSTALLATION_ID, str_repeat('b', 64));
    Setting::put('brand_new_key', 'added later');
    $kept->delete();
    ClientToken::issue(User::create(['username' => 'later', 'password' => 'x']));
    expect($backup['manifest']['tables'])->not->toHaveKey('client_tokens');

    $result = $service->restore($backup['path']);
    $restored = User::findOrFail($kept->getKey());
    $batch = DB::table('pending_server_restores')->sole()->batch;

    expect(Setting::get('rdgen_url'))->toBe('before')
        ->and(Setting::get(Setting::INSTALLATION_ID))->toBe(str_repeat('b', 64))
        ->and(Setting::get('brand_new_key'))->toBeNull()
        ->and(User::where('username', 'kept')->exists())->toBeTrue()
        ->and(ClientToken::count())->toBe(0)
        ->and($restored->account_uid)->toBe($kept->account_uid)
        ->and($restored->remember_token)->toBeNull()
        ->and($restored->browser_session_version)->toHaveLength(32)->not->toBe(str_repeat('a', 32))
        ->and(User::where('username', 'later')->exists())->toBeFalse()
        ->and($result['rows'])->toBeGreaterThan(0)
        ->and($result['rekeyed'])->toBeFalse()
        ->and($result['files'])->toContain('id_ed25519')
        ->and($result['restart_needed'])->toBeTrue()
        ->and($this->dir.'/server-state/id_ed25519.restore')->not->toBeFile()
        ->and(file_get_contents($this->dir.'/server-state/.idesk-restore-'.$batch.'/id_ed25519'))->toBe($this->privateKey)
        // The live file is never touched while the server may hold it open.
        ->and(file_get_contents($this->dir.'/server-state/id_ed25519'))->toBe($this->privateKey);
    expect(fn () => $service->restore($backup['path']))->toThrow(RuntimeException::class, 'pending');
    expect(fn () => $service->create())->toThrow(RuntimeException::class, 'pending');
});

it('restores automation but never an invitation, viewer lease or usable share from either archive format', function (bool $legacy) {
    $admin = backupAdmin();
    $device = \App\Models\Device::create(['rustdesk_id' => '654321', 'uuid' => 'backup-peer']);
    $share = DeviceShare::create([
        'user_id' => $admin->id, 'device_id' => $device->id, 'label' => 'Test', 'max_viewers' => 2,
        'token_hash' => DeviceShare::newToken()['hash'], 'expires_at' => now()->addHour(),
    ]);
    $revoked = DeviceShare::create([
        'user_id' => $admin->id, 'device_id' => $device->id, 'label' => 'Previously revoked', 'max_viewers' => 1,
        'token_hash' => DeviceShare::newToken()['hash'], 'expires_at' => now()->addHour(), 'revoked_at' => now()->subDay(),
    ]);
    $revokedAt = $revoked->fresh()->revoked_at->timestamp;
    $session = $share->sessions()->create([
        'key_hash' => hash('sha256', 'viewer'), 'started_at' => now(), 'last_seen_at' => now(),
    ]);
    [$pending] = Invitation::issue(['username' => 'pending', 'email' => 'p@example.test'], $admin);
    [$accepted] = Invitation::issue(['username' => 'accepted', 'email' => 'a@example.test'], $admin);
    $accepted->update(['accepted_at' => now()]);
    [, $secret] = ApiToken::issue($admin, 'active', ['device' => 'r']);
    ApiToken::issue($admin, 'expired', [], now()->subHour());
    ApiToken::issue($admin, 'disabled', [])[0]->update(['is_active' => false]);
    $backup = app(BackupService::class)->create();
    $manifest = $backup['manifest'];
    expect($manifest['tables'])->not->toHaveKey('device_share_sessions')
        ->and($manifest['tables']['invitations'])->toBe(1);
    if ($legacy) {
        $tar = new PharData($backup['path']);
        foreach (['device_share_sessions' => $session, 'invitations' => $pending] as $table => $model) {
            $file = 'db/'.$table.'.ndjson.gz';
            $rows = isset($tar[$file]) ? gzdecode($tar[$file]->getContent()) : '';
            $tar->addFromString($file, gzencode($rows.json_encode($model->getRawOriginal(), JSON_THROW_ON_ERROR)."\n"));
            $manifest['tables'][$table] = ($manifest['tables'][$table] ?? 0) + 1;
        }
        $tar->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        unset($tar);
    }
    $share->update(['revoked_at' => now()]);
    ApiToken::query()->delete();
    $component = Livewire::test(BackupManager::class)->call('restore', $backup['name'])->assertSet('notice.tone', 'success');
    expect($component->get('notice')['text'])->toContain(__('messages.restore_access', ['count' => 1]))
        ->and(ConsoleAudit::where('action', 'backup.restore')->sole()->summary)->toContain('1 active API tokens')
        ->and(DeviceShareSession::count())->toBe(0)
        ->and($share->refresh()->revoked_at)->not->toBeNull()
        ->and($revoked->refresh()->revoked_at->timestamp)->toBe($revokedAt)
        ->and(Invitation::sole()->id)->toBe($accepted->id)
        ->and(ApiToken::count())->toBe(3)
        ->and(ApiToken::findValid($secret)?->name)->toBe('active');
})->with([false, true]);

it('restores device links and per-book rights without reviving a native grant', function (bool $legacy) {
    $user = User::factory()->create();
    $member = User::factory()->create();
    $device = \App\Models\Device::create(['rustdesk_id' => '654321', 'uuid' => 'backup-peer']);
    \App\Models\Device::create(['rustdesk_id' => '123456', 'uuid' => 'backup-caller']);
    $token = ClientToken::issue($member, ['id' => '123456', 'uuid' => 'backup-caller']);
    $book = AddressBook::create(['name' => 'Restored group', 'owner_user_id' => $user->id]);
    $entry = $book->entries()->create(['rustdesk_id' => '654321', 'password_enc' => Crypt::encryptString('server-side')]);
    $rule = $book->rules()->create(['subject_type' => 'user', 'subject_id' => $member->id, 'permission' => 3,
        'can_connect' => true, 'can_use_credential' => true, 'can_delegate' => true, 'can_manage_credential' => true]);
    $headers = ['Authorization' => 'Bearer '.$token->token];
    $grant = $this->postJson('/api/ab/connect', ['id' => '654321', 'guid' => $book->guid], $headers)
        ->assertOk()->json('grant');
    $service = app(BackupService::class);
    $backup = $service->create();
    expect($backup['manifest']['tables'])->not->toHaveKey('client_tokens')
        ->and($backup['manifest']['tables'])->not->toHaveKey('cache');
    $tar = new PharData($backup['path']);
    foreach (['address_book_entries' => ['device_id', 'device_linked'],
        'address_book_rules' => \App\Models\AddressBookRule::CAPABILITIES] as $table => $fields) {
        $path = 'db/'.$table.'.ndjson.gz';
        $contents = gzdecode($tar[$path]->getContent());
        expect($contents)->not->toContain($grant)->not->toContain('server-side');
        if ($legacy) {
            $row = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            $old = array_diff_key($row, array_flip($fields));
            $tar->addFromString($path, gzencode(json_encode($old, JSON_THROW_ON_ERROR)."\n"));
        }
    }
    unset($tar);
    $entry->delete();
    $rule->delete();
    $service->restore($backup['path']);
    $restored = $rule->newQuery()->findOrFail($rule->id);
    expect($restored->can_view)->toBeTrue()
        ->and($restored->can_connect)->toBe(! $legacy)
        ->and($restored->can_use_credential)->toBe(! $legacy)
        ->and($restored->can_manage_credential)->toBe(! $legacy)
        ->and($restored->can_delegate)->toBe(! $legacy)
        ->and($book->entries()->sole()->device_id)->toBe($device->id)
        ->and(Crypt::decryptString($book->entries()->sole()->password_enc))->toBe('server-side')
        ->and(ClientToken::count())->toBe(0);
    Auth::forgetGuards();
    $this->postJson('/api/ab/credential', ['id' => '654321', 'grant' => $grant,
        'salt' => 's', 'challenge' => 'c'], $headers)->assertUnauthorized();
})->with([true, false]);

it('assigns a fresh personal identity to an older archive without an account UID', function () {
    $user = User::factory()->create();
    $service = app(BackupService::class);
    $backup = $service->create();
    $tar = new PharData($backup['path']);
    $path = 'db/users.ndjson.gz';
    $row = json_decode(gzdecode($tar[$path]->getContent()), true, 512, JSON_THROW_ON_ERROR);
    unset($row['account_uid']);
    $tar->addFromString($path, gzencode(json_encode($row, JSON_THROW_ON_ERROR)."\n"));
    unset($tar);
    $service->restore($backup['path']);
    expect($user->fresh()->account_uid)->toHaveLength(36)->not->toBe($user->account_uid);
});

it('checks the live peer schema without creating tables or requiring registered devices', function () {
    $path = $this->dir.'/probe.sqlite';
    expect(ServerRestore::peerState($this->dir.'/server-state/db_v2.sqlite3'))->toBe('ready')
        ->and(ServerRestore::peerState($path))->toBe('invalid')
        ->and($path)->not->toBeFile();
    $db = new PDO('sqlite:'.$path);
    $db->exec('PRAGMA user_version = 1');
    expect(ServerRestore::peerState($path))->toBe('empty');
    $db->exec('CREATE TABLE unrelated (id INTEGER)');
    $before = hash_file('sha256', $path);
    expect(ServerRestore::peerState($path))->toBe('invalid')
        ->and(hash_file('sha256', $path))->toBe($before);
    $db->exec('CREATE TABLE peer (id TEXT)');
    expect(ServerRestore::peerState($path))->toBe('invalid');
});

it('accepts only committed and intact staged peers when the live database is missing', function () {
    $service = app(BackupService::class);
    $backup = $service->create();
    $this->artisan('idesk:apply-server-restore --check-peer-restore')->assertFailed();
    $service->restore($backup['path']);
    $batch = DB::table('pending_server_restores')->sole()->batch;
    unlink($this->dir.'/server-state/db_v2.sqlite3');
    $this->artisan('idesk:apply-server-restore --check-peer-restore')->assertSuccessful();
    expect($this->dir.'/server-state/db_v2.sqlite3')->not->toBeFile();
    file_put_contents($this->dir.'/server-state/.idesk-restore-'.$batch.'/db_v2.sqlite3', 'damaged');
    $this->artisan('idesk:apply-server-restore --check-peer-restore')->assertFailed();
    expect(DB::table('pending_server_restores')->count())->toBe(1);
});

it('reads complete legacy rows through the byte limit and rejects larger ones before restoring', function (int $extra) {
    $service = app(BackupService::class);
    $user = User::factory()->create();
    $backup = $service->create();
    $tar = new PharData($backup['path']);
    $member = 'db/users.ndjson.gz';
    $row = trim(gzdecode($tar[$member]->getContent()));
    // An obsolete column exercises both the reader and re-key writer without
    // requiring a wide column in the destination database.
    $prefix = '{"old_field":"';
    $suffix = '",'.substr($row, 1);
    $bytes = 32 * 1024 * 1024 + $extra;
    $tar->addFromString($member, gzencode($prefix.str_repeat('x', $bytes - strlen($prefix.$suffix)).$suffix."\r\n"));
    unset($tar);
    DB::table('users')->where('id', $user->id)->delete();

    if ($extra === 0) {
        $result = $service->restore($backup['path']);
        expect($result['dropped_columns']['users'])->toContain('old_field')
            ->and(User::find($user->id)?->username)->toBe($user->username);
    } else {
        expect(fn () => $service->restore($backup['path']))->toThrow(RuntimeException::class, '32 MiB')
            ->and(User::find($user->id))->toBeNull()
            ->and(DB::table('pending_server_restores')->exists())->toBeFalse();
    }
})->with([0, 1]);

it('does not publish a backup with a row too large to restore', function () {
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('Uses SQLite to populate a value beyond the normal column width.');
    }
    $service = app(BackupService::class);
    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['username' => str_repeat('x', 32 * 1024 * 1024)]);
    expect(fn () => $service->create())->toThrow(RuntimeException::class, '32 MiB')
        ->and($service->list())->toBeEmpty();
});

it('expires previous login handoffs only when the restored users commit', function () {
    $service = app(BackupService::class);
    $user = User::factory()->create();
    $backup = $service->create();
    config(['idesk.embedded_hbbr' => false]);
    app(RelayNodeMigration::class)->migrate();
    [, $token] = app(RelayNodeManager::class)->create(['name' => 'C', 'advertise_host' => 'c.example']);
    [, $old] = PasswordReset::issue($user);
    DB::table('password_reset_tokens')->insert(['email' => 'local@example.com', 'token' => 'previous']);
    OidcAuthRequest::start(['id' => '1234']);

    // Duplicate primary key after preflight, forcing a rollback inside the transaction.
    $bad = $this->dir.'/duplicate.tar';
    copy($backup['path'], $bad);
    $tar = new PharData($bad);
    $rows = gzdecode($tar['db/users.ndjson.gz']->getContent());
    $tar->addFromString('db/users.ndjson.gz', gzencode($rows.$rows));
    $manifest = $backup['manifest'];
    $manifest['tables']['users'] *= 2;
    $tar->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    unset($tar);
    expect(fn () => $service->restore($bad))->toThrow(\Illuminate\Database\QueryException::class)
        ->and(RelayNodeCredential::sole()->token_hash)->toBe(hash('sha256', $token))
        ->and(PasswordReset::findValid($old))->not->toBeNull()
        ->and(OidcAuthRequest::count())->toBe(1);

    $service->restore($backup['path']);
    expect(PasswordReset::findValid($old))->toBeNull()
        ->and(RelayNodeCredential::count())->toBe(0)
        ->and(DB::table('password_reset_tokens')->exists())->toBeFalse()
        ->and(OidcAuthRequest::count())->toBe(0);
    [, $new] = PasswordReset::issue($user->fresh());
    expect(PasswordReset::findValid($new))->not->toBeNull();
});

it('restores installer bytes without overwriting another install or copying unlisted files', function (bool $collision) {
    $download = backupInstaller();
    $disk = Storage::disk(ClientDownload::DISK);
    $disk->put('unrelated.exe', 'private');
    $service = app(BackupService::class);
    $backup = $service->create();
    expect($backup['manifest']['downloads'])->toBe([$download->id => $download->sha256]);
    $download->delete();
    $disk->delete('unrelated.exe');
    if ($collision) {
        $disk->put($download->filename, 'another installer');
    } else {
        $root = dirname($disk->path($download->filename));
        rmdir($root);
        expect(is_dir($root))->toBeFalse();
    }
    $result = $service->restore($backup['path']);
    $restored = ClientDownload::sole();
    expect($result['missing_downloads'])->toBe(0)
        ->and($restored->is_published)->toBeTrue()
        ->and($disk->get($restored->filename))->toBe('installer-content')
        ->and($disk->exists('unrelated.exe'))->toBeFalse();
    if ($collision) {
        expect($disk->get($download->filename))->toBe('another installer');
    }
})->with([false, true]);

it('checks installer contents and size before changing live data', function (string $bytes) {
    $download = backupInstaller();
    $service = app(BackupService::class);
    $backup = $service->create();
    $tar = new PharData($backup['path']);
    $tar->addFromString('downloads/'.$download->id, $bytes);
    unset($tar);
    $download->delete();
    Setting::put('rdgen_url', 'keep');
    expect(fn () => $service->restore($backup['path']))->toThrow(RuntimeException::class)
        ->and(Storage::disk(ClientDownload::DISK)->allFiles())->toBeEmpty()
        ->and(Setting::get('rdgen_url'))->toBe('keep')
        ->and(DB::table('pending_server_restores')->exists())->toBeFalse();
})->with(['short', 'installer-CONTENT']);

it('rejects paths in client installer metadata before archiving any bytes', function () {
    backupInstaller()->update(['filename' => '../installer.exe']);
    $service = app(BackupService::class);
    expect(fn () => $service->create())->toThrow(RuntimeException::class, 'Invalid client installer metadata')
        ->and($service->list())->toBeEmpty();
});

it('discards staged downloads on later failure and preserves unpublished builds on retry', function () {
    $download = backupInstaller();
    $download->update(['is_published' => false, 'sha256' => null]);
    $service = app(BackupService::class);
    $backup = $service->create();
    $download->delete();

    config(['idesk.server_dir' => $this->dir.'/offline']);
    expect(fn () => $service->restore($backup['path']))->toThrow(RuntimeException::class, 'writable server directory')
        ->and(Storage::disk(ClientDownload::DISK)->allFiles())->toBeEmpty()
        ->and(ClientDownload::count())->toBe(0);

    config(['idesk.server_dir' => $this->dir.'/server-state']);
    $service->restore($backup['path']);
    $restored = ClientDownload::sole();
    expect($restored->sha256)->toBe(hash('sha256', 'installer-content'))
        ->and($restored->is_published)->toBeFalse()
        ->and($restored->fileExists())->toBeTrue();
});

it('only publishes a legacy installer with matching local bytes', function (bool $available) {
    $download = backupInstaller();
    $service = app(BackupService::class);
    $backup = $service->create();
    $manifest = $backup['manifest'];
    unset($manifest['downloads']);
    $tar = new PharData($backup['path']);
    unset($tar['downloads/'.$download->id]);
    $tar->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    unset($tar);
    if (! $available) {
        Storage::disk(ClientDownload::DISK)->delete($download->filename);
    }

    $result = $service->restore($backup['path']);
    expect($result['missing_downloads'])->toBe($available ? 0 : 1)
        ->and($download->fresh()->is_published)->toBe($available);
    if (! $available) {
        Livewire::actingAs(User::factory()->admin()->create())
            ->test(ClientDownloadManager::class)
            ->call('togglePublished', $download->id)->assertHasErrors('file')
            ->set('isPublished', true)->call('save')->assertHasErrors('file');
        expect($download->fresh()->is_published)->toBeFalse();
    }
})->with([true, false]);

it('restores a console-only archive without a server directory or pending batch', function () {
    config(['idesk.server_dir' => '']);
    $service = app(BackupService::class);
    Setting::put('rdgen_url', 'saved');
    $backup = $service->create();
    Setting::put('rdgen_url', 'changed');

    expect($service->restore($backup['path'])['restart_needed'])->toBeFalse()
        ->and(Setting::get('rdgen_url'))->toBe('saved')
        ->and(DB::table('pending_server_restores')->exists())->toBeFalse();
});

it('only accepts legacy key-only archives with a matching existing server and peer database', function () {
    $service = app(BackupService::class);
    Setting::put('rdgen_url', 'archived');
    $backup = $service->create();
    $archive = new PharData($backup['path']);
    $manifest = $backup['manifest'];
    foreach (['id_ed25519.pub', 'db_v2.sqlite3'] as $name) {
        $archive->delete('files/idesk-server/'.$name);
        $manifest['files'] = array_values(array_diff($manifest['files'], ['idesk-server/'.$name]));
    }
    $archive->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    unset($archive);

    $server = $this->dir.'/server-state';
    $other = sodium_crypto_sign_keypair();
    file_put_contents($server.'/id_ed25519', base64_encode(sodium_crypto_sign_secretkey($other)));
    file_put_contents($server.'/id_ed25519.pub', base64_encode(sodium_crypto_sign_publickey($other)));
    Setting::put('rdgen_url', 'live');
    expect(fn () => $service->restore($backup['path']))->toThrow(RuntimeException::class, 'same server identity')
        ->and(Setting::get('rdgen_url'))->toBe('live')
        ->and(DB::table('pending_server_restores')->exists())->toBeFalse();

    file_put_contents($server.'/id_ed25519', $this->privateKey);
    file_put_contents($server.'/id_ed25519.pub', $this->publicKey);
    rename($server.'/db_v2.sqlite3', $server.'/offline.sqlite3');
    expect(fn () => $service->restore($backup['path']))->toThrow(RuntimeException::class, 'same server identity')
        ->and(Setting::get('rdgen_url'))->toBe('live')
        ->and(DB::table('pending_server_restores')->exists())->toBeFalse();
    rename($server.'/offline.sqlite3', $server.'/db_v2.sqlite3');
    $before = hash_file('sha256', $server.'/db_v2.sqlite3');
    $service->restore($backup['path']);
    ServerRestore::adopt();
    expect(Setting::get('rdgen_url'))->toBe('archived')
        ->and(hash_file('sha256', $server.'/db_v2.sqlite3'))->toBe($before)
        ->and(file_get_contents($server.'/id_ed25519.pub'))->toBe($this->publicKey);
});

it('preflights the archive and deployment before changing console or server data', function (string $case, string $error) {
    $service = app(BackupService::class);
    $backup = $service->create();
    $server = $this->dir.'/server-state';
    $archive = new PharData($backup['path']);
    $other = sodium_crypto_sign_keypair();
    $otherPub = base64_encode(sodium_crypto_sign_publickey($other));

    switch ($case) {
        case 'private':
            $archive->addFromString('files/idesk-server/id_ed25519', 'truncated');
            break;
        case 'seed':
            $archive->addFromString('files/idesk-server/id_ed25519', base64_encode(str_repeat("\0", 64)));
            break;
        case 'public':
            $archive->addFromString('files/idesk-server/id_ed25519.pub', $otherPub);
            break;
        case 'sqlite':
            $archive->addFromString('files/idesk-server/db_v2.sqlite3', 'incomplete');
            break;
        case 'schema':
            $otherDb = new PDO('sqlite:'.$this->dir.'/wrong.sqlite');
            $otherDb->exec('CREATE TABLE peer (id TEXT)');
            unset($otherDb);
            $archive->addFile($this->dir.'/wrong.sqlite', 'files/idesk-server/db_v2.sqlite3');
            break;
        case 'destination':
            config(['idesk.server_dir' => $this->dir.'/missing']);
            break;
        case 'legacy':
            file_put_contents($server.'/db_v2.sqlite3.restore', 'old');
            break;
        case 'pin':
            config(['idesk.public_key' => $otherPub]);
            break;
        case 'mount':
            file_put_contents($this->dir.'/mounted', base64_encode(sodium_crypto_sign_secretkey($other)));
            config(['idesk.private_key_file' => $this->dir.'/mounted']);
            break;
        case 'root-mount':
            config(['idesk.private_key_file' => $this->dir.'/unreadable', 'idesk.mounted_public_key' => $otherPub]);
            break;
    }
    unset($archive);
    Setting::put('rdgen_url', 'live');
    expect(fn () => $service->restore($backup['path']))->toThrow(RuntimeException::class, $error)
        ->and(Setting::get('rdgen_url'))->toBe('live')
        ->and(file_get_contents($server.'/id_ed25519'))->toBe($this->privateKey)
        ->and(DB::table('pending_server_restores')->exists())->toBeFalse()
        ->and(glob($server.'/.idesk-restore-*'))->toBe([]);
})->with([
    ['private', 'invalid server private key'],
    ['seed', 'inconsistent server private key'],
    ['public', 'keys do not match'],
    ['sqlite', 'invalid server peer database'],
    ['schema', 'invalid server peer database'],
    ['destination', 'writable server directory'],
    ['legacy', 'legacy .restore files'],
    ['pin', 'IDESK_PUBLIC_KEY'],
    ['mount', 'IDESK_PRIVATE_KEY_FILE'],
    ['root-mount', 'IDESK_PRIVATE_KEY_FILE'],
]);

it('ignores orphan batches and verifies the entire committed batch before the first swap', function () {
    $server = $this->dir.'/server-state';
    $orphan = $server.'/.idesk-restore-'.bin2hex(random_bytes(16));
    mkdir($orphan, 0700);
    file_put_contents($orphan.'/id_ed25519', 'partial');
    ServerRestore::adopt();
    expect(file_get_contents($server.'/id_ed25519'))->toBe($this->privateKey);

    $service = app(BackupService::class);
    $backup = $service->create();
    config(['idesk.private_key_file' => $this->dir.'/unreadable', 'idesk.mounted_public_key' => $this->publicKey]);
    $service->restore($backup['path']);
    $dir = $server.'/.idesk-restore-'.DB::table('pending_server_restores')->sole()->batch;
    file_put_contents($server.'/policy_snapshot.json', 'stale');
    $db = $dir.'/db_v2.sqlite3';
    $bytes = file_get_contents($db);
    config(['idesk.public_key' => 'new-deployment-pin']);
    expect(fn () => ServerRestore::adopt())->toThrow(RuntimeException::class, 'IDESK_PUBLIC_KEY')
        ->and($dir.'/id_ed25519')->toBeFile();
    config(['idesk.public_key' => $this->publicKey]);
    file_put_contents($db, 'partial');
    expect(fn () => ServerRestore::adopt())->toThrow(RuntimeException::class, 'damaged server restore file')
        ->and($dir.'/id_ed25519')->toBeFile()
        ->and($dir.'/id_ed25519.pub')->toBeFile()
        ->and(DB::table('pending_server_restores')->exists())->toBeTrue();

    // Simulate a restart after the first rename. Finish without replaying
    // either the orphan batch or the old SQLite recovery files.
    file_put_contents($db, $bytes);
    rename($dir.'/id_ed25519', $server.'/id_ed25519');
    foreach (['-wal', '-shm', '-journal'] as $suffix) {
        file_put_contents($server.'/db_v2.sqlite3'.$suffix, 'old');
    }
    ServerRestore::adopt();
    ServerRestore::adopt();
    expect(DB::table('pending_server_restores')->exists())->toBeFalse()
        ->and($server.'/policy_snapshot.json')->not->toBeFile()
        ->and(is_dir($dir))->toBeFalse()
        ->and(file_get_contents($server.'/db_v2.sqlite3'))->toBe($bytes)
        ->and(glob($server.'/db_v2.sqlite3-*'))->toBe([]);
});

it('re-keys encrypted values when the archive came from another app key', function () {
    $original = (string) config('app.key');
    $other = 'base64:'.base64_encode(random_bytes(32));

    swapAppKey($other);
    Setting::put('smtp_password', Crypt::encryptString('hunter2'));
    $user = User::create(['username' => 'totp', 'password' => 'x']);
    $user->forceFill(['totp_secret' => 'JBSWY3DPEHPK3PXP'])->save();
    $book = AddressBook::personalFor($user);
    $book->update(['default_password_enc' => Crypt::encryptString('book-default')]);
    $entry = $book->entries()->create(['rustdesk_id' => '123456789', 'password_enc' => Crypt::encryptString('entry-only')]);
    $backup = app(BackupService::class)->create();

    swapAppKey($original);
    $result = app(BackupService::class)->restore($backup['path']);

    expect($result['rekeyed'])->toBeTrue()
        ->and(Crypt::decryptString((string) Setting::get('smtp_password')))->toBe('hunter2')
        ->and(Crypt::decryptString($book->fresh()->default_password_enc))->toBe('book-default')
        ->and(Crypt::decryptString($entry->fresh()->password_enc))->toBe('entry-only')
        ->and(User::find($user->id)->totp_secret)->toBe('JBSWY3DPEHPK3PXP');
});

it('exports rotated credentials under the archive key without modifying the source database', function () {
    $first = (string) config('app.key');
    $second = 'base64:'.base64_encode(random_bytes(32));
    $current = 'base64:'.base64_encode(random_bytes(32));
    $ciphertext = Crypt::encryptString('mail-secret');
    Setting::put('smtp_password', $ciphertext);
    swapAppKey($second);
    Setting::put('backup_ftp_password', Crypt::encryptString('ftp-secret'));
    config(['app.previous_keys' => [$second, $first]]);
    swapAppKey($current);
    $service = app(BackupService::class);
    $backup = $service->create();
    expect(Setting::get('smtp_password'))->toBe($ciphertext)
        ->and($backup['manifest']['files'])->not->toContain('previous_keys');

    config(['app.previous_keys' => []]);
    swapAppKey('base64:'.base64_encode(random_bytes(32)));
    $service->restore($backup['path']);
    expect(Crypt::decryptString(Setting::get('smtp_password')))->toBe('mail-secret')
        ->and(Crypt::decryptString(Setting::get('backup_ftp_password')))->toBe('ftp-secret');
});

it('preflights old mixed-key archives even when the recorded key matches this install', function () {
    $service = app(BackupService::class);
    $old = (string) config('app.key');
    Setting::put('smtp_password', Crypt::encryptString('old-secret'));
    $backup = $service->create();
    $current = 'base64:'.base64_encode(random_bytes(32));
    $archive = new PharData($backup['path']);
    $archive->addFromString('files/app_key', $current);
    unset($archive);
    swapAppKey($current);
    Setting::put('smtp_password', Crypt::encryptString('live-secret'));
    expect(fn () => $service->restore($backup['path']))->toThrow(RuntimeException::class, 'APP_PREVIOUS_KEYS')
        ->and(Crypt::decryptString(Setting::get('smtp_password')))->toBe('live-secret')
        ->and(DB::table('pending_server_restores')->exists())->toBeFalse();

    config(['app.previous_keys' => [$old]]);
    $service->restore($backup['path']);
    config(['app.previous_keys' => []]);
    swapAppKey($current);
    expect(Crypt::decryptString(Setting::get('smtp_password')))->toBe('old-secret');
});

it('rejects unreadable credentials before publishing a backup or replacing live data', function () {
    $service = app(BackupService::class);
    $original = (string) config('app.key');
    $user = User::create(['username' => 'owner', 'password' => 'x']);
    $book = AddressBook::personalFor($user);
    $book->update(['default_password_enc' => Crypt::encryptString('book-default')]);
    $other = 'base64:'.base64_encode(random_bytes(32));
    swapAppKey($other);
    try {
        expect(fn () => $service->create())->toThrow(RuntimeException::class, 'APP_PREVIOUS_KEYS')
            ->and($service->list())->toBeEmpty();
    } finally {
        swapAppKey($original);
    }

    // Simulate a legacy archive made after the operator replaced the source key.
    $backup = $service->create();
    $archive = new PharData($backup['path']);
    $archive->addFromString('files/app_key', $other);
    unset($archive);
    Setting::put('rdgen_url', 'keep-after-rollback');
    expect(fn () => $service->restore($backup['path']))
        ->toThrow(RuntimeException::class, 'APP_PREVIOUS_KEYS')
        ->and(Crypt::decryptString($book->fresh()->default_password_enc))->toBe('book-default')
        ->and(DB::table('pending_server_restores')->exists())->toBeFalse()
        ->and(glob($this->dir.'/server-state/.idesk-restore-*'))->toBe([])
        ->and($this->dir.'/server-state/id_ed25519.restore')->not->toBeFile();
    $this->assertDatabaseHas('settings', ['key' => 'rdgen_url', 'value' => 'keep-after-rollback']);
    // Failed preflight also released the backup lock.
    expect($service->create()['path'])->toBeFile();
});

it('excludes node credentials, invalidates bindings and restores history under a higher pool version', function () {
    config(['idesk.embedded_hbbs' => true, 'idesk.embedded_hbbr' => false, 'idesk.relay_server' => '']);
    app(RelayNodeMigration::class)->migrate();
    $manager = app(RelayNodeManager::class);
    [$node, $token] = $manager->create(['name' => 'B', 'advertise_host' => 'b.example']);
    $node->update(['applied_version' => 1, 'registered_at' => now(), 'last_error' => 'unavailable']);
    $manager->drain($node, true);
    $node->refresh()->update(['capacity_pairs' => 42, 'warn_pct' => 85, 'recover_pct' => 65]);
    Setting::put('relay_runtime_epoch', 'before-backup');
    \App\Services\ServerLink::recordPull('previous-server');
    RelaySession::create(['uuid' => 'before-restore', 'rustdesk_id' => '123', 'relay_node_id' => $node->id]);
    $service = app(BackupService::class);
    $backup = $service->create();
    $tar = new PharData($backup['path']);
    expect($backup['manifest']['tables'])->not->toHaveKey('relay_node_credentials')
        ->and(gzdecode($tar['db/settings.ndjson.gz']->getContent()))->not->toContain('relay_runtime_epoch')
        ->and(isset($tar['db/relay_node_credentials.ndjson.gz']))->toBeFalse()
        ->and(gzdecode($tar['db/relay_nodes.ndjson.gz']->getContent()))->not->toContain($token, hash('sha256', $token));
    $manager->issue($node);
    $version = (int) Setting::get(RelayPool::VERSION);
    $service->restore($backup['path']);
    expect(RelayNodeCredential::count())->toBe(0)
        ->and((int) Setting::get(RelayPool::VERSION))->toBeGreaterThan($version)
        ->and($node->refresh()->applied_version)->toBeNull()
        ->and($node->draining)->toBeTrue()->and($node->capacity_pairs)->toBe(42)
        ->and($node->warn_pct)->toBe(85)->and($node->recover_pct)->toBe(65)
        ->and(Setting::get('relay_runtime_epoch'))->not->toBeNull()->not->toBe('before-backup')
        ->and(\App\Services\ServerLink::status()['last_pull_at'])->toBeNull()
        ->and($node->registered_at)->toBeNull()->and($node->last_error)->toBeNull()
        ->and(RelaySession::sole()->relayNode->node_uid)->toBe($node->node_uid);
});

it('respects a deliberately empty archived pool instead of reviving frozen settings', function () {
    config(['idesk.embedded_hbbs' => true, 'idesk.embedded_hbbr' => false]);
    Setting::put('relay_server', 'old.example');
    app(RelayNodeMigration::class)->migrate();
    RelayNode::query()->forceDelete();
    $service = app(BackupService::class);
    $backup = $service->create();
    app(RelayNodeManager::class)->create(['name' => 'C', 'advertise_host' => 'c.example']);
    $service->restore($backup['path']);
    expect(RelayNode::withTrashed()->count())->toBe(0)->and(RelayNodeCredential::count())->toBe(0);
});

it('imports a legacy archive and stages its server identity in the configured directory', function () {
    $service = app(BackupService::class);
    config(['idesk.embedded_hbbr' => false]);
    Setting::put('relay_server', 'old.example:31117');
    Setting::put('rdgen_url', 'original');
    $backup = $service->create();

    // Recreate the format 1 layout produced before the rename.
    $pkg = $this->dir.'/legacy';
    (new PharData($backup['path']))->extractTo($pkg);
    rename($pkg.'/files/idesk-server', $pkg.'/files/rustdesk');
    $manifest = $backup['manifest'];
    $manifest['app'] = 'cortendesk';
    unset($manifest['tables']['relay_nodes']);
    unlink($pkg.'/db/relay_nodes.ndjson.gz');
    $manifest['files'] = str_replace('idesk-server/', 'rustdesk/', $manifest['files']);
    file_put_contents($pkg.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    $name = 'cortendesk-backup-20260101-123456.tar';
    $archive = $this->dir.'/'.$name;
    (new PharData($archive))->buildFromDirectory($pkg);
    $service->delete($backup['name']);

    Setting::put('rdgen_url', 'changed');
    $current = sodium_crypto_sign_keypair();
    $currentKey = base64_encode(sodium_crypto_sign_secretkey($current));
    $currentPublic = base64_encode(sodium_crypto_sign_publickey($current));
    file_put_contents($this->dir.'/server-state/id_ed25519', $currentKey);
    file_put_contents($this->dir.'/server-state/id_ed25519.pub', $currentPublic);
    config(['idesk.public_key' => $currentPublic, 'idesk.public_key_derived' => true]);
    expect($service->import($archive, $name))->toBe($name)
        ->and($service->list()[0]['manifest']['app'])->toBe('cortendesk')
        ->and(Artisan::call('idesk:restore', ['backup' => $name, '--force' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('0 active API tokens')
        ->and(ConsoleAudit::where('action', 'backup.restore')->sole()->summary)->toContain('0 active API tokens')
        ->and(RelayNode::sole()->endpoint())->toBe('old.example:31117')
        ->and(Setting::get('rdgen_url'))->toBe('original')
        ->and(file_get_contents($this->dir.'/server-state/id_ed25519'))->toBe($currentKey)
        ->and(Artisan::call('idesk:apply-server-restore'))->toBe(0)
        ->and(file_get_contents($this->dir.'/server-state/id_ed25519'))->toBe($this->privateKey)
        ->and(file_get_contents($this->dir.'/server-state/id_ed25519.pub'))->toBe($this->publicKey)
        ->and(DB::table('pending_server_restores')->exists())->toBeFalse();
});

it('allows an immediate retry after the backup directory check fails on create or restore', function () {
    $service = app(BackupService::class);
    $directory = config('idesk.backups_path');
    // A file in the way fails even under a privileged test runner.
    $blocked = $this->dir.'/blocked';
    file_put_contents($blocked, 'occupied');
    Setting::put('rdgen_url', 'original');

    config(['idesk.backups_path' => $blocked]);
    expect(fn () => $service->create())->toThrow(RuntimeException::class, 'Cannot create the backup directory');
    config(['idesk.backups_path' => $directory]);
    $backup = $service->create();

    Setting::put('rdgen_url', 'changed');
    config(['idesk.backups_path' => $blocked]);
    expect(fn () => $service->restore($backup['path']))->toThrow(RuntimeException::class, 'Cannot create the backup directory')
        ->and(Setting::get('rdgen_url'))->toBe('changed');
    config(['idesk.backups_path' => $directory]);
    $service->restore($backup['path']);
    expect(Setting::get('rdgen_url'))->toBe('original');
});

it('keeps the old backup and restore commands and honours their existing lock', function () {
    $service = app(BackupService::class);
    $lock = Cache::lock('cortendesk:backup', 60);
    expect($lock->get())->toBeTrue();
    try {
        expect(fn () => $service->create())->toThrow(RuntimeException::class, 'Another backup or restore')
            ->and(fn () => $service->restore('unused.tar'))->toThrow(RuntimeException::class, 'Another backup or restore');
    } finally {
        $lock->release();
    }
    Setting::put('rdgen_url', 'original');
    expect(Artisan::call('cortendesk:backup --no-copy'))->toBe(0);
    $name = $service->list()[0]['name'];
    Setting::put('rdgen_url', 'changed');
    expect($name)->toStartWith('idesk-backup-')
        ->and(Artisan::call('cortendesk:restore', ['backup' => $name, '--force' => true]))->toBe(0)
        ->and(Setting::get('rdgen_url'))->toBe('original');
});

it('rejects mismatched server paths and incomplete table dumps without replacing live data', function (string $problem, string $error) {
    $service = app(BackupService::class);
    Setting::put('rdgen_url', 'original');
    $backup = $service->create();
    $manifest = $backup['manifest'];
    if ($problem === 'layout') {
        $manifest['app'] = 'cortendesk';
    } else {
        $manifest['tables']['settings']++;
    }
    $archive = new PharData($backup['path']);
    $archive->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    unset($archive);

    Setting::put('rdgen_url', 'keep-this');
    expect(fn () => $service->restore($backup['path']))->toThrow(RuntimeException::class, $error)
        ->and(Setting::get('rdgen_url'))->toBe('keep-this')
        ->and($this->dir.'/server-state/id_ed25519.restore')->not->toBeFile();
})->with([
    ['layout', 'invalid or missing file'],
    ['count', 'row count does not match'],
]);

it('rejects unknown, malformed and incomplete manifests before changing data', function (string $app, mixed $format, string $error) {
    Setting::put('rdgen_url', 'untouched');
    $path = $this->dir.'/incoming.tar';
    $archive = new PharData($path);
    $archive->addFromString('manifest.json', json_encode(compact('app', 'format'), JSON_THROW_ON_ERROR));
    unset($archive);

    expect(fn () => app(BackupService::class)->restore($path))->toThrow(RuntimeException::class, $error)
        ->and(Setting::get('rdgen_url'))->toBe('untouched');
})->with([
    ['other', 1, 'not a supported iDesk backup'],
    ['idesk', '1foo', 'a format this version cannot read'],
    ['cortendesk', 2, 'a format this version cannot read'],
    ['idesk', 1, 'missing required data'],
]);

it('refuses a file that is not a backup and leaves the data alone', function () {
    Setting::put('rdgen_url', 'untouched');
    file_put_contents($junk = $this->dir.'/junk.tar', 'this is not a tar');

    expect(fn () => app(BackupService::class)->restore($junk))
        ->toThrow(RuntimeException::class, 'not a supported iDesk backup')
        ->and(Setting::get('rdgen_url'))->toBe('untouched');
});

it('orders and prunes both brands by timestamp while ignoring unrelated files', function () {
    $service = app(BackupService::class);
    $dir = $service->directory();
    $newest = 'cortendesk-backup-20260103-000000.tar';
    $middle = 'idesk-backup-20260102-000000-upload.tar';
    $oldest = 'idesk-backup-20260101-000000.tar';
    $unrelated = 'other-backup-20260103-000000.tar';
    foreach ([$oldest, $newest, $middle, $unrelated] as $name) {
        touch($dir.'/'.$name);
    }

    expect(array_column($service->list(), 'name'))->toBe([$newest, $middle, $oldest])
        ->and(BackupService::createdAtFromName($newest)?->format('Ymd'))->toBe('20260103')
        ->and(BackupService::createdAtFromName($middle)?->format('Ymd'))->toBe('20260102')
        ->and(BackupService::createdAtFromName($unrelated))->toBeNull()
        ->and(BackupService::createdAtFromName("../{$middle}"))->toBeNull()
        ->and(BackupService::createdAtFromName($middle."\n"))->toBeNull()
        ->and(BackupService::createdAtFromName($newest.'.bak'))->toBeNull();

    $deleted = $service->applyRetention(['daily' => 2, 'weekly' => 0, 'monthly' => 0]);

    expect($deleted)->toBe([$oldest])
        ->and($dir.'/'.$oldest)->not->toBeFile()
        ->and($dir.'/'.$newest)->toBeFile()
        ->and($dir.'/'.$unrelated)->toBeFile()
        ->and($service->list())->toHaveCount(2);
});

it('owes a scheduled backup once a day, by the calendar', function () {
    $now = Carbon::parse('2026-10-14 03:30');

    expect(BackupService::due(null, $now))->toBeTrue()
        ->and(BackupService::due(Carbon::parse('2026-10-13 03:30'), $now))->toBeTrue()
        ->and(BackupService::due(Carbon::parse('2026-10-13 23:59'), $now))->toBeTrue()
        ->and(BackupService::due(Carbon::parse('2026-10-14 01:00'), $now))->toBeFalse();
});

it('keeps the daily, weekly and monthly tiers at once', function () {
    // 100 daily backups ending Monday 2026-10-12.
    $entries = [];
    for ($i = 0; $i < 100; $i++) {
        $at = Carbon::parse('2026-10-12 03:30')->subDays($i);
        $entries[] = ['name' => 'cortendesk-backup-'.$at->format('Ymd-His').'.tar', 'created_at' => $at];
    }
    $name = fn (string $day) => 'cortendesk-backup-'.Carbon::parse($day)->format('Ymd').'-033000.tar';

    $delete = BackupService::prunable($entries, ['daily' => 7, 'weekly' => 8, 'monthly' => 6]);
    $kept = array_values(array_diff(array_column($entries, 'name'), $delete));

    // the newest seven
    foreach (['2026-10-12', '2026-10-11', '2026-10-10', '2026-10-09', '2026-10-08', '2026-10-07', '2026-10-06'] as $d) {
        expect($kept)->toContain($name($d));
    }
    expect($delete)->toContain($name('2026-10-04'));
    // the Monday of each of the last eight ISO weeks, and not the ninth
    foreach (['2026-10-05', '2026-09-28', '2026-09-21', '2026-09-14', '2026-09-07', '2026-08-31', '2026-08-24'] as $d) {
        expect($kept)->toContain($name($d));
    }
    expect($delete)->toContain($name('2026-08-17'))->and($delete)->toContain($name('2026-08-25'));
    // the first backup of each month in range (the run starts 2026-07-05)
    foreach (['2026-10-01', '2026-09-01', '2026-08-01', '2026-07-05'] as $d) {
        expect($kept)->toContain($name($d));
    }
    expect($delete)->toContain($name('2026-07-06'));
    expect($kept)->toHaveCount(7 + 7 + 4)
        ->and($delete)->toBe(array_values(array_filter(array_column(array_reverse($entries), 'name'), fn ($n) => ! in_array($n, $kept, true))));

    // a tier at 0 is off; all at 0 keeps everything
    expect(BackupService::prunable($entries, ['daily' => 0, 'weekly' => 0, 'monthly' => 1]))->toHaveCount(99)
        ->and(BackupService::prunable($entries, ['daily' => 0, 'weekly' => 0, 'monthly' => 0]))->toBe([]);
});

it('runs on schedule only when enabled and due', function () {
    $service = app(BackupService::class);

    Setting::put('backup_enabled', '0');
    Artisan::call('idesk:backup --scheduled');
    expect($service->list())->toBeEmpty()
        ->and(Artisan::output())->toContain('off');

    Setting::put('backup_enabled', '1');
    Artisan::call('idesk:backup --scheduled');
    expect($service->list())->toHaveCount(1)
        ->and(Setting::get('backup_last_scheduled_at'))->not->toBeNull();

    Artisan::call('idesk:backup --scheduled');
    expect($service->list())->toHaveCount(1)
        ->and(Artisan::output())->toContain('Not due');

    $last = json_decode((string) Setting::get('backup_last_result'), true);
    expect($last['ok'])->toBeTrue()->and($last['trigger'])->toBe('scheduled');
});

it('applies retention after a scheduled run', function () {
    $dir = app(BackupService::class)->directory();
    foreach (['20260101-000000', '20260102-000000', '20260103-000000'] as $ts) {
        touch("{$dir}/cortendesk-backup-{$ts}.tar");
    }
    Setting::put('backup_keep_daily', '2');
    Setting::put('backup_keep_weekly', '0');
    Setting::put('backup_keep_monthly', '0');

    Artisan::call('idesk:backup');

    $names = array_column(app(BackupService::class)->list(), 'name');
    expect($names)->toHaveCount(2)
        ->and($names)->not->toContain('cortendesk-backup-20260101-000000.tar')
        ->and($names)->not->toContain('cortendesk-backup-20260102-000000.tar');
});

it('uploads new archives to S3 and deletes only locally pruned or explicitly removed copies', function () {
    Http::fake(function (Request $request) {
        if ($request->method() === 'GET') {
            return Http::response('<?xml version="1.0"?><ListBucketResult><IsTruncated>false</IsTruncated>'
                .'<Contents><Key>cd/cortendesk-backup-20200101-000000.tar</Key><Size>0</Size></Contents>'
                .'<Contents><Key>cd/cortendesk-backup-20200102-000000.tar</Key></Contents>'
                .'<Contents><Key>cd/cortendesk-backup-20200103-000000.tar</Key><Size>0</Size></Contents>'
                .'<Contents><Key>cd/idesk-backup-20200104-000000.tar</Key></Contents>'
                .'<Contents><Key>cd/unrelated-backup-20200105-000000.tar</Key></Contents>'
                .'<Contents><Key>cd/idesk-backup-20200106-000000.tar.bak</Key></Contents>'
                .'<Contents><Key>cd/other/not-ours.tar</Key></Contents>'
                .'</ListBucketResult>', 200);
        }

        return Http::response('', 200);
    });

    // Locally: 0102 still kept, 0101 pruned by retention (daily 2 with the new
    // one), 0103 was explicitly removed, 0104 has no local deletion record.
    $dir = app(BackupService::class)->directory();
    touch("{$dir}/cortendesk-backup-20200101-000000.tar");
    touch("{$dir}/cortendesk-backup-20200102-000000.tar");

    Setting::put('backup_target', 's3');
    Setting::put('backup_s3_bucket', 'cd-backups');
    Setting::put('backup_s3_region', 'eu-west-1');
    Setting::put('backup_s3_prefix', 'cd');
    Setting::put('backup_s3_access_key', 'AKIAEXAMPLE');
    Setting::put('backup_s3_secret_key', Crypt::encryptString('s3cr3t'));
    Setting::put('backup_keep_daily', '2');
    Setting::put('backup_keep_weekly', '0');
    Setting::put('backup_keep_monthly', '0');

    $manual = 'cortendesk-backup-20200103-000000.tar';
    touch($dir.'/'.$manual);
    app(BackupService::class)->delete($manual, BackupService::target());
    $code = Artisan::call('idesk:backup');

    expect($code)->toBe(0)->and(Artisan::output())->toContain('to S3 bucket cd-backups/cd');

    Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
        && str_starts_with($r->url(), 'https://cd-backups.s3.eu-west-1.amazonaws.com/cd/idesk-backup-')
        && ! str_contains($r->url(), '2020010')
        && str_starts_with($r->header('Authorization')[0] ?? '', 'AWS4-HMAC-SHA256 Credential=AKIAEXAMPLE/')
        && str_contains($r->header('Authorization')[0] ?? '', 'SignedHeaders=host;if-none-match;x-amz-content-sha256;x-amz-date;x-amz-meta-idesk-sha256')
        && ($r->header('x-amz-content-sha256')[0] ?? '') !== ''
        && $r->header('x-amz-content-sha256') === $r->header('x-amz-meta-idesk-sha256'));
    // Already there, not uploaded again.
    Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT' && str_contains($r->url(), '20200102'));

    // Only archive names at the root of the configured prefix are managed.
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE'
        && str_ends_with($r->url(), '/cd/cortendesk-backup-20200101-000000.tar'));
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE'
        && str_ends_with($r->url(), '/cd/cortendesk-backup-20200103-000000.tar'));
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE'
        && str_ends_with($r->url(), '/cd/idesk-backup-20200104-000000.tar'));
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE'
        && (str_contains($r->url(), 'unrelated-backup') || str_ends_with($r->url(), '.bak')));
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE'
        && str_ends_with($r->url(), '/cd/cortendesk-backup-20200102-000000.tar'));
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), 'not-ours'));
});

it('lists a literal bracketed directory and leaves remote history alone after an empty remount', function () {
    $history = 'idesk-backup-20201012-000000.tar';
    Http::fake(function (Request $request) use ($history) {
        return Http::response($request->method() === 'GET'
            ? "<ListBucketResult><Contents><Key>{$history}</Key></Contents></ListBucketResult>"
            : '', 200);
    });
    config(['idesk.backups_path' => $this->dir.'/backups[1]']);
    $service = app(BackupService::class);
    $target = new S3Target('cd-backups', 'us-east-1', 'ak', 'sk');
    $dir = $service->directory();
    touch($dir.'/'.$history);
    expect(array_column($service->list(), 'name'))->toBe([$history]);
    $service->delete($history, $target);
    rename($dir, $dir.'.offline');

    expect($service->syncRemote($target)['deleted'])->toBe([]);
    $backup = $service->create();
    expect($service->syncRemote($target, $backup['name']))->toBe(['uploaded' => [$backup['name']], 'deleted' => []]);
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
});

it('stops before retention and mirroring if the new backup is missing or the directory cannot be listed', function () {
    Http::fake();
    $service = app(BackupService::class);
    $dir = $service->directory();
    $old = 'idesk-backup-20201012-000000.tar';
    $new = 'idesk-backup-20201013-000000.tar';
    touch($dir.'/'.$old);
    touch($dir.'/idesk-backup-20201011-000000.tar');
    $target = new S3Target('cd-backups', 'us-east-1', 'ak', 'sk');
    expect(fn () => $service->applyRetention(['daily' => 1, 'weekly' => 0, 'monthly' => 0], $target, $new))
        ->toThrow(RuntimeException::class, 'missing from the local listing')
        ->and($service->list())->toHaveCount(2);
    expect(fn () => $service->syncRemote($target, $new))->toThrow(RuntimeException::class, 'missing from the local listing');

    $unavailable = new class extends BackupService
    {
        public function directory(): string
        {
            return (string) config('idesk.backups_path').'/unmounted';
        }
    };
    expect(fn () => $unavailable->syncRemote($target))->toThrow(RuntimeException::class, 'Cannot list');
    Http::assertNothingSent();
});

it('keeps a removal queued when the local scan predates a manual deletion', function () {
    $name = 'idesk-backup-20201012-000000.tar';
    $service = app(BackupService::class);
    $target = new S3Target('cd-backups', 'us-east-1', 'ak', 'sk');
    $path = $service->directory().'/'.$name;
    touch($path);
    Http::fake(function (Request $request) use ($name, $service, $target, $path) {
        if ($request->method() === 'GET') {
            if (is_file($path)) {
                $service->delete($name, $target);
            }

            return Http::response("<ListBucketResult><Contents><Key>{$name}</Key><Size>0</Size></Contents></ListBucketResult>");
        }

        return Http::response('', 200);
    });

    expect($service->syncRemote($target)['deleted'])->toBe([])
        ->and($service->syncRemote($target)['deleted'])->toBe([$name]);
});

it('stops a stale scan if the missing archive has no matching deletion record or was just created', function (string $scenario) {
    $name = 'idesk-backup-20201012-000000.tar';
    $service = app(BackupService::class);
    $target = new S3Target('cd-backups', 'us-east-1', 'ak', 'sk');
    $path = $service->directory().'/'.$name;
    touch($path);
    Http::fake(function (Request $request) use ($scenario, $name, $service, $target, $path) {
        if ($request->method() === 'GET') {
            if ($scenario === 'missing') {
                unlink($path);
            } else {
                if ($scenario === 'changed') {
                    file_put_contents($path, 'changed');
                    clearstatcache(true, $path);
                }
                $service->delete($name, $target);
            }
        }

        return Http::response("<ListBucketResult><Contents><Key>{$name}</Key></Contents></ListBucketResult>");
    });

    $created = $scenario === 'new' ? $name : null;
    expect(fn () => $service->syncRemote($target, $created))->toThrow(RuntimeException::class, 'Cannot inspect');
    Http::assertSentCount(1);
})->with(['missing', 'changed', 'new']);

it('keeps a queued copy until its remote size is both known and equal', function () {
    $name = 'idesk-backup-20201012-000000.tar';
    $listing = fn (string $size) => "<ListBucketResult><Contents><Key>{$name}</Key>{$size}</Contents></ListBucketResult>";
    Http::fakeSequence()
        ->push($listing(''))->push($listing('<Size>invalid</Size>'))
        ->push($listing('<Size>12</Size>'))->push($listing('<Size>0</Size>'))->push('', 204);
    $service = app(BackupService::class);
    $target = new S3Target('cd-backups', 'us-east-1', 'ak', 'sk');
    touch($service->directory().'/'.$name);
    $service->delete($name, $target);

    expect(fn () => $service->syncRemote($target))->toThrow(RemoteSizeUnknown::class)
        ->and(fn () => $service->syncRemote($target))->toThrow(RemoteSizeUnknown::class)
        ->and(fn () => $service->deleteRemote($target, $name))->toThrow(RuntimeException::class, 'Cannot verify');
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
    expect($service->syncRemote($target)['deleted'])->toBe([$name]);
});

it('keeps unknown copies without blocking other verified removals', function () {
    $service = app(BackupService::class);
    $target = new S3Target('cd-backups', 'us-east-1', 'ak', 'sk');
    $unknown = 'idesk-backup-20201012-000000.tar';
    $known = 'idesk-backup-20201013-000000.tar';
    foreach ([$unknown, $known] as $name) {
        touch($service->directory().'/'.$name);
        $service->delete($name, $target);
    }
    Http::fakeSequence()
        ->push("<ListBucketResult><Contents><Key>{$unknown}</Key></Contents><Contents><Key>{$known}</Key><Size>0</Size></Contents></ListBucketResult>")
        ->push('', 204);
    expect(fn () => $service->syncRemote($target))->toThrow(RemoteSizeUnknown::class);
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/'.$known));
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/'.$unknown));
});

it('reports a skipped automatic removal after uploading the new backup', function () {
    backupAdmin();
    $name = 'idesk-backup-20201012-000000.tar';
    $service = app(BackupService::class);
    Setting::put('backup_target', 's3');
    Setting::put('backup_s3_bucket', 'cd-backups');
    Setting::put('backup_s3_access_key', 'ak');
    Setting::put('backup_s3_secret_key', Crypt::encryptString('sk'));
    touch($service->directory().'/'.$name);
    $service->delete($name, BackupService::target());
    Http::fakeSequence()
        ->push("<ListBucketResult><Contents><Key>{$name}</Key></Contents></ListBucketResult>")
        ->push('', 200);

    Livewire::test(BackupManager::class)->call('backupNow')
        ->assertSet('notice.text', __('backups.size_unknown'))
        ->assertSee(__('backups.size_unknown'));
    Http::assertSent(fn (Request $r) => $r->method() === 'PUT');
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
});

it('retries a failed deletion only for the same directory, installation and destination', function () {
    $name = 'cortendesk-backup-20201012-000000.tar';
    $listing = "<ListBucketResult><Contents><Key>{$name}</Key><Size>0</Size></Contents></ListBucketResult>";
    Http::fakeSequence()
        ->push($listing)->push('failed', 503)
        ->push($listing)->push($listing)->push($listing)
        ->push($listing)->push('', 200)->push($listing);
    $service = app(BackupService::class);
    $target = new S3Target('cd-backups', 'us-east-1', 'ak', 'sk');
    $dir = $service->directory();
    touch($dir.'/'.$name);
    $service->delete($name, $target);
    expect(fn () => $service->deleteRemote($target, $name))->toThrow(RuntimeException::class);
    expect($service->syncRemote(new S3Target('cd-backups', 'us-east-1', 'ak', 'sk', 'https://other.invalid'))['deleted'])->toBe([]);
    $original = config('app.key');
    config(['app.key' => 'another-installation']);
    expect($service->syncRemote($target)['deleted'])->toBe([]);
    config(['app.key' => $original, 'idesk.backups_path' => $dir.'.new']);
    rename($dir, $dir.'.new');
    expect($service->syncRemote($target)['deleted'])->toBe([]);
    rename($dir.'.new', $dir);
    config(['idesk.backups_path' => $dir]);
    expect($service->syncRemote($target)['deleted'])->toBe([$name])
        ->and($service->syncRemote($target)['deleted'])->toBe([]);
});

it('retries an interrupted transfer only for the same destination, archive and short copy', function () {
    $service = app(BackupService::class);
    $dir = $service->directory();
    file_put_contents("{$dir}/cortendesk-backup-20200101-000000.tar", str_repeat('x', 100));
    file_put_contents("{$dir}/cortendesk-backup-20200103-000000.tar", str_repeat('x', 100));
    $archive = $service->create();
    $name = $archive['name'];
    $listing = '<ListBucketResult>'
        .'<Contents><Key>cortendesk-backup-20200101-000000.tar</Key><Size>100</Size></Contents>'
        .'<Contents><Key>cortendesk-backup-20200103-000000.tar</Key></Contents>';
    $partial = $listing."<Contents><Key>{$name}</Key><Size>37</Size><ETag>\"partial\"</ETag></Contents></ListBucketResult>";
    Http::fakeSequence()
        ->push($listing.'</ListBucketResult>')->push('interrupted', 503)
        ->push($partial)->push($partial)
        ->push('', 200, ['Content-Length' => '37', 'ETag' => '"partial"', 'x-amz-meta-idesk-sha256' => hash_file('sha256', $archive['path'])])
        ->push('', 200)
        ->push($partial);
    $target = new S3Target('cd-backups', 'us-east-1', 'ak', 'sk');
    expect(fn () => $service->syncRemote($target))->toThrow(RuntimeException::class, '503');
    Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->hasHeader('If-None-Match', '*'));
    expect(fn () => $service->syncRemote(new S3Target('other', 'us-east-1', 'ak', 'sk')))
        ->toThrow(RuntimeException::class, 'Off-site conflict');
    expect($service->syncRemote($target))->toBe(['uploaded' => [$name], 'deleted' => []]);
    Http::assertSent(fn (Request $r) => $r->method() === 'HEAD' && $r->hasHeader('If-Match', '"partial"'));
    Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->hasHeader('If-Match', '"partial"'));
    // A successful retry consumes the receipt. A later collision stays intact.
    expect(fn () => $service->syncRemote($target))->toThrow(RuntimeException::class, 'Off-site conflict');
    Http::assertSentCount(7);
});

it('preserves a short object of unproven origin even with a local transfer receipt', function (string $failure) {
    $service = app(BackupService::class);
    $archive = $service->create();
    $name = $archive['name'];
    $headers = ['Content-Length' => '37', 'ETag' => '"partial"', 'x-amz-meta-idesk-sha256' => hash_file('sha256', $archive['path'])];
    if ($failure === 'missing') {
        unset($headers['x-amz-meta-idesk-sha256']);
    } elseif ($failure === 'different') {
        $headers['x-amz-meta-idesk-sha256'] = hash('sha256', 'different source');
    } elseif ($failure === 'size') {
        $headers['Content-Length'] = '38';
    } elseif ($failure === 'version') {
        $headers['ETag'] = '"different"';
    }
    Http::fakeSequence()
        ->push('<ListBucketResult/>')->push('interrupted', 503)
        ->push("<ListBucketResult><Contents><Key>{$name}</Key><Size>37</Size><ETag>\"partial\"</ETag></Contents></ListBucketResult>")
        ->push('', $failure === 'denied' ? 403 : 200, $headers);
    $target = new S3Target('cd-backups', 'us-east-1', 'ak', 'sk');
    expect(fn () => $service->syncRemote($target))->toThrow(RuntimeException::class, '503');
    expect(fn () => $service->syncRemote($target))->toThrow(RemoteConflict::class, 'Off-site conflict');
    Http::assertSentCount(4);
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' || ($r->method() === 'PUT' && $r->hasHeader('If-Match')));
})->with(['missing', 'different', 'size', 'version', 'denied']);

it('refuses an FTP retry over any pre-existing final name before connecting', function () {
    $target = new FtpTarget('backup.invalid', 21, 'test', '', '');
    expect(fn () => $target->put($this->dir.'/archive.tar', 'idesk-backup-20260101-000000.tar', 37))
        ->toThrow(RemoteConflict::class, 'Cannot verify the FTP source');
});

it('preserves a good remote archive after local truncation and continues copying new backups', function () {
    backupAdmin();
    $service = app(BackupService::class);
    $backup = $service->create();
    $name = $backup['name'];
    file_put_contents($backup['path'], 'truncated');
    Http::fakeSequence()
        ->push("<ListBucketResult><Contents><Key>{$name}</Key><Size>{$backup['size']}</Size></Contents></ListBucketResult>")
        ->push('', 200);
    Setting::put('backup_target', 's3');
    Setting::put('backup_s3_bucket', 'cd-backups');
    Setting::put('backup_s3_access_key', 'ak');
    Setting::put('backup_s3_secret_key', Crypt::encryptString('sk'));
    Livewire::test(BackupManager::class)->call('backupNow')
        ->assertSet('notice.text', __('backups.copy_conflict'))
        ->assertSee(__('backups.copy_conflict'));
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' || str_ends_with($r->url(), '/'.$name));
    Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->hasHeader('If-None-Match', '*'));
    expect(file_get_contents($backup['path']))->toBe('truncated');
});

it('never replaces a short remote archive after local data changed during a failed copy', function () {
    $service = app(BackupService::class);
    $backup = $service->create();
    $name = $backup['name'];
    Http::fakeSequence()
        ->push('<ListBucketResult/>')->push('interrupted', 503)
        ->push("<ListBucketResult><Contents><Key>{$name}</Key><Size>10</Size><ETag>\"partial\"</ETag></Contents></ListBucketResult>");
    $target = new S3Target('cd-backups', 'us-east-1', 'ak', 'sk');
    expect(fn () => $service->syncRemote($target))->toThrow(RuntimeException::class, '503');
    file_put_contents($backup['path'], 'unexpected content', FILE_APPEND);
    expect(fn () => $service->syncRemote($target))->toThrow(RuntimeException::class, 'Off-site conflict');
    Http::assertSentCount(3);
});

it('leaves a newer S3 object alone if the destination changes after listing', function () {
    $service = app(BackupService::class);
    $backup = $service->create();
    $name = $backup['name'];
    Http::fakeSequence()
        ->push('<ListBucketResult/>')->push('', 412)
        ->push("<ListBucketResult><Contents><Key>{$name}</Key><Size>10</Size><ETag>\"other\"</ETag></Contents></ListBucketResult>");
    $target = new S3Target('cd-backups', 'us-east-1', 'ak', 'sk');
    expect(fn () => $service->syncRemote($target))->toThrow(RuntimeException::class, 'Off-site conflict');
    expect(fn () => $service->syncRemote($target))->toThrow(RuntimeException::class, 'Off-site conflict');
    Http::assertSentCount(3);
});

it('leaves the off-site target alone while another run is copying to it', function () {
    Http::fake(['*' => Http::response('<ListBucketResult><IsTruncated>false</IsTruncated></ListBucketResult>', 200)]);
    // Another process holding the lock file; a separate open file
    // description conflicts with flock the same way.
    $lock = fopen(storage_path('framework/backup-copy.lock'), 'c');
    expect(flock($lock, LOCK_EX | LOCK_NB))->toBeTrue();

    try {
        expect(fn () => app(BackupService::class)->syncRemote(new S3Target('cd-backups', 'us-east-1', 'ak', 'sk')))
            ->toThrow(RuntimeException::class, 'Another run is copying');
        Http::assertNothingSent();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    expect(app(BackupService::class)->syncRemote(new S3Target('cd-backups', 'us-east-1', 'ak', 'sk')))
        ->toBe(['uploaded' => [], 'deleted' => []]);
});

it('leaves a busy upload intact and retries failed manual removal on the next sync', function () {
    backupAdmin();
    Setting::put('backup_target', 's3');
    Setting::put('backup_s3_bucket', 'cd-backups');
    Setting::put('backup_s3_access_key', 'ak');
    Setting::put('backup_s3_secret_key', Crypt::encryptString('sk'));
    $service = app(BackupService::class);
    $name = 'idesk-backup-20201012-000000.tar';
    $path = $service->directory().'/'.$name;
    touch($path);
    $listing = "<ListBucketResult><Contents><Key>{$name}</Key><Size>0</Size></Contents></ListBucketResult>";
    Http::fakeSequence()->push($listing)->push('failed', 503)->push($listing)->push('', 204);

    $lock = fopen(storage_path('framework/backup-copy.lock'), 'c');
    expect(flock($lock, LOCK_EX | LOCK_NB))->toBeTrue();
    try {
        Livewire::test(BackupManager::class)->call('delete', $name)
            ->assertSet('notice.tone', 'danger')
            ->assertSet('notice.text', __('messages.backup_copy_busy'));
        expect($path)->toBeFile();
        Http::assertNothingSent();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    Livewire::test(BackupManager::class)->call('delete', $name)->assertSet('notice.tone', 'warning');
    expect($path)->not->toBeFile()
        ->and($service->syncRemote(BackupService::target())['deleted'])->toBe([$name]);
});

it('removes the off-site copy when a backup is deleted on the tab', function () {
    backupAdmin();
    Http::fake(function (Request $request) {
        if ($request->method() === 'GET') {
            return Http::response('<?xml version="1.0"?><ListBucketResult><IsTruncated>false</IsTruncated>'
                .'<Contents><Key>cortendesk-backup-20200102-000000.tar</Key></Contents></ListBucketResult>', 200);
        }

        return Http::response('', 200);
    });
    Setting::put('backup_target', 's3');
    Setting::put('backup_s3_bucket', 'cd-backups');
    Setting::put('backup_s3_access_key', 'AKIAEXAMPLE');
    Setting::put('backup_s3_secret_key', Crypt::encryptString('s3cr3t'));
    $dir = app(BackupService::class)->directory();
    touch("{$dir}/cortendesk-backup-20200102-000000.tar");
    touch("{$dir}/cortendesk-backup-20200105-000000.tar");

    Livewire::test(BackupManager::class)
        ->call('delete', 'cortendesk-backup-20200102-000000.tar')
        ->assertSet('notice.tone', 'info');
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/cortendesk-backup-20200102-000000.tar'));

    // Not at the target: nothing to delete there, no error.
    Livewire::test(BackupManager::class)
        ->call('delete', 'cortendesk-backup-20200105-000000.tar')
        ->assertSet('notice.tone', 'info');
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '20200105'));
    expect(app(BackupService::class)->list())->toBeEmpty();
});

it('keeps the local copy and reports when the off-site copy fails', function () {
    Http::fake(['*' => Http::response('<Error><Code>AccessDenied</Code><Message>nope</Message></Error>', 403)]);

    Setting::put('backup_target', 's3');
    Setting::put('backup_s3_bucket', 'cd-backups');
    Setting::put('backup_s3_access_key', 'AKIAEXAMPLE');
    Setting::put('backup_s3_secret_key', Crypt::encryptString('s3cr3t'));

    $code = Artisan::call('idesk:backup');

    expect($code)->not->toBe(0)
        ->and(app(BackupService::class)->list())->toHaveCount(1);
    $last = json_decode((string) Setting::get('backup_last_result'), true);
    expect($last['ok'])->toBeFalse()
        ->and($last['message'])->toContain('Off-site copy failed')->not->toContain('AccessDenied', 'nope')
        ->and(Artisan::output())->not->toContain('AccessDenied', 'nope');
});

it('signs path-style requests against a custom endpoint', function () {
    Http::fake(['*' => Http::response('', 200)]);
    file_put_contents($file = $this->dir.'/x.tar', 'x');

    (new S3Target('bucket', 'us-east-1', 'ak', 'sk', 'http://minio.local:9000', 'p', true))->put($file, 'cortendesk-backup-20260101-000000.tar');

    Http::assertSent(fn (Request $r) => $r->url() === 'http://minio.local:9000/bucket/p/cortendesk-backup-20260101-000000.tar');
});

function s3ProbeHeaders(): array
{
    $body = 'iDesk S3 probe';

    return ['Content-Length' => (string) strlen($body), 'ETag' => '"probe"', 'x-amz-meta-idesk-sha256' => hash('sha256', $body)];
}

it('checks conditional writes and cleans up only the generated S3 object', function () {
    Http::fakeSequence()
        ->push('<ListBucketResult><Contents><Key>daily/idesk-backup-20201012-000000.tar</Key></Contents></ListBucketResult>')
        ->push('', 200, ['ETag' => '"probe"'])
        ->push('', 200, s3ProbeHeaders())->push('', 412)->push('', 204);
    $target = new S3Target('cd-backups', 'us-east-1', 'ak', 'sk', 'https://s3.example', 'daily', true);
    expect($target->test())->toBe(__('backups.s3_probe_ok', ['target' => $target->label()]));

    $calls = Http::recorded()->map(fn ($pair) => $pair[0]);
    expect($calls->map(fn (Request $r) => $r->method())->all())->toBe(['GET', 'PUT', 'HEAD', 'PUT', 'DELETE']);
    expect($calls[0]->url())->toContain('prefix=daily%2F');
    $url = $calls[1]->url();
    expect($url)->toMatch('~^https://s3\.example/cd-backups/daily/idesk-probe-[0-9a-f]{32}\.tmp$~');
    foreach ([1, 2, 3, 4] as $index) {
        expect($calls[$index]->url())->toBe($url);
    }
    foreach ([1, 3] as $index) {
        expect($calls[$index]->hasHeader('If-None-Match', '*'))->toBeTrue()
            ->and($calls[$index]->header('Authorization')[0])->toContain('SignedHeaders=host;if-none-match;')
            ->and($calls[$index]->header('x-amz-meta-idesk-sha256')[0])->toBe(hash('sha256', $calls[$index]->body()));
    }
    expect($calls[2]->hasHeader('If-Match', '"probe"'))->toBeTrue()
        ->and($calls[2]->header('Authorization')[0])->toContain('SignedHeaders=host;if-match;');
});

it('never cleans up a probe that was not created by this test', function (int $status) {
    Http::fakeSequence()->push('<ListBucketResult/>')->push('', $status);
    $target = new S3Target('cd-backups', 'us-east-1', 'ak', 'sk');
    expect(fn () => $target->test())->toThrow(RuntimeException::class);
    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE');
})->with([403, 412, 501]);

it('fails S3 tests that cannot verify metadata, prevent overwrites or clean up', function (int $head, int $duplicate, int $cleanup, string $error) {
    $sequence = Http::fakeSequence()->push('<ListBucketResult/>')->push('', 200, ['ETag' => '"probe"']);
    if ($head === 200 && $duplicate !== 0) {
        $sequence->push('', 200, s3ProbeHeaders())->push('', $duplicate);
    } else {
        $sequence->push('', $head);
    }
    $sequence->push('', $cleanup);

    $target = new S3Target('cd-backups', 'us-east-1', 'ak', 'sk');
    expect(fn () => $target->test())->toThrow(RuntimeException::class, $error);
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/idesk-probe-'));
})->with([
    'HEAD denied' => [403, 0, 204, '403'],
    'missing metadata' => [200, 0, 204, 'ETag'],
    'condition ignored' => [200, 200, 204, 'If-None-Match'],
    'concurrent operation' => [200, 409, 204, 'destination changed'],
    'cleanup denied' => [200, 412, 403, 'idesk-probe-'],
]);

it('shows the connection test result next to the button, not in the notice area', function () {
    backupAdmin();
    Http::fakeSequence()
        ->push('<ListBucketResult></ListBucketResult>', 200)
        ->push('', 200, ['ETag' => '"probe"'])
        ->push('', 200, s3ProbeHeaders())->push('', 412)->push('', 204)
        ->push('<Error><Code>AccessDenied</Code><Message>nope</Message></Error>', 403);

    $component = Livewire::test(BackupManager::class)
        ->set('target', 's3')
        ->set('s3Bucket', 'cd-backups')
        ->set('s3AccessKey', 'AKIAEXAMPLE')
        ->set('s3SecretKey', 's3cr3t')
        ->assertSee(__('backups.s3_probe_hint'))
        ->call('testTarget')
        ->assertSet('testResult.tone', 'success')
        ->assertSet('notice', null)
        ->assertSet('saved', false)
        ->assertSee('Saved. Connected to S3 bucket cd-backups.');

    $component->call('testTarget')
        ->assertSet('testResult.tone', 'danger')
        ->assertSee(__('messages.saved_test_failed'))
        ->assertDontSee('AccessDenied')
        ->assertDontSee('nope');

    // A plain save clears a result that no longer describes the settings.
    $component->call('save')->assertSet('testResult', null)->assertSet('saved', true);
});

it('sends FTP data connections to the host entered unless both addresses are public', function () {
    // NAT or a container: the server advertises a private address.
    expect(FtpTarget::usePasvAddress('10.0.0.5', '203.0.113.7'))->toBeFalse()
        ->and(FtpTarget::usePasvAddress('172.22.0.9', '172.22.0.9'))->toBeFalse()
        // A NAS on the LAN that advertises its WAN address.
        ->and(FtpTarget::usePasvAddress('8.8.4.4', '192.168.1.20'))->toBeFalse()
        // Reserved and shared ranges are not public either.
        ->and(FtpTarget::usePasvAddress('192.0.2.1', '8.8.8.8'))->toBeFalse()
        ->and(FtpTarget::usePasvAddress('100.64.0.1', '8.8.8.8'))->toBeFalse()
        // An unresolved name never matches.
        ->and(FtpTarget::usePasvAddress('8.8.4.4', 'ftp.example.com'))->toBeFalse()
        // A deliberate public data address, e.g. behind a load balancer.
        ->and(FtpTarget::usePasvAddress('8.8.4.4', '8.8.8.8'))->toBeTrue();
});

it('saves the schedule and off-site settings from the Backups tab', function () {
    backupAdmin();

    Livewire::test(BackupManager::class)
        ->set('enabled', true)
        ->set('keepDaily', 14)
        ->set('keepWeekly', 0)
        ->set('keepMonthly', 12)
        ->set('target', 's3')
        ->set('s3Bucket', 'cd-backups')
        ->set('s3SecretKey', 'shh')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('saved', true)
        ->assertSet('s3SecretKey', '')
        ->assertSet('s3SecretKeySet', true);

    expect(Setting::get('backup_keep_daily'))->toBe('14')
        ->and(Setting::get('backup_keep_weekly'))->toBe('0')
        ->and(Setting::get('backup_keep_monthly'))->toBe('12')
        ->and(BackupService::settings()['keep'])->toBe(['daily' => 14, 'weekly' => 0, 'monthly' => 12])
        ->and(Setting::get('backup_target'))->toBe('s3')
        ->and(Crypt::decryptString((string) Setting::get('backup_s3_secret_key')))->toBe('shh');

    // A blank secret on the next save keeps the stored one.
    Livewire::test(BackupManager::class)->set('s3Bucket', 'renamed')->call('save')->assertHasNoErrors();
    expect(Crypt::decryptString((string) Setting::get('backup_s3_secret_key')))->toBe('shh')
        ->and(Setting::get('backup_s3_bucket'))->toBe('renamed');
});

it('shows the tier defaults and bounds what can be typed', function () {
    backupAdmin();

    Livewire::test(BackupManager::class)
        ->assertSet('keepDaily', 7)
        ->assertSet('keepWeekly', 8)
        ->assertSet('keepMonthly', 6)
        ->set('keepWeekly', 400)
        ->call('save')
        ->assertHasErrors('keepWeekly');
});

it('needs a host or bucket before copies can be turned on', function () {
    backupAdmin();

    Livewire::test(BackupManager::class)->set('target', 'ftp')->call('save')->assertHasErrors('ftpHost');
    Livewire::test(BackupManager::class)->set('target', 's3')->call('save')->assertHasErrors('s3Bucket');
});

it('localizes the manual backup and the saved result without exposing raw CLI output', function () {
    $user = backupAdmin();
    $user->forceFill(['locale' => 'zh'])->save();
    app()->setLocale('zh');
    Livewire::test(BackupManager::class)
        ->call('backupNow')
        ->assertSet('notice.text', '备份已完成。')
        ->assertSee('已创建 idesk-backup-')
        ->assertDontSee('Wrote idesk-backup-');
});

it('backs up and restores from the Backups tab', function () {
    $admin = backupAdmin();
    Setting::put('rdgen_url', 'before');

    $component = Livewire::test(BackupManager::class)->call('backupNow')->assertSet('notice.tone', 'success');
    $name = app(BackupService::class)->list()[0]['name'];

    Setting::put('rdgen_url', 'after');
    $component->call('restore', $name)->assertSet('notice.tone', 'success');

    expect(Setting::get('rdgen_url'))->toBe('before');

    Auth::login($admin->fresh());
    Livewire::test(BackupManager::class)->call('delete', $name);
    expect(app(BackupService::class)->list())->toBeEmpty();
});

it('audits a restore using the pre-restore operator without assuming the ID still belongs to them', function (bool $reuse) {
    $user = User::factory()->create(['username' => 'archived-user', 'is_admin' => false]);
    $backup = app(BackupService::class)->create();
    if ($reuse) {
        $user->update(['username' => 'backup-admin', 'is_admin' => true]);
        $this->actingAs($user);
    } else {
        backupAdmin();
    }

    Livewire::test(BackupManager::class)->call('restore', $backup['name'])
        ->assertSet('notice.tone', 'success');
    $entry = ConsoleAudit::where('action', 'backup.restore')->sole();
    expect($entry->user_id)->toBeNull()
        ->and($entry->username)->toBe('backup-admin')
        ->and($entry->ip)->not->toBeEmpty()
        ->and($entry->target_id)->toBe($backup['name'])
        ->and($user->fresh()->username)->toBe('archived-user');
})->with([true, false]);

it('removes only the new upload when a valid manifest hides a broken dump', function () {
    backupAdmin();
    $service = app(BackupService::class);
    $backup = $service->create();
    $bad = $this->dir.'/bad.tar';
    copy($backup['path'], $bad);
    $tar = new PharData($bad);
    $manifest = $backup['manifest'];
    $manifest['tables']['users']++;
    $tar->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    unset($tar);

    Livewire::test(BackupManager::class)
        ->set('upload', UploadedFile::fake()->createWithContent($backup['name'], file_get_contents($bad)))
        ->call('restoreUpload')->assertSet('notice.tone', 'danger');
    expect(array_column($service->list(), 'name'))->toBe([$backup['name']])
        ->and(glob($service->directory().'/*.tar.json'))->toBe([$backup['path'].'.json']);
});

it('refuses every backup action to a view-only settings role', function () {
    $viewer = backupViewer();

    $this->actingAs($viewer)->get(route('settings'))->assertOk();

    Livewire::actingAs($viewer)->test(BackupManager::class)->assertForbidden();
    $manager = User::factory()->create(['role_id' => Role::create([
        'name' => 'Delegated settings', 'permissions' => ['setting' => 'rw'],
    ])->id]);
    $this->actingAs($manager)->get(route('settings'))->assertOk()->assertDontSee('wire:click="backupNow"', false);
    Livewire::actingAs($manager)->test(BackupManager::class)->assertForbidden();

    touch(app(BackupService::class)->directory().'/cortendesk-backup-20260101-000000.tar');
    $this->actingAs($manager)->get(route('settings.backups.download', 'cortendesk-backup-20260101-000000.tar'))
        ->assertRedirect(route('overview'));
    $this->actingAs($viewer)->get(route('settings.backups.download', 'cortendesk-backup-20260101-000000.tar'))
        ->assertRedirect(route('overview'));
});

it('denies backup actions on an already mounted component after demotion', function () {
    $admin = backupAdmin();
    $role = Role::create(['name' => 'Former admin', 'permissions' => ['setting' => 'rw']]);
    $actions = [
        'backupNow' => [], 'save' => [], 'testTarget' => [], 'restoreUpload' => [],
        'restore' => ['cortendesk-backup-20260101-000000.tar'],
        'delete' => ['cortendesk-backup-20260101-000000.tar'],
    ];
    foreach ($actions as $method => $args) {
        $admin->update(['is_admin' => true]);
        $component = Livewire::actingAs($admin)->test(BackupManager::class)
            ->assertViewHas('canManage', true);
        $admin->update(['is_admin' => false, 'role_id' => $role->id]);
        $component->call($method, ...$args)->assertForbidden();
    }
});

it('lets a super-admin download a backup and 404s on anything else', function () {
    backupAdmin();
    $backup = app(BackupService::class)->create();

    $this->get(route('settings.backups.download', $backup['name']))
        ->assertOk()
        ->assertHeader('content-type', 'application/x-tar');

    $this->get(route('settings.backups.download', 'cortendesk-backup-20260101-000000.tar'))->assertNotFound();
    $this->get('/settings/backups/..%2F..%2F.env')->assertNotFound();
});

it('restores from an uploaded archive', function () {
    backupAdmin();
    Setting::put('rdgen_url', 'before');
    $backup = app(BackupService::class)->create();
    $bytes = file_get_contents($backup['path']);
    app(BackupService::class)->delete($backup['name']);
    Setting::put('rdgen_url', 'after');

    $component = Livewire::test(BackupManager::class)
        ->set('upload', UploadedFile::fake()->createWithContent('from-elsewhere.tar', $bytes));
    $temporary = $component->get('upload')->getRealPath();
    expect(is_file($temporary))->toBeTrue();
    $component->call('restoreUpload')
        ->assertHasNoErrors()
        ->assertSet('notice.tone', 'success');
    expect(is_file($temporary))->toBeFalse();

    expect(Setting::get('rdgen_url'))->toBe('before')
        // The upload is kept as a local backup under a name of ours.
        ->and(app(BackupService::class)->list())->toHaveCount(1)
        ->and(app(BackupService::class)->list()[0]['name'])->toEndWith('-upload.tar');
});

it('rejects an upload that is not a backup', function () {
    backupAdmin();
    Setting::put('rdgen_url', 'untouched');

    $component = Livewire::test(BackupManager::class)
        ->set('upload', UploadedFile::fake()->createWithContent('junk.tar', 'nope'));
    $temporary = $component->get('upload')->getRealPath();
    expect(is_file($temporary))->toBeTrue();
    $component->call('restoreUpload')
        ->assertSet('notice.tone', 'danger');
    expect(is_file($temporary))->toBeFalse();

    expect(Setting::get('rdgen_url'))->toBe('untouched')
        ->and(app(BackupService::class)->list())->toBeEmpty();
});

/** Apprise on, delivering to a faked endpoint, with only the backup events picked. */
function backupApprise(): void
{
    Setting::put('apprise_enabled', '1');
    Setting::put('apprise_endpoint', Crypt::encryptString('https://apprise.example.test'));
    Setting::put('apprise_delivery_mode', 'config');
    Setting::put('apprise_config_key', Crypt::encryptString('ops'));
    Setting::put('apprise_event_backup_completed', '1');
    Setting::put('apprise_event_backup_failed', '1');
}

it('logs a scheduled run as system and notifies that it completed', function () {
    // Issue #104: scheduled runs left no trace outside the Backups tab.
    backupApprise();
    Http::fake(['apprise.example.test/*' => Http::response(['result' => 'success'])]);
    Setting::put('backup_enabled', '1');

    Artisan::call('idesk:backup --scheduled');

    $audit = \App\Models\ConsoleAudit::where('action', 'backup.create')->sole();
    expect($audit->username)->toBe('system')
        ->and($audit->user_id)->toBeNull()
        ->and($audit->summary)->toStartWith('Scheduled backup: Wrote idesk-backup-');

    $this->assertDatabaseHas('notification_deliveries', ['event' => 'backup.completed', 'status' => 'sent']);
    $this->assertDatabaseMissing('notification_deliveries', ['event' => 'backup.failed']);
});

it('reports a failed off-site copy as a failed backup', function () {
    backupApprise();
    Http::fake([
        'apprise.example.test/*' => Http::response(['result' => 'success']),
        '*' => Http::response('<Error><Code>AccessDenied</Code></Error>', 403),
    ]);
    Setting::put('backup_target', 's3');
    Setting::put('backup_s3_bucket', 'cd-backups');
    Setting::put('backup_s3_region', 'eu-west-1');
    Setting::put('backup_s3_access_key', 'AKIAEXAMPLE');
    Setting::put('backup_s3_secret_key', Crypt::encryptString('s3cr3t'));
    $admin = backupAdmin();

    expect(Artisan::call('idesk:backup'))->toBe(1);

    $audit = \App\Models\ConsoleAudit::where('action', 'backup.create')->sole();
    expect($audit->user_id)->toBe($admin->id)
        ->and($audit->summary)->toContain('Off-site copy failed')->not->toContain('AccessDenied');

    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://apprise.example.test/')
        && $request['title'] === 'Backup or off-site copy failed'
        && ! str_contains($request['body'], 'AccessDenied')
        && ! str_contains($request['body'], 'cd-backups'));

    $this->assertDatabaseHas('notification_deliveries', ['event' => 'backup.failed', 'status' => 'sent']);
    $this->assertDatabaseMissing('notification_deliveries', ['event' => 'backup.completed']);
});
