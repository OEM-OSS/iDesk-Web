<?php

use App\Livewire\SettingsPage;
use App\Models\Setting;
use App\Models\User;
use Livewire\Livewire;

it('keeps the ID server inherited when saving an unrelated setting', function () {
    config(['idesk.id_server' => 'first.example.com:21116']);
    Livewire::actingAs(User::factory()->admin()->create())->test(SettingsPage::class)
        ->assertSet('idServer', '')
        ->assertSee('placeholder="first.example.com:21116"', false)
        ->assertSee('readonly value="first.example.com:21116"', false)
        ->set('onlineWindow', 45)
        ->call('save')->assertHasNoErrors();

    config(['idesk.id_server' => 'second.example.com:21116']);
    expect(Setting::get('id_server'))->toBe('')
        ->and(Setting::server('id_server'))->toBe('second.example.com:21116');
});

it('honours explicit ID server settings even when equal to the default until cleared', function () {
    config(['idesk.id_server' => 'first.example.com:21116']);
    Setting::put('id_server', 'first.example.com:21116');
    $component = Livewire::actingAs(User::factory()->admin()->create())->test(SettingsPage::class)
        ->assertSet('idServer', 'first.example.com:21116')
        ->call('save')->assertHasNoErrors();

    config(['idesk.id_server' => 'second.example.com:21116']);
    expect(Setting::server('id_server'))->toBe('first.example.com:21116');
    $component->set('idServer', '  ')->call('save')->assertHasNoErrors()
        ->assertSet('idServer', '')
        ->assertSee('readonly value="second.example.com:21116"', false);
    expect(Setting::server('id_server'))->toBe('second.example.com:21116');
});
