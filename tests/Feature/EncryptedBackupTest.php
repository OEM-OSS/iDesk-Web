<?php

use App\Livewire\BackupManager;
use App\Models\Setting;
use App\Models\User;
use App\Services\Backups\BackupCipher;
use App\Services\Backups\BackupService;
use App\Services\Backups\FtpTarget;
use App\Services\Backups\RemoteTarget;
use App\Services\Backups\S3Target;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/idesk-enc-'.bin2hex(random_bytes(12));
    mkdir($this->dir, 0700);
    $this->keyFile = $this->dir.'/key';
    $this->key = bin2hex(random_bytes(32));
    file_put_contents($this->keyFile, $this->key."\n");
    chmod($this->keyFile, 0400);
    $this->backups = app(BackupService::class);
    config([
        'idesk.backups_path' => $this->dir.'/archives',
        'idesk.server_dir' => '',
        'idesk.embedded_server' => false,
        'idesk.backup_key_file' => $this->keyFile,
        'idesk.backup_require_encryption' => true,
    ]);
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

it('prefers a readable key file, rejects invalid configuration and keeps the fallback out of config', function () {
    $previous = getenv('IDESK_BACKUP_PASSPHRASE');
    $fallback = bin2hex(random_bytes(32));
    try {
        putenv('IDESK_BACKUP_PASSPHRASE='.$fallback);
        expect(BackupCipher::configuredKey())->toBe($this->key);
        config(['idesk.backup_key_file' => $this->dir.'/unreadable', 'idesk.backup_require_encryption' => false]);
        expect(fn () => $this->backups->create())->toThrow(RuntimeException::class);
        config(['idesk.backup_key_file' => '']);
        $archive = $this->backups->create();
        expect($this->backups->readManifest($archive['path'], $fallback)['encrypted'])->toBeTrue()
            ->and(json_encode(config('idesk')))->not->toContain($fallback);
        putenv('IDESK_BACKUP_PASSPHRASE=  ');
        expect(fn () => $this->backups->create())->toThrow(RuntimeException::class);
    } finally {
        putenv($previous === false ? 'IDESK_BACKUP_PASSPHRASE' : 'IDESK_BACKUP_PASSPHRASE='.$previous);
    }
});

