<?php

declare(strict_types=1);

namespace App\Modules\PublicApi;

/**
 * The office's own Facebook page(s), whose videos may be shown: the Facebook link in the CMS's live
 * "social" menu (so nobody has to set anything), plus SITE_FACEBOOK_PAGES (optional: a second page, or
 * the page's number as Facebook uses it in some video links). Lower case, read once per request.
 */
final class FacebookPages
{
    /** Facebook paths that are not a page name. */
    private const NOT_PAGES = ['profile.php', 'watch', 'reel', 'reels', 'share', 'groups', 'events', 'pages',
        'people', 'videos', 'story.php', 'permalink.php', 'photo.php', 'login', 'home.php', 'hashtag', 'search'];

    /** @var list<string>|null */
    private ?array $pages = null;

    public function __construct(private readonly SiteRepository $site) {}

    /** @return list<string> */
    public function all(): array
    {
        if ($this->pages !== null) {
            return $this->pages;
        }
        $pages = array_map(static fn (string $p): string => trim($p), explode(',', (string) config('site.facebook_pages', '')));
        foreach ($this->site->social(now()) as $account) {
            if ($account['platform'] === 'facebook' && ($page = self::fromUrl($account['url'])) !== null) {
                $pages[] = $page;
            }
        }

        return $this->pages = array_values(array_unique(array_filter(
            array_map('strtolower', $pages),
            static fn (string $p): bool => preg_match('/^[a-z0-9.]{1,100}$/', $p) === 1 && ! in_array($p, self::NOT_PAGES, true)
        )));
    }

    /** https://www.facebook.com/<page> or …/profile.php?id=<digits> → the page name or number. */
    public static function fromUrl(string $url): ?string
    {
        if (preg_match('#^https://(?:www\.|m\.|web\.)?facebook\.com/profile\.php\?id=(\d{1,25})$#i', $url, $m)) {
            return $m[1];
        }
        if (preg_match('#^https://(?:www\.|m\.|web\.)?facebook\.com/([A-Za-z0-9.]{1,100})/?(?:\?[^\#\s]*)?$#i', $url, $m)) {
            $page = strtolower($m[1]);

            return in_array($page, self::NOT_PAGES, true) ? null : $page;
        }

        return null;
    }
}
