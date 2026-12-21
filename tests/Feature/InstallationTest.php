<?php

use App\Models\User;
use Database\Seeders\DockerSeeder;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

it('does not seed a new administrator when upgrading an empty database', function () {
    $env = Env::getRepository();
    $original = $env->get('IDESK_INSTALL_MODE');
    $env->set('IDESK_INSTALL_MODE', 'upgrade');

    try {
        expect(fn () => (new DockerSeeder)->run())->toThrow(RuntimeException::class, 'No existing users on upgrade');
        expect(User::count())->toBe(0);
    } finally {
        $original === null ? $env->clear('IDESK_INSTALL_MODE') : $env->set('IDESK_INSTALL_MODE', $original);
    }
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
            ->and(Hash::check($password, $admin->password))->toBeTrue();
    } finally {
        $env->clear($name);
    }
})->with(['IDESK', 'CORTENDESK']);
