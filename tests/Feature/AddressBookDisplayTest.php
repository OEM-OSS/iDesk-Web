<?php

use App\Livewire\AddressBookManager;
use App\Models\AddressBook;
use App\Models\AddressBookRule;
use App\Models\User;
use Livewire\Livewire;

it('translates only the default personal title and keeps stored names intact', function () {
    $viewer = User::factory()->create(['locale' => 'zh']);
    $personal = AddressBook::personalFor($viewer);
    $shared = AddressBook::create([
        'name' => 'My address book', 'owner_user_id' => User::factory()->create()->id, 'is_personal' => false,
    ]);
    $shared->rules()->create(['subject_type' => 'everyone', 'permission' => AddressBookRule::PERM_READ_WRITE]);

    app()->setLocale('zh');
    Livewire::actingAs($viewer)->test(AddressBookManager::class)
        ->assertSee('我的地址簿')
        ->call('selectBook', $shared->id)
        ->assertSee('My address book')
        ->assertSee('读写')->assertDontSee('Read/Write');

    expect($personal->fresh()->name)->toBe('My address book')
        ->and($personal->toArray()['name'])->toBe('My address book');
    $personal->name = 'My own contacts';
    expect($personal->displayName())->toBe('My own contacts');
});
