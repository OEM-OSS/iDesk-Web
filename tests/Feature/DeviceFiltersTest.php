<?php

use App\Livewire\DeviceList;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\User;
use Livewire\Livewire;

it('filters by first registration and includes the 24-hour boundary', function () {
    $this->travelTo(now()->startOfSecond()->addMilliseconds(500));
    $user = User::create(['username' => 'admin', 'password' => 'test', 'is_admin' => true]);
    Device::withoutEvents(function () {
        foreach (['new' => now()->subHour(), 'boundary' => now()->subHours(24), 'old' => now()->subHours(24)->subSecond(), 'future' => now()->addSecond()] as $id => $date) {
            $device = new Device(['rustdesk_id' => $id, 'uuid' => $id, 'status' => 'active', 'last_online_at' => now()]);
            $device->created_at = $date;
            $device->save();
        }
    });
    $this->actingAs($user);
    Livewire::test(DeviceList::class)->call('toggleNewDevices')
        ->assertSet('newOnly', true)
        ->assertViewHas('devices', fn ($rows) => $rows->pluck('rustdesk_id')->sort()->values()->all() === ['boundary', 'new'])
        ->assertViewHas('newCount', 2)
        ->assertSee(__('devices.add_device'))
        ->assertSee(__('devices.new_device_badge'))
        ->call('resetFilters')->assertSet('newOnly', false)
        ->call('toggleNewDevices')->call('filterByChip', 'online')->assertSet('newOnly', true)
        ->call('filterByChip', 'all')->assertSet('newOnly', false);
    expect(Device::where('rustdesk_id', 'boundary')->first()->isNewlyRegistered())->toBeTrue();
    expect(Device::where('rustdesk_id', 'old')->first()->isNewlyRegistered())->toBeFalse();
});

it('combines no-group, recent, owner and presence filters without widening visibility', function () {
    $this->travelTo(now()->startOfSecond());
    $viewer = User::create(['username' => 'viewer', 'password' => 'test']);
    $group = DeviceGroup::create(['name' => 'Customer']);
    Device::withoutEvents(function () use ($viewer, $group) {
        foreach ([['mine', null, $viewer->id], ['grouped', $group->id, $viewer->id], ['hidden', null, null]] as [$id, $gid, $uid]) {
            Device::create(['rustdesk_id' => $id, 'uuid' => $id, 'status' => 'active', 'user_id' => $uid, 'device_group_id' => $gid, 'last_online_at' => now()]);
        }
    });
    $this->actingAs($viewer);
    $list = Livewire::test(DeviceList::class)->set('selected', ['999'])->set('group', -1)
        ->assertSet('selected', [])->set('selected', ['999'])->call('toggleNewDevices')
        ->assertSet('selected', [])->set('status', 'online')
        ->assertViewHas('newCount', 2)
        ->assertViewHas('devices', fn ($rows) => $rows->pluck('rustdesk_id')->all() === ['mine']);
    $list->call('selectPage')->assertSet('selected', [(string) Device::where('rustdesk_id', 'mine')->value('id')]);
    $list->call('exportCsv')->assertFileDownloaded('devices.csv');
    $content = $list->effects['download']['content'];
    expect(base64_decode($content, true) ?: $content)->toContain('mine')->not->toContain('grouped')->not->toContain('hidden');
});

it('keeps pending devices out of new registrations and the new filter out of the recycle bin', function () {
    $admin = User::create(['username' => 'admin', 'password' => 'test', 'is_admin' => true]);
    Device::withoutEvents(function () {
        Device::create(['rustdesk_id' => 'visible', 'uuid' => '1', 'status' => 'active']);
        Device::create(['rustdesk_id' => 'waiting', 'uuid' => '2', 'status' => 'pending']);
        $old = new Device(['rustdesk_id' => 'removed', 'uuid' => '3', 'status' => 'active']);
        $old->created_at = now()->subDays(2);
        $old->save();
        $old->delete();
    });
    Livewire::actingAs($admin)->test(DeviceList::class)
        ->call('toggleNewDevices')->assertViewHas('newCount', 1)
        ->assertViewHas('devices', fn ($rows) => $rows->pluck('rustdesk_id')->all() === ['visible'])
        ->set('trashed', true)
        ->assertViewHas('devices', fn ($rows) => $rows->pluck('rustdesk_id')->all() === ['removed'])
        ->call('toggleNewDevices')->assertSet('trashed', false)->assertSet('newOnly', true)
        ->assertViewHas('devices', fn ($rows) => $rows->pluck('rustdesk_id')->all() === ['visible']);
});

it('hides the new devices chip while nothing is new', function () {
    $user = User::create(['username' => 'admin', 'password' => 'test', 'is_admin' => true]);
    Device::withoutEvents(function () {
        $device = new Device(['rustdesk_id' => 'old', 'uuid' => 'old', 'status' => 'active']);
        $device->created_at = now()->subDays(3);
        $device->save();
    });
    $this->actingAs($user);
    Livewire::test(DeviceList::class)
        ->assertViewHas('newCount', 0)
        ->assertDontSee(__('devices.new_last_24_hours'))
        ->assertDontSeeHtml('ri-sparkling-line');
});

it('translates every new device filter label in all supported locales', function () {
    foreach (array_keys(User::LOCALES) as $locale) {
        $messages = require base_path('lang/'.$locale.'/devices.php');
        foreach (['new_last_24_hours', 'registered_last_24_hours', 'new_device_badge', 'no_group'] as $key) {
            expect($messages)->toHaveKey($key);
            expect(trim($messages[$key]))->not->toBe('');
        }
    }
});
