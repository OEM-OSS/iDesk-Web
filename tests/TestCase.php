<?php

namespace Tests;

use App\Contracts\IdServerConsole;
use App\Contracts\RelayConsole;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /** Only a simulated sign-in needs the marker normally set by the web Login event. */
    public function actingAs(Authenticatable $user, $guard = null): static
    {
        parent::actingAs($user, $guard);
        if ($user instanceof User && ($guard ?? config('auth.defaults.guard')) === 'web') {
            $this->withSession([User::BROWSER_SESSION => $user->browser_session_version]);
        }

        return $this;
    }

    /**
     * A test must never talk to a real hbbs or hbbr listening on this machine:
     * both consoles are down unless the test binds a fake.
     */
    protected function setUp(): void
    {
        parent::setUp();
        // Runtime data is isolated per test just like the default array cache.
        config(['cache.stores.relay_runtime' => ['driver' => 'array']]);
        $this->app['cache']->forgetDriver('relay_runtime');

        $down = new class implements IdServerConsole, RelayConsole
        {
            public function command(string $command): ?string
            {
                return null;
            }
        };
        $this->app->instance(IdServerConsole::class, $down);
        $this->app->instance(RelayConsole::class, $down);
    }

    /**
     * RefreshDatabase wipes the database. Only disposable test databases are safe.
     */
    protected function setUpTraits()
    {
        $connection = config('database.default');
        $database = (string) config("database.connections.{$connection}.database");

        $memory = $connection === 'sqlite' && $database === ':memory:';
        $testDb = in_array($connection, ['mysql', 'mariadb'], true) && str_ends_with($database, '_test');
        // A connection URL can override both the database name and the driver.
        $url = (string) config("database.connections.{$connection}.url");
        if ($url !== '' || (! $memory && ! $testDb)) {
            throw new RuntimeException('Tests require SQLite :memory: or a MySQL/MariaDB database ending in _test.');
        }

        return parent::setUpTraits();
    }
}
