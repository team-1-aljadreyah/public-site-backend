<?php

declare(strict_types=1);

namespace App\Modules\PublicApi\Support;

use App\Modules\PublicApi\FacebookPages;

/**
 * Which video links may reach the site (CMS decisions C22, C34, C101):
 *
 * - Rumble: the verified embed address https://rumble.com/embed/v…/ (and its page link).
 * - Facebook: only the office's own page, stored as https://www.facebook.com/…:
 *     https://www.facebook.com/<office page>/videos/<digits>      always (the page is in the URL)
 *     https://www.facebook.com/reel/<digits>                      only with SITE_FACEBOOK_REELS=true:
 *     https://www.facebook.com/watch/?v=<digits>                  only with SITE_FACEBOOK_REELS=true:
 *       these don't name their page, so their owner can't be checked from the URL alone.
 *   Host www.facebook.com (m./web. accepted, served as www), digits-only ids, query strings dropped.
 *   fb.watch and /share/v|r/… (redirects to content whose page we can't see) and every look-alike
 *   are refused: the team decides (docs/backend.md §7).
 * - YouTube and everything else: refused.
 */
final class VideoLink
{
    /** @return array{platform: 'rumble', url: string, embedUrl: string, rumbleId: string}|null */
    public static function rumble(?string $embedUrl, ?string $pageUrl): ?array
    {
        if (! is_string($embedUrl) || ! preg_match('#^https://rumble\.com/embed/(v[a-z0-9]{1,20})/?\z#i', $embedUrl, $m)) {
            return null;
        }
        // The stored page link is never passed through: it is rebuilt from its checked path on
        // https://rumble.com. Userinfo ("x@"), a backslash, a query or a fragment don't match.
        $page = is_string($pageUrl) && preg_match('#^https://(?:www\.)?rumble\.com/(v[a-z0-9]{1,20}-[a-z0-9-]{0,200}\.html)\z#i', $pageUrl, $p)
            ? "https://rumble.com/{$p[1]}"
            : null;

        return [
            'platform' => 'rumble',
            'url' => $page ?? "https://rumble.com/embed/{$m[1]}/",
            'embedUrl' => "https://rumble.com/embed/{$m[1]}/",
            'rumbleId' => $m[1],
        ];
    }

    /**
     * The office page's videos and (if allowed) reels, as the CMS stores them on www.facebook.com.
     * Tracking query strings are dropped (the id is in the path); the page is always checked.
     *
     * @return array{platform: 'facebook', url: string}|null
     */
    public static function facebook(?string $url): ?array
    {
        if (! is_string($url) || ! preg_match('#^https://(?:www|m|web)\.facebook\.com/([^?\#\s]+?)/?(?:\?[^\#\s]*)?\z#', $url, $m)) {
            return null;
        }
        $path = $m[1];

        // /<page>/videos/<digits>, or /<page>/videos/<title>/<digits> (the CMS accepts both).
        if (preg_match('#^([A-Za-z0-9.]{1,100})/videos/(?:[\w.-]{1,200}/)?(\d{1,25})\z#', $path, $v)) {
            // The office's page: from the CMS's social menu and/or SITE_FACEBOOK_PAGES.
            return in_array(strtolower($v[1]), app(FacebookPages::class)->all(), true)
                ? ['platform' => 'facebook', 'url' => "https://www.facebook.com/{$v[1]}/videos/{$v[2]}"]
                : null;
        }

        if (preg_match('#^reel/(\d{1,25})\z#', $path, $r) && (bool) config('site.facebook_reels', false)) {
            return ['platform' => 'facebook', 'url' => "https://www.facebook.com/reel/{$r[1]}"];
        }

        return null;
    }

    /**
     * Like facebook(), plus https://www.facebook.com/watch/?v=<digits>, which (like a reel) doesn't name
     * its page: accepted only with SITE_FACEBOOK_REELS=true. fb.watch and /share/… links are redirects
     * to content we can't see, so they are never accepted.
     *
     * @return array{platform: 'facebook', url: string}|null
     */
    public static function facebookAny(?string $url): ?array
    {
        // /watch/?v=<digits>, other query parameters (tracking) dropped.
        if (is_string($url) && preg_match('#^https://(?:www|m|web)\.facebook\.com/watch/?\?(?:[^\#\s]*&)?v=(\d{1,25})(?:&[^\#\s]*)?\z#', $url, $m)) {
            return (bool) config('site.facebook_reels', false)
                ? ['platform' => 'facebook', 'url' => "https://www.facebook.com/watch/?v={$m[1]}"]
                : null;
        }

        return self::facebook($url);
    }
}
