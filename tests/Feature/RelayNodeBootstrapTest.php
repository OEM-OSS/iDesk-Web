<?php

use App\Models\RelayNode;
use App\Models\Setting;
use App\Services\RelayNodeBootstrap;
use App\Services\RelayNodeManager;
use App\Services\RelayPool;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/idesk-relay-'.Str::uuid();
    $this->local = $this->root.'/relay-local';
    $this->legacy = $this->root.'/rustdesk';
    File::ensureDirectoryExists($this->legacy, 0700);
    config([
        'app.url' => 'https://desk.example.org',
        'idesk.embedded_server' => true,
        'idesk.embedded_hbbs' => true,
        'idesk.embedded_hbbr' => true,
        'idesk.server_dir' => $this->legacy,
        'idesk.relay_local_dir' => $this->local,
        'idesk.public_key' => base64_encode(random_bytes(32)),
        'idesk.http_port' => 9080,
        'idesk.hbbr_port' => 22117,
        'idesk.relay_server' => 'desk.example.org:32117',
    ]);
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

it('derives a local WSS bridge only from HTTPS and keeps nonstandard ports', function (string $url, ?string $expected) {
    config(['app.url' => $url, 'idesk.web_relay_server' => '', 'idesk.ws_relay_url' => '']);
    $uid = app(RelayNodeBootstrap::class)->bootstrap();
    $snapshot = json_decode(file_get_contents($this->local.'/node_snapshot.json'), true, flags: JSON_THROW_ON_ERROR);
    expect(RelayNode::sole()->ws_url)->toBe($expected)
        ->and($snapshot['config']['advertise']['ws_url'])->toBe($expected)
        ->and(Setting::get(RelayPool::WEB))->toBe($expected === null ? null : $uid);
})->with([
    ['http://localhost', null],
    ['http://192.168.1.8:8080', null],
    ['https://desk.example.org', 'wss://desk.example.org/ws/relay'],
    ['HTTPS://desk.example.org:443', 'wss://desk.example.org/ws/relay'],
    ['https://desk.example.org:8443', 'wss://desk.example.org:8443/ws/relay'],
]);

it('drops a previously derived web default when the console moves to HTTP', function () {
    $bootstrap = app(RelayNodeBootstrap::class);
    $uid = $bootstrap->bootstrap();
    expect(Setting::get(RelayPool::WEB))->toBe($uid);
    config(['app.url' => 'http://desk.example.org:8080']);
    expect($bootstrap->bootstrap())->toBe($uid)
        ->and(RelayNode::sole()->ws_url)->toBeNull()
        ->and(Setting::get(RelayPool::WEB))->toBeNull();
});

it('prepares a bound snapshot before HTTP is available and reuses it on restart', function () {
    file_put_contents($this->legacy.'/blacklist.txt', "192.0.2.4\n");
    file_put_contents($this->legacy.'/blocklist.txt', "192.0.2.5\n");
    file_put_contents($this->legacy.'/.env', "TOTAL_BANDWIDTH=777\n");
    $this->artisan('idesk:bootstrap-relay-nodes')->assertSuccessful();
    $node = RelayNode::where('kind', 'embedded')->sole();
    $version = Setting::get(RelayPool::VERSION);
    $token = file_get_contents($this->local.'/node_token');
    $instance = file_get_contents($this->local.'/instance_uid');
    $saved = file_get_contents($this->local.'/node_snapshot.json');
    $snapshot = json_decode($saved, true, flags: JSON_THROW_ON_ERROR);
    expect($node->credential->token_hash)->toBe(hash('sha256', $token))
        ->and($node->credential->instance_uid)->toBe($instance)
        ->and(Str::isUuid($instance))->toBeTrue()
        ->and($node->applied_version)->toBeNull()
        ->and($node->registered_at)->toBeNull()
        ->and($node->last_sync_at)->toBeNull()
        ->and($node->key_fingerprint)->toBeNull()
        ->and(app(RelayPool::class)->published()['nodes'])->toBe([])
        ->and($saved)->not->toContain($token)
        ->and($snapshot)->toBe([
            'schema' => 1,
            'node_uid' => $node->node_uid,
            'instance_uid' => $instance,
            'node_url' => 'http://127.0.0.1:9080',
            'token_binding' => hash_hmac('sha256', "idesk-node-v1\n{$node->node_uid}\n{$instance}", $token),
            'key_fingerprint' => hash('sha256', base64_decode(config('idesk.public_key'))),
            'revoked' => false,
            'config_version' => $node->config_version,
            'config' => app(RelayNodeManager::class)->configuration($node),
        ])
        ->and($snapshot['config']['listen']['port'])->toBe(22117)
        ->and($snapshot['config']['advertise']['port'])->toBe(32117)
        ->and($snapshot['config']['limits']['total'])->toBe(777)
        ->and(file_get_contents($this->local.'/blacklist.txt'))->toBe("192.0.2.4\n")
        ->and(file_get_contents($this->local.'/blocklist.txt'))->toBe("192.0.2.5\n")
        ->and(is_file($this->local.'/.env'))->toBeFalse()
        ->and(fileperms($this->local) & 07777)->toBe(0700);
    foreach (File::files($this->local, true) as $file) {
        expect($file->getPerms() & 07777)->toBe(0600);
    }
    file_put_contents($this->legacy.'/blacklist.txt', "192.0.2.6\n");
    file_put_contents($this->local.'/node_snapshot.json', 'interrupted');
    $confirmedAt = now()->subHour()->startOfSecond();
    $node->update([
        'registered_at' => $confirmedAt, 'last_sync_at' => $confirmedAt,
        'applied_version' => $node->config_version, 'key_fingerprint' => $snapshot['key_fingerprint'],
    ]);
    $this->artisan('idesk:bootstrap-relay-nodes', ['--print-deployment' => true])->expectsOutput('managed:'.$node->node_uid)->assertSuccessful();
    $node->refresh();
    expect(Setting::get(RelayPool::VERSION))->toBe($version)
        ->and($node->registered_at->equalTo($confirmedAt))->toBeTrue()
        ->and($node->last_sync_at->equalTo($confirmedAt))->toBeTrue()
        ->and($node->applied_version)->toBe($node->config_version)
        ->and($node->key_fingerprint)->toBe($snapshot['key_fingerprint'])
        ->and(file_get_contents($this->local.'/node_snapshot.json'))->toBe($saved)
        ->and(file_get_contents($this->local.'/blacklist.txt'))->toBe("192.0.2.4\n")
        ->and($node->credential->generation)->toBe(1);
});

