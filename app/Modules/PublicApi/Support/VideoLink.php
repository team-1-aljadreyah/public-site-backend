<?php

declare(strict_types=1);

namespace App\Modules\PublicApi\Support;

/**
 * Which video links may reach the site (CMS decisions C22, C34, C101):
 *
 * - Rumble: the verified embed address https://rumble.com/embed/v…/ (and its page link).
 * - Facebook: only the office's own page, stored as https://www.facebook.com/…:
 *     https://www.facebook.com/<office page>/videos/<digits>      always (the page is in the URL)
 *     https://www.facebook.com/reel/<digits>                      only with SITE_FACEBOOK_REELS=true:
 *     https://www.facebook.com/watch/?v=<digits>                  only with SITE_FACEBOOK_REELS=true:
 *       these don't name their page, so their owner can't be checked from the URL alone.
 *   Host exactly www.facebook.com, digits-only ids, no other query string. fb.watch, m./web. hosts,
 *   /share/… (redirects to content we can't see) and every look-alike are refused.
 * - YouTube and everything else: refused.
 */
final class VideoLink
{
    /** @return array{platform: 'rumble', url: string, embedUrl: string, rumbleId: string}|null */
    public static function rumble(?string $embedUrl, ?string $pageUrl): ?array
    {
        if (! is_string($embedUrl) || ! preg_match('#^https://rumble\.com/embed/(v[a-z0-9]{1,20})/?$#i', $embedUrl, $m)) {
            return null;
        }
        $page = is_string($pageUrl) && preg_match('#^https://(www\.)?rumble\.com/v[a-z0-9]{1,20}-[a-z0-9-]{0,200}\.html$#i', $pageUrl) ? $pageUrl : null;

        return [
            'platform' => 'rumble',
            'url' => $page ?? "https://rumble.com/embed/{$m[1]}/",
            'embedUrl' => "https://rumble.com/embed/{$m[1]}/",
            'rumbleId' => $m[1],
        ];
    }

    /** @return array{platform: 'facebook', url: string}|null */
    public static function facebook(?string $url): ?array
    {
        if (! is_string($url) || ! preg_match('#^https://www\.facebook\.com/([^?\#\s]+?)/?$#', $url, $m)) {
            return null;
        }
        $path = $m[1];

        if (preg_match('#^([A-Za-z0-9.]{1,100})/videos/(\d{1,25})$#', $path, $v)) {
            $pages = array_filter(array_map(
                static fn (string $p): string => strtolower(trim($p)),
                explode(',', (string) config('site.facebook_pages', ''))
            ));

            return in_array(strtolower($v[1]), $pages, true)
                ? ['platform' => 'facebook', 'url' => "https://www.facebook.com/{$v[1]}/videos/{$v[2]}"]
                : null;
        }

        if (preg_match('#^reel/(\d{1,25})$#', $path, $r) && (bool) config('site.facebook_reels', false)) {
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
        if (is_string($url) && preg_match('#^https://www\.facebook\.com/watch/?\?v=(\d{1,25})$#', $url, $m)) {
            return (bool) config('site.facebook_reels', false)
                ? ['platform' => 'facebook', 'url' => "https://www.facebook.com/watch/?v={$m[1]}"]
                : null;
        }

        return self::facebook($url);
    }
}
