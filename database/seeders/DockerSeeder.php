<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * First-boot seeder for container deployments: creates the initial admin
 * account and nothing else (no demo devices). Idempotent — safe to run on
 * every container start.
 */
class DockerSeeder extends Seeder
{
    public function run(): void
    {
        if (User::query()->exists()) {
            return;
        }

        if (config('idesk.install_mode') === 'upgrade') {
            throw new \RuntimeException('No existing users on upgrade. Check the configured database.');
        }
        if (config('idesk.install_mode') !== 'auto') {
            throw new \RuntimeException('IDESK_INSTALL_MODE must be auto or upgrade.');
        }

        // Read first-boot credentials only here. Never cache the initial password.
        $password = \App\Support\IDeskEnvironment::get('ADMIN_PASSWORD');
        if (! is_string($password) || trim($password) === '') {
            throw new \RuntimeException('Set IDESK_ADMIN_PASSWORD for the first start.');
        }

        User::forceCreate([
            'username' => \App\Support\IDeskEnvironment::get('ADMIN_USER', 'admin'),
            'name' => 'Administrator',
            'password' => $password,
            'must_change_password' => $password === User::DEFAULT_PASSWORD,
            'is_admin' => true,
        ]);
    }
}
