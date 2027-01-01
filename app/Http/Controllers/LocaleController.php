<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * POST /locale: the language menu in the top bar and on the sign-in page.
 *
 * The choice is kept in the session (so it works before signing in and carries
 * over the login) and, for a signed-in user, saved on the account like the
 * theme, so it holds in every browser.
 */
class LocaleController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $back = $this->returnUrl($request);
        try {
            $validated = $request->validate([
                'locale' => ['required', 'string', Rule::in(array_keys(User::LOCALES))],
            ]);
        } catch (ValidationException $e) {
            // Validation redirects must use the same safe destination.
            throw $e->redirectTo($back);
        }

        $request->session()->put('locale', $validated['locale']);
        $request->user()?->forceFill(['locale' => $validated['locale']])->save();

        return redirect()->to($back);
    }

    private function returnUrl(Request $request): string
    {
        $referer = $request->headers->get('referer');
        if (! is_string($referer) || preg_match('~[\\\\@\x00-\x20\x7f]~', $referer)
            || ! preg_match('~\A(https?://[^/?#]+)(/[^?#]*)(\?[^#]*)?(?:#.*)?\z~i', $referer, $parts)) {
            return route('login');
        }

        // Compare the entire authority, allowing an explicit default port.
        $origin = $request->getSchemeAndHttpHost();
        $withPort = $request->getScheme().'://'.$request->getHost().':'.$request->getPort();
        if (strcasecmp($parts[1], $origin) !== 0 && strcasecmp($parts[1], $withPort) !== 0) {
            return route('login');
        }

        $path = $parts[2];
        if (str_starts_with($path, '//')) {
            return route('login');
        }

        return $origin.$path.($parts[3] ?? '');
    }
}
