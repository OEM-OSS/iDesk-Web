<?php

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DockerSeeder;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

it('resolves each embedded role before caching the installation config', function (array $values, ?array $expected) {
    $env = Env::getRepository();
    $previous = [];
    try {
        foreach (['IDESK_DOCKER', 'IDESK_EMBEDDED_SERVER', 'CORTENDESK_EMBEDDED_SERVER', 'IDESK_EMBEDDED_HBBS', 'IDESK_EMBEDDED_HBBR'] as $name) {
            $previous[$name] = $env->get($name);
            $env->set($name, $values[$name] ?? ($name === 'IDESK_DOCKER' ? '1' : ''));
        }
        if ($expected === null) {
            expect(fn () => require config_path('idesk.php'))->toThrow(RuntimeException::class);

            return;
        }
        $cfg = require config_path('idesk.php');
        expect([$cfg['embedded_hbbs'], $cfg['embedded_hbbr']])->toBe($expected)
            ->and($cfg['embedded_server'])->toBe($expected[0])
            ->and((require config_path('cortendesk.php'))['embedded_server'])->toBe($expected[0]);
    } finally {
        foreach ($previous as $name => $value) {
            $value === null ? $env->clear($name) : $env->set($name, $value);
        }
    }
})->with([
    'image defaults' => [[], [true, true]],
    'standalone PHP' => [['IDESK_DOCKER' => '0'], [false, false]],
    'old external' => [['CORTENDESK_EMBEDDED_SERVER' => 'off'], [false, false]],
    'ID only' => [['IDESK_EMBEDDED_HBBR' => 'no'], [true, false]],
    'explicit ID' => [['IDESK_EMBEDDED_SERVER' => 'false', 'IDESK_EMBEDDED_HBBS' => 'yes'], [true, false]],
    'both explicit' => [['IDESK_EMBEDDED_SERVER' => 'false', 'IDESK_EMBEDDED_HBBS' => '1', 'IDESK_EMBEDDED_HBBR' => 'on'], [true, true]],
    'external' => [['IDESK_EMBEDDED_HBBS' => 'false', 'IDESK_EMBEDDED_HBBR' => 'false'], [false, false]],
    'relay only' => [['IDESK_EMBEDDED_HBBS' => 'false'], null],
    'invalid flag' => [['IDESK_EMBEDDED_HBBR' => 'typo'], null],
]);

it('honours upgrade mode from cached configuration when seeding an empty database', function (string $name) {
    $env = Env::getRepository();
    $original = $env->get($name);
    $env->set($name, 'upgrade');
    try {
        config(['idesk' => require config_path('idesk.php')]);
    } finally {
        $original === null ? $env->clear($name) : $env->set($name, $original);
    }

    expect(fn () => (new DockerSeeder)->run())->toThrow(RuntimeException::class, 'No existing users on upgrade');
    expect(User::count())->toBe(0);
})->with(['IDESK_INSTALL_MODE', 'CORTENDESK_INSTALL_MODE']);

it('treats empty values from either environment generation as unset', function () {
    $env = Env::getRepository();
    $previous = [
        'IDESK_NATIVE_WEBCLIENT' => $env->get('IDESK_NATIVE_WEBCLIENT'),
        'CORTENDESK_NATIVE_WEBCLIENT' => $env->get('CORTENDESK_NATIVE_WEBCLIENT'),
    ];
    $env->set('IDESK_NATIVE_WEBCLIENT', '');
    $env->set('CORTENDESK_NATIVE_WEBCLIENT', '');
    try {
        expect((require config_path('idesk.php'))['native_webclient'])->toBeTrue();
        $env->set('CORTENDESK_NATIVE_WEBCLIENT', 'off');
        expect((require config_path('idesk.php'))['native_webclient'])->toBeFalse();
        $env->set('IDESK_NATIVE_WEBCLIENT', 'on');
        expect((require config_path('idesk.php'))['native_webclient'])->toBeTrue();
    } finally {
        foreach ($previous as $name => $original) {
            $original === null ? $env->clear($name) : $env->set($name, $original);
        }
    }
});

it('interprets web client, sharing and audit flags as booleans', function (string $value, bool $expected) {
    $env = Env::getRepository();
    $previous = [];
    foreach (['IDESK_NATIVE_WEBCLIENT', 'CORTENDESK_SHARE_LINKS', 'IDESK_WEBCLIENT_AB_PASSWORDS', 'IDESK_AUDIT_LOG'] as $name) {
        $previous[$name] = $env->get($name);
        $env->set($name, $value);
    }
    try {
        $config = require config_path('idesk.php');
        foreach (['native_webclient', 'share_links', 'webclient_address_book_passwords', 'audit_log'] as $key) {
            expect($config[$key])->toBe($expected);
        }
    } finally {
        foreach ($previous as $name => $original) {
            $original === null ? $env->clear($name) : $env->set($name, $original);
        }
    }
})->with([['off', false], ['NO', false], ['0', false], ['false', false], ['on', true], ['1', true]]);

it('initializes the administrator identity even when sample devices are seeded quietly', function () {
    $this->seed(DatabaseSeeder::class);
    $admin = User::sole();
    expect($admin->account_uid)->not->toBeEmpty()
        ->and($admin->browser_session_version)->toHaveLength(32);
});

it('requires an explicit initial password and leaves an existing admin alone', function (string $prefix) {
    $env = Env::getRepository();
    $name = $prefix.'_ADMIN_PASSWORD';
    $password = Str::random(32);
    $seed = new DockerSeeder;

    expect(fn () => $seed->run())->toThrow(RuntimeException::class, 'Set IDESK_ADMIN_PASSWORD');
    $env->set($name, $password);
    try {
        $seed->run();
        $env->set($name, Str::random(32));
        $seed->run();

        $admin = User::sole();
        expect($admin->username)->toBe('admin')
            ->and((bool) $admin->is_admin)->toBeTrue()
            ->and($admin->browser_session_version)->toHaveLength(32)
            ->and(Hash::check($password, $admin->password))->toBeTrue();
    } finally {
        $env->clear($name);
    }
})->with(['IDESK', 'CORTENDESK']);
