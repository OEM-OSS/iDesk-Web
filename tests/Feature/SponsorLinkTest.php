<?php

use App\Models\User;

it('keeps the sign-in footer local without a license link', function () {
    $this->get('/login')->assertOk()
        ->assertSee(__('nav.auth_footer', ['year' => now()->year]))
        ->assertDontSee(__('nav.about_license'))
        ->assertDontSee('idesk-license.txt', false)
        ->assertDontSee('github.com', false);
});

it('shows no repository, sponsor or unconfigured release links', function (bool $admin) {
    $user = $admin ? User::factory()->admin()->create() : User::factory()->create();

    $this->actingAs($user)->get('/')
        ->assertOk()
        ->assertDontSee('github.com', false)
        ->assertDontSee(__('nav.about_license'))
        ->assertDontSee('idesk-license.txt', false)
        ->assertDontSee('Release notes for')
        ->assertDontSee('https://cortendesk.com/sponsor', false);
})->with(['admin' => true, 'regular user' => false]);
