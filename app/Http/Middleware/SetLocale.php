<?php

namespace App\Http\Middleware;

use App\Support\ConsoleLocale;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\AcceptHeader;
use Symfony\Component\HttpFoundation\Response;

/** Ignore retired account and session choices without rewriting user data. */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $locale = ConsoleLocale::fromTag($request->user()?->locale)
            ?? ConsoleLocale::fromTag($request->hasSession() ? $request->session()->get('locale') : null)
            ?? $this->browserLocale($request)
            ?? ConsoleLocale::fromTag(config('app.locale'))
            ?? 'en';

        app()->setLocale($locale);
        Carbon::setLocale($locale);

        return $next($request);
    }

    private function browserLocale(Request $request): ?string
    {
        // AcceptHeader orders preferences by quality. A zero weight excludes a language.
        foreach (AcceptHeader::fromString($request->header('Accept-Language'))->all() as $item) {
            if ($item->getQuality() > 0 && ($locale = ConsoleLocale::fromTag($item->getValue())) !== null) {
                return $locale;
            }
        }

        return null;
    }
}
