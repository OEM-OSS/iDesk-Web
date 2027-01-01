<?php

use App\Console\Commands\LangCheck;
use App\Livewire\AccountProfile;
use App\Livewire\DeviceList;
use App\Mail\LoginVerificationCode;
use App\Mail\PasswordResetLink;
use App\Mail\TestMessage;
use App\Mail\UserInvitation;
use App\Models\Invitation;
use App\Models\User;
use App\Support\ConsoleLocale;
use Livewire\Livewire;

it('ships and offers only English and Simplified Chinese', function () {
    expect(User::LOCALES)->toBe(['en' => 'English', 'zh' => '简体中文'])
        ->and(array_map('basename', glob(lang_path('*'), GLOB_ONLYDIR)))->toBe(['en', 'zh']);

    $this->get('/login')->assertOk()->assertSee('English')->assertSee('简体中文');
    $this->artisan('lang:check')->assertSuccessful();
});

it('chooses the best supported browser language', function (string $header, string $lang) {
    $this->get('/login', ['Accept-Language' => $header])->assertOk()
        ->assertSee('<html lang="'.$lang.'"', false);
})->with([
    ['zh-CN,zh;q=0.9,en;q=0.8', 'zh'],
    ['zh', 'zh'],
    ['zh-Hans-CN', 'zh'],
    ['fr-FR,zh-Hans;q=0.9,en;q=0.6', 'zh'],
    ['zh-CN;q=0.4,en-US;q=0.9', 'en'],
    ['en-GB', 'en'],
]);

it('uses a supported deployment default when no browser language matches', function () {
    config(['app.locale' => 'zh']);
    $this->get('/login', ['Accept-Language' => 'sv-SE,en;q=0'])->assertSee('<html lang="zh"', false);
    config(['app.locale' => 'de']);
    $this->get('/login', ['Accept-Language' => 'sv-SE'])->assertSee('<html lang="en"', false);

    expect(ConsoleLocale::fromTag('zh_CN'))->toBe('zh')
        ->and(ConsoleLocale::fromTag('en-US'))->toBe('en')
        ->and(ConsoleLocale::fromTag('de'))->toBeNull();
});

it('remembers guest choices and prefers the signed-in account across browsers', function () {
    $this->post('/locale', ['locale' => 'zh'])->assertSessionHas('locale', 'zh');
    $this->get('/login', ['Accept-Language' => 'en'])->assertSee('<html lang="zh"', false);

    $user = User::factory()->create(['locale' => 'en']);
    $this->actingAs($user)->get('/account', ['Accept-Language' => 'zh-CN'])->assertOk()
        ->assertSee('<html lang="en"', false);
    $this->post('/locale', ['locale' => 'zh'], ['Referer' => url('/account')])->assertRedirect(url('/account'));
    expect($user->fresh()->locale)->toBe('zh');
    $this->get('/account', ['Accept-Language' => 'en'])->assertSee('我的账户');
});

it('keeps older Chinese account and session preferences without changing stored data on read', function () {
    $this->withSession(['locale' => 'zh_CN'])->get('/login', ['Accept-Language' => 'en'])
        ->assertOk()->assertSee('<html lang="zh"', false);

    $user = User::factory()->create(['locale' => 'zh_CN']);
    $this->actingAs($user)->withSession(['locale' => 'en'])->get('/account', ['Accept-Language' => 'en'])
        ->assertOk()->assertSee('<html lang="zh"', false);
    Livewire::actingAs($user)->test(AccountProfile::class)->assertSet('locale', 'zh');
    expect($user->fresh()->locale)->toBe('zh_CN');

    $this->post('/locale', ['locale' => 'zh'])->assertSessionHas('locale', 'zh');
    expect($user->fresh()->locale)->toBe('zh');
});

it('ignores retired preferences on read and lets the account switch back to a supported language', function () {
    $user = User::factory()->create(['locale' => 'tr']);
    $this->actingAs($user)->withSession(['locale' => 'de'])
        ->get('/account', ['Accept-Language' => 'zh-CN'])->assertOk()
        ->assertSee('<html lang="zh"', false);
    Livewire::actingAs($user)->test(AccountProfile::class)->assertSet('locale', '');
    expect($user->fresh()->locale)->toBe('tr');

    Livewire::actingAs($user)->test(AccountProfile::class)->set('locale', 'en')->assertHasNoErrors();
    expect($user->fresh()->locale)->toBe('en');
    Livewire::actingAs($user)->test(AccountProfile::class)->set('locale', '')->assertHasNoErrors();
    expect($user->fresh()->locale)->toBeNull();
});

it('refuses retired languages in both menus and never redirects off the host', function () {
    $user = User::factory()->create(['locale' => 'zh']);
    $this->actingAs($user)->post('/locale', ['locale' => 'tr'])->assertSessionHasErrors('locale');
    Livewire::actingAs($user)->test(AccountProfile::class)->set('locale', 'fr')->assertHasErrors('locale');
    expect($user->fresh()->locale)->toBe('zh');

    $this->post('/locale', ['locale' => 'en'], ['Referer' => 'https://evil.example/phish'])
        ->assertRedirect(route('login'));
});

