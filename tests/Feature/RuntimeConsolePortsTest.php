<?php

use App\Contracts\IdServerConsole;
use App\Contracts\RelayConsole;
use App\Providers\AppServiceProvider;

beforeEach(function () {
    // Replace TestCase's offline stubs. Inspect the resolved ports without connecting.
    (new AppServiceProvider($this->app))->register();
});

function consolePort(object $console): int
{
    return (new ReflectionProperty($console, 'port'))->getValue($console);
}

it('uses the original console ports by default', function () {
    expect(consolePort(app(IdServerConsole::class)))->toBe(21115)
        ->and(consolePort(app(RelayConsole::class)))->toBe(21117);
});

it('uses the NAT-test port and the relay listener for their respective consoles', function () {
    config(['idesk.hbbs_port' => 22116, 'idesk.hbbr_port' => 22317]);

    expect(consolePort(app(IdServerConsole::class)))->toBe(22115)
        ->and(consolePort(app(RelayConsole::class)))->toBe(22317);
});