it('creates randomized encrypted archives with a minimal local summary and a binary download', function () {
    $admin = User::factory()->admin()->create();
    Setting::put('backup_fixture', bin2hex(random_bytes(12)));
    $first = $this->backups->create('scheduled');
    $next = $this->backups->create('scheduled');
    $bytes = file_get_contents($first['path']);
    $summary = json_decode(file_get_contents($first['path'].'.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($first['name'])->toEndWith('.tar.enc')->toMatch(BackupService::NAME_PATTERN)
        ->and($bytes)->toStartWith('IDESKBK2')->not->toContain('app_key', 'id_ed25519', config('app.key'), $this->key)
        ->and(substr($bytes, 18, 16))->not->toBe(substr(file_get_contents($next['path']), 18, 16))
        ->and(array_keys($summary))->toBe(['format', 'encrypted', 'created_at', 'trigger', 'tables', 'rows'])
        ->and($summary['format'])->toBe(2)
        ->and($summary['encrypted'])->toBeTrue()
        ->and($summary['rows'])->toBe(array_sum($first['manifest']['tables']))
        ->and($this->backups->list())->toHaveCount(2)
        ->and(DB::table('settings')->where('value', $this->key)->exists())->toBeFalse();
    $this->actingAs($admin)->get(route('settings.backups.download', $first['name']))
        ->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
    $this->actingAs($admin)->get(route('settings.backups.download', $first['name'].'.json'))->assertNotFound();
});

it('verifies every table without replacing data, then restores using an explicit key file', function () {
    $user = User::factory()->create(['name' => 'Saved']);
    $archive = $this->backups->create();
    $user->update(['name' => 'Current']);
    config(['idesk.backup_key_file' => $this->dir.'/missing']);
    $args = ['backup' => $archive['name'], '--passphrase-file' => $this->keyFile];
    expect(Artisan::call('idesk:restore', $args + ['--dry-run' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('Verified')->not->toContain($this->key)
        ->and($user->fresh()->name)->toBe('Current')
        ->and(DB::table('pending_server_restores')->count())->toBe(0)
        ->and(Artisan::call('idesk:restore', $args + ['--force' => true]))->toBe(0)
        ->and($user->fresh()->name)->toBe('Saved')
        ->and(glob($this->dir.'/archives/.*-*'))->toBe([]);
});

it('rejects wrong keys, altered headers, corrupted or truncated ciphertext and trailing bytes', function () {
    $archive = $this->backups->create();
    $bytes = file_get_contents($archive['path']);
    $bad = $this->dir.'/altered.tar.enc';
    expect(fn () => $this->backups->restore($archive['path'], 'incorrect'))->toThrow(RuntimeException::class);
    foreach ([10, 24, 99] as $offset) {
        $changed = $bytes;
        $changed[$offset] = chr(ord($changed[$offset]) ^ 1);
        file_put_contents($bad, $changed);
        expect(fn () => $this->backups->verify($bad))->toThrow(RuntimeException::class);
    }
    foreach ([substr($bytes, 0, -1), substr($bytes, 0, -21), $bytes.'x'] as $changed) {
        file_put_contents($bad, $changed);
        expect(fn () => $this->backups->import($bad, 'altered.tar.enc'))->toThrow(RuntimeException::class);
    }
    expect($this->backups->list())->toHaveCount(1)
        ->and(glob($this->dir.'/archives/.decrypt-*'))->toBe([])
        ->and(glob($this->dir.'/archives/.verify-*'))->toBe([]);
});

it('streams several frames including an exact chunk boundary', function () {
    $plain = $this->dir.'/raw';
    $original = random_bytes(3 * 65536);
    file_put_contents($plain, $original);
    BackupCipher::encrypt($plain, $plain.'.enc', $this->key);
    BackupCipher::decrypt($plain.'.enc', $plain.'.out', $this->key);
    expect(file_get_contents($plain.'.out'))->toBe($original);
});

it('keeps format 1 readable under mandatory encryption and refuses new plaintext copies', function () {
    config(['idesk.backup_key_file' => '', 'idesk.backup_require_encryption' => false]);
    $user = User::factory()->create(['name' => 'Original']);
    $old = $this->backups->create();
    $user->update(['name' => 'Changed']);
    config(['idesk.backup_require_encryption' => true]);
    expect($old['name'])->toEndWith('.tar')
        ->and(fn () => $this->backups->create())->toThrow(RuntimeException::class)
        ->and($this->backups->readManifest($old['path'])['format'])->toBe(1);
    $this->backups->restore($old['path']);
    expect($user->fresh()->name)->toBe('Original');

    Http::preventStrayRequests();
    foreach ([new S3Target('bucket', 'us-east-1', 'ak', 'sk'), new FtpTarget('example.invalid', 21, 'user', 'pass')] as $target) {
        expect(fn () => $target->put($old['path'], $old['name']))->toThrow(RuntimeException::class, 'require encryption');
        config(['idesk.backup_key_file' => $this->keyFile]);
        expect(fn () => $target->put($old['path'], $old['name'].'.enc'))->toThrow(RuntimeException::class, 'authenticate');
    }
    $new = $this->backups->create();
    $remote = new class implements RemoteTarget
    {
        public array $sent = [];

        public function put(string $localPath, string $name, ?int $partialSize = null): void { $this->sent[] = $name; }

        public function list(): array { return []; }

        public function delete(string $name): void {}

        public function test(): string { return 'OK'; }

        public function label(): string { return 'memory'; }
    };
    $this->backups->syncRemote($remote);
    expect($remote->sent)->toBe([$new['name']]);
    $this->backups->delete($new['name']);
    expect(file_exists($new['path'].'.json'))->toBeFalse();
});

it('rejects a manifest with wrong row counts in a dry run', function () {
    config(['idesk.backup_key_file' => '', 'idesk.backup_require_encryption' => false]);
    $archive = $this->backups->create();
    $manifest = $archive['manifest'];
    $manifest['tables']['users']++;
    $tar = new PharData($archive['path']);
    $tar['manifest.json'] = json_encode($manifest, JSON_THROW_ON_ERROR);
    unset($tar);
    BackupCipher::encrypt($archive['path'], $archive['path'].'.enc', $this->key);
    expect(Artisan::call('idesk:restore', [
        'backup' => $archive['path'].'.enc', '--passphrase-file' => $this->keyFile, '--dry-run' => true,
    ]))->toBe(1)->and(glob($this->dir.'/archives/.verify-*'))->toBe([]);
});

it('accepts a one-time key for an encrypted upload without storing it in Livewire state', function () {
    $admin = User::factory()->admin()->create(['name' => 'Saved']);
    $archive = $this->backups->create();
    $admin->update(['name' => 'Later']);
    config(['idesk.backup_key_file' => $this->dir.'/missing']);
    $upload = UploadedFile::fake()->createWithContent('from-another-host.tar.enc', file_get_contents($archive['path']));
    Livewire::actingAs($admin)->test(BackupManager::class)
        ->set('upload', $upload)->call('restoreUpload', $this->key)
        ->assertSet('notice.tone', 'success')->assertDontSee($this->key);
    expect($admin->fresh()->name)->toBe('Saved')
        ->and($this->backups->list())->toHaveCount(2)
        ->and(DB::table('settings')->where('value', $this->key)->exists())->toBeFalse();
});