it('preserves local identity, the disabled gate and administrator limits across a port change', function () {
    $bootstrap = app(RelayNodeBootstrap::class);
    $uid = $bootstrap->bootstrap();
    $node = RelayNode::where('node_uid', $uid)->firstOrFail();
    $digest = $node->credential->token_hash;
    $manager = app(RelayNodeManager::class);
    $manager->enable($node, false);
    $manager->update($node, ['limits' => ['total' => 125]]);
    config(['idesk.http_port' => 80, 'idesk.hbbr_port' => 22127]);
    expect($bootstrap->bootstrap())->toBe($uid);
    $snapshot = json_decode(file_get_contents($this->local.'/node_snapshot.json'), true, flags: JSON_THROW_ON_ERROR);
    expect($snapshot['node_url'])->toBe('http://127.0.0.1')
        ->and($snapshot['config']['enabled'])->toBeFalse()
        ->and($snapshot['config']['listen']['port'])->toBe(22127)
        ->and($snapshot['config']['limits']['total'])->toBe(125)
        ->and($node->fresh()->credential->token_hash)->toBe($digest)
        ->and(app(RelayPool::class)->published()['nodes'])->toBe([]);
});

it('recovers a lost or mismatched binding without creating another relay', function (string $fault) {
    $bootstrap = app(RelayNodeBootstrap::class);
    $uid = $bootstrap->bootstrap();
    $node = RelayNode::where('node_uid', $uid)->firstOrFail();
    $previous = $node->credential;
    match ($fault) {
        'lost-token' => unlink($this->local.'/node_token'),
        'lost-instance' => unlink($this->local.'/instance_uid'),
        'wrong-token' => file_put_contents($this->local.'/node_token', Str::random(48)),
        'replaced-instance' => file_put_contents($this->local.'/instance_uid', (string) Str::uuid()),
        'restore' => $node->credential()->delete(),
    };
    expect($bootstrap->bootstrap())->toBe($uid);
    $credential = RelayNode::where('kind', 'embedded')->sole()->credential;
    expect($credential->token_hash)->not->toBe($previous->token_hash)
        ->and($credential->instance_uid)->not->toBe($previous->instance_uid)
        ->and($credential->instance_uid)->toBe(file_get_contents($this->local.'/instance_uid'))
        ->and($credential->token_hash)->toBe(hash_file('sha256', $this->local.'/node_token'));
})->with(['lost-token', 'lost-instance', 'wrong-token', 'replaced-instance', 'restore']);

it('refuses unsafe paths without writing through them', function () {
    mkdir($this->local);
    $target = $this->root.'/outside';
    file_put_contents($target, 'untouched');
    symlink($target, $this->local.'/node_snapshot.json');
    $this->artisan('idesk:bootstrap-relay-nodes')->assertFailed();
    expect(file_get_contents($target))->toBe('untouched');
});

it('migrates without local files when the relay is external', function (bool $id) {
    config(['idesk.embedded_hbbs' => $id, 'idesk.embedded_server' => $id, 'idesk.embedded_hbbr' => false]);
    expect(app(RelayNodeBootstrap::class)->bootstrap())->toBeNull()
        ->and(is_dir($this->local))->toBeFalse()
        ->and(RelayNode::where('kind', 'embedded')->exists())->toBeFalse()
        ->and(app(RelayPool::class)->migrated())->toBeTrue();
})->with([true, false]);