it('rejects ambiguous and off-origin locale return URLs even on validation failure', function () {
    foreach ([
        'https://evil.com\\@localhost/account',
        'https://evil.com@localhost/account',
        'http://evil.com\\@localhost/account',
        'http://evil.com@localhost/account',
        'http://user:pass@localhost/account',
        'http://localhost/account\\settings',
        "http://localhost/account\tsettings",
        '//evil.com',
        'javascript:alert(1)',
        'ftp://localhost/account',
        'https://localhost/account',
        'http://localhost:8080/account',
        'http://localhost:80oops/account',
        'http://localhost//evil.com',
    ] as $referer) {
        $this->post('/locale', ['locale' => 'zh'], ['Referer' => $referer])
            ->assertRedirect(route('login'));
    }

    $this->post('/locale', ['locale' => 'invalid'], ['Referer' => 'http://evil.com\\@localhost/'])
        ->assertSessionHasErrors('locale')->assertRedirect(route('login'));
});

it('rebuilds the locale return URL from the current origin, path and query', function () {
    $path = '/account?tab=devices&search=a%2Fb';
    $this->post('/locale', ['locale' => 'en'], ['Referer' => 'HTTP://LOCALHOST:80'.$path.'#ignored'])
        ->assertRedirect('http://localhost'.$path);
    $this->post('http://localhost:8080/locale', ['locale' => 'zh'], ['Referer' => 'http://localhost:8080'.$path])
        ->assertRedirect('http://localhost:8080'.$path);
});

it('uses matching singular and plural rules in both catalogs', function () {
    expect(LangCheck::pluralForms('en'))->toBe(2)
        ->and(LangCheck::pluralForms('zh'))->toBe(1);

    app()->setLocale('en');
    expect(trans_choice('common.count_devices', 1))->toBe('1 device')
        ->and(trans_choice('common.count_devices', 2))->toBe('2 devices');

    app()->setLocale('zh');
    foreach ([0, 1, 2, 21] as $n) {
        expect(trans_choice('common.count_devices', $n))->toBe("$n 台设备")
            ->and(trans_choice('webclient.n_files', $n))->toBe("$n 个文件")
            ->and(trans_choice('shares.max_viewers_short', $n))->toBe("最多 $n 位观看者");
    }
});

it('localizes validation field names and flash messages in Simplified Chinese', function () {
    app()->setLocale('zh');
    $validator = validator(['email' => 'invalid'], ['email' => 'email']);
    expect($validator->errors()->first('email'))->toBe('邮箱 必须是有效的邮箱地址。')
        ->and(__('messages.devices_recycled', ['count' => 2]))->toBe('已将 2 台设备移到回收站。');

    $user = User::factory()->create(['is_admin' => true, 'locale' => 'zh']);
    Livewire::actingAs($user)->test(DeviceList::class)
        ->call('create')
        ->call('save')
        ->assertHasErrors(['formRustdeskId' => 'required'])
        ->assertSee('iDesk ID 不能为空。')
        ->assertDontSee('form rustdesk id');
});

it('sends the selected catalog to both the web client and guest sharing', function (string $locale) {
    $messages = require lang_path($locale.'/webclient.php');
    $this->withSession(['locale' => $locale])->get('/s')->assertOk()
        ->assertSee('<html lang="'.$locale.'"', false)->assertViewHas('messages', $messages);

    $user = User::factory()->create(['locale' => $locale]);
    $this->actingAs($user)->get('/webclient')->assertOk()
        ->assertSee('<html lang="'.$locale.'"', false)
        ->assertSee('<title>iDesk '.__('common.web_client').'</title>', false)
        ->assertViewHas('messages', $messages);
})->with(['en', 'zh']);

it('renders email subjects, text and HTML language in the active catalog', function (string $locale) {
    app()->setLocale($locale);
    $user = User::factory()->create();
    $invitation = new Invitation(['username' => 'guest', 'expires_at' => now()->addDay()]);
    $zh = $locale === 'zh';
    $mails = [
        [new TestMessage, $zh ? '测试消息' : 'test message', $zh ? '你的邮件设置可以正常工作。' : 'Your mail settings work.'],
        [new LoginVerificationCode('123456', 'guest'), $zh ? '登录验证码' : 'sign-in code', $zh ? '你的登录验证码' : 'Your sign-in code'],
        [new PasswordResetLink($user, 'https://example.test/reset', 60), $zh ? '重置你的' : 'Reset your', $zh ? '重置你的密码' : 'Reset your password'],
        [new UserInvitation($invitation, 'https://example.test/invite', 'Admin'), $zh ? '你受邀加入' : 'You have been invited', $zh ? '接受邀请' : 'Accept invitation'],
    ];
    foreach ($mails as [$mail, $subject, $body]) {
        expect($mail->envelope()->subject)->toContain($subject);
        expect($mail->render())->toContain('<html lang="'.$locale.'">', $body);
    }
})->with(['en', 'zh']);
