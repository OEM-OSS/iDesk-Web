<?php

use App\Models\User;

it('directs every signed-in user to iDesk Web feedback', function (bool $admin) {
    $user = $admin ? User::factory()->admin()->create() : User::factory()->create();

    $this->actingAs($user)->get('/')
        ->assertOk()
        ->assertSee('https://github.com/OEM-OSS/iDesk-Web/issues', false)
        ->assertSee(__('nav.feedback'))
        ->assertDontSee('https://cortendesk.com/sponsor', false);
})->with(['admin' => true, 'regular user' => false]);
