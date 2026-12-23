<?php

use App\Models\User;
use Database\Seeders\DockerSeeder;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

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
            ->and(Hash::check($password, $admin->password))->toBeTrue();
    } finally {
        $env->clear($name);
    }
})->with(['IDESK', 'CORTENDESK']);
