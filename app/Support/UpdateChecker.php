<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Optional update notices from published iDesk Web releases. */
class UpdateChecker
{
    private const CACHE_KEY = 'idesk.latest_release_tag';

    private const RELEASES = 'https://github.com/OEM-OSS/iDesk-Web/releases';

    private const LATEST_URL = 'https://api.github.com/repos/OEM-OSS/iDesk-Web/releases/latest';

    // A numeric version alone cannot tell us whether its tag included "v".
    public static function releaseNotesUrl(string $version): string
    {
        $tag = self::latestTag();

        return $tag !== null && ltrim($tag, 'v') === ltrim($version, 'v')
            ? self::RELEASES.'/tag/'.$tag
            : self::RELEASES;
    }

    public static function enabled(): bool
    {
        return (bool) config('idesk.update_check', false) && BuildInfo::comparable();
    }

    /** The newer version string if an upgrade is available, else null. */
    public static function upgradeAvailable(): ?string
    {
        $current = (string) config('idesk.build_version');
        $latest = self::latestVersion();

        if (! $current || ! $latest) {
            return null;
        }

        return version_compare($latest, $current, '>') ? $latest : null;
    }

    public static function latestVersion(): ?string
    {
        $tag = self::latestTag();

        return $tag === null ? null : ltrim($tag, 'v');
    }

    /**
     * Preserve the actual tag for release links. Cache failures too so an
     * offline console does not wait for GitHub again on every page load.
     */
    private static function latestTag(): ?string
    {
        if (! self::enabled()) {
            return null;
        }

        $tag = Cache::remember(self::CACHE_KEY, now()->addHours(6), static function (): string {
            try {
                $resp = Http::acceptJson()->withUserAgent('iDesk-Web')->timeout(4)->get(self::LATEST_URL);
                if (! $resp->ok() || $resp->json('draft') || $resp->json('prerelease')) {
                    return '';
                }

                $tag = $resp->json('tag_name');

                return is_string($tag) ? $tag : '';
            } catch (\Throwable) {
                return '';
            }
        });

        return is_string($tag) && preg_match('/\Av?\d+\.\d+\.\d+\z/', $tag) ? $tag : null;
    }
}
