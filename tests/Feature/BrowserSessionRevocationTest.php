<?php

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;

it('rejects a previously valid browser session after force logout and accepts a new login', function (string $driver) {
    $dir = sys_get_temp_dir().'/idesk-session-'.bin2hex(random_bytes(8));
    File::makeDirectory($dir, 0700);
    try {
        config(['session.driver' => $driver, 'session.files' => $dir]);
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        Auth::forgetGuards();
        $user = User::factory()->admin()->create();
        $user->revokeAllAccess();
        Auth::guard('web')->login($user);
        $session = app('session')->driver();
        $id = $session->getId();
        $session->save();
        if ($driver === 'file') {
            expect($dir.'/'.$id)->toBeFile();
        }
        Auth::forgetGuards();
        $this->withCookie($session->getName(), $id)->get(route('overview'))->assertOk();
        $this->assertAuthenticatedAs($user);

        // A different request revokes access. File data and the old cookie
        // still exist, so only the account version can reject this browser.
        $user->fresh()->revokeAllAccess();
        Auth::forgetGuards();
        $this->withCookie($session->getName(), $id)->get(route('overview'))->assertRedirect(route('login'));
        $this->assertGuest();

        Auth::forgetGuards();
        Auth::guard('web')->login($user->fresh());
        expect($session->get(User::BROWSER_SESSION))->toBe($user->fresh()->browser_session_version);
        $session->save();
        Auth::forgetGuards();
        $this->withCookie($session->getName(), $session->getId())->get(route('overview'))->assertOk();
    } finally {
        File::deleteDirectory($dir);
    }
})->with(['file', 'database']);

it('refuses a pending sign-in challenge issued before revocation', function () {
    $user = User::factory()->create();
    $this->withSession(['email_verify' => [
        'user_id' => $user->id, 'at' => now()->timestamp, 'remember' => false,
        User::BROWSER_SESSION => $user->browser_session_version,
    ]]);
    $user->revokeAllAccess();
    $this->get(route('login.email'))->assertRedirect(route('login'));
});
