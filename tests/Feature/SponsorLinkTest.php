<?php

use App\Models\User;

it('keeps the sign-in footer local without a license link', function () {
    $this->get('/login')->assertOk()
        ->assertSee(__('nav.auth_footer', ['year' => now()->year]))
        ->assertDontSee('AGPL-3.0', false)
        ->assertDontSee('nav.about_license', false)
        ->assertDontSee('idesk-license.txt', false)
        ->assertDontSee('github.com', false)
        ->assertDontSee('OEM-OSS', false);
});

it('shows no about dialog, repository, sponsor or release links', function (bool $admin) {
    $user = $admin ? User::factory()->admin()->create() : User::factory()->create();

    $this->actingAs($user)->get('/')
        ->assertOk()
        ->assertDontSee('id="rd-about"', false)
        ->assertDontSee('data-bs-target="#rd-about"', false)
        ->assertDontSee('github.com', false)
        ->assertDontSee('OEM-OSS', false)
        ->assertDontSee('Marc Pope')
        ->assertDontSee('CortenDesk')
        ->assertDontSee('AGPL-3.0', false)
        ->assertDontSee('nav.about_license', false)
        ->assertDontSee('idesk-license.txt', false)
        ->assertDontSee('Release notes for')
        ->assertDontSee('https://cortendesk.com/sponsor', false);
})->with(['admin' => true, 'regular user' => false]);

it('does not publish installation metadata or unused endpoints', function (string $path) {
    $this->get($path)->assertNotFound();
})->with([
    '/up', '/idesk-license.txt', '/assets/fonts/figtree/OFL.txt',
    '/assets/vendor/apexcharts/LICENSE', '/assets/vendor/bootstrap/LICENSE', '/assets/vendor/remixicon/LICENSE',
]);

it('keeps public pages and static sources free of repository and framework references', function () {
    $pattern = '~github\.com/|OEM-OSS|CortenDesk|AGPL-3\.0|idesk-license\.txt|Laravel|LEGAL\.txt~i';
    foreach (['/login', '/s'] as $page) {
        expect($this->get($page)->assertOk()->getContent())->not->toMatch($pattern);
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(public_path('assets'))) as $file) {
        if ($file->isFile() && in_array($file->getExtension(), ['css', 'js', 'svg'], true)) {
            expect(file_get_contents($file->getPathname()))->not->toMatch($pattern);
        }
    }
});
