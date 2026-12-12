<?php

declare(strict_types=1);

namespace App\Modules\PublicApi;

use App\Modules\Cms\CmsFeatures;
use App\Modules\Cms\CmsTables;
use App\Modules\Cms\PublicVisibility as V;
use App\Modules\ContentFiles\ContentFiles;
use App\Modules\PublicApi\Support\Safe;
use App\Modules\PublicApi\Support\Text;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * What the CMS manages since its v2 upgrade and our content/ files used to hold: site settings,
 * SEO defaults, redirects, the government programme and the info pages (citizen affairs, FAQ,
 * For the Media, accessibility). On a v1 CMS each method returns its empty value.
 *
 * Everything is whitelisted field by field: unknown keys are dropped, text is plain text,
 * e-mail/phone/URL values are checked, and media ids come back as null (DevOps checklist: the
 * public-media view).
 */
final class CmsExtrasRepository
{
    /** API page key => info_documents.doc_key */
    public const INFO_PAGES = ['citizen-affairs' => 'citizenPage', 'faq' => 'faq', 'media-kit' => 'mediaKit', 'accessibility' => 'accessibility'];

    private const CHANNEL_KEYS = ['email', 'hotline', 'whatsapp', 'visit'];

    private const FAQ_TOPICS = ['petitions', 'media', 'documents', 'site'];

    private const PHONE = '/^\+?[0-9 ]{6,20}$/';

    public function __construct(
        private readonly CmsFeatures $features,
        private readonly ContentRepository $content,
        private readonly MediaLibrary $media,
    ) {}

    // ------------------------------------------------------------------ settings (view, 4 groups)

    /** @return array{identity: array, contact: array, languages: array, maintenance: array} */
    public function settings(): array
    {
        $groups = [];
        if ($this->features->settings()) {
            foreach (V::db()->table(CmsTables::SETTINGS_VIEW)->get(['group_key', 'value_json']) as $row) {
                // The view only has these groups; checked again here (defence in depth).
                if (in_array($row->group_key, CmsTables::SETTINGS_GROUPS, true)) {
                    $groups[$row->group_key] = (array) Text::json($row->value_json, []);
                }
            }
        }

        $identity = $groups['identity'] ?? [];
        $contact = $groups['contact'] ?? [];
        $languages = $groups['languages'] ?? [];
        $maintenance = $groups['maintenance'] ?? [];

        $order = array_values(array_intersect(Text::strs($languages['order'] ?? Text::LANGS), Text::LANGS));
        $order = array_values(array_unique([...$order, ...Text::LANGS]));
        $enabled = array_values(array_intersect($order, Text::strs($languages['enabled'] ?? Text::LANGS)));
        if (! in_array('ar', $enabled, true)) {
            array_unshift($enabled, 'ar'); // Arabic is the original: always on.
        }

        $reason = is_string($maintenance['reason'] ?? null) ? trim($maintenance['reason']) : '';

        return [
            'identity' => [
                'siteName' => $this->l($identity['siteName'] ?? null),
                'officeName' => $this->l($identity['officeName'] ?? null),
                'footer' => $this->l($identity['footer'] ?? null),
                'copyright' => $this->l($identity['copyright'] ?? null),
            ],
            'contact' => [
                'email' => $this->email($contact['email'] ?? null),
                'phone' => $this->phone($contact['phone'] ?? null),
                'address' => $this->l($contact['address'] ?? null),
            ],
            'languages' => ['order' => $order, 'enabled' => $enabled],
            'maintenance' => [
                'enabled' => (bool) ($maintenance['on'] ?? false),
                'message' => $reason !== '' ? mb_substr($reason, 0, 500) : null,
                'until' => is_string($maintenance['until'] ?? null) ? $this->isoOrNull($maintenance['until']) : null,
            ],
        ];
    }

    // ------------------------------------------------------------------ SEO and redirects

    /** @return array{titleTemplate: array, defaultDescription: array, shareImage: null, sitemapExcluded: list<string>} */
    public function seo(): array
    {
        $row = $this->features->seo()
            ? V::db()->table('seo_settings')->orderBy('id')->first(['title_template_json', 'description_json', 'share_image_id', 'sitemap_excluded_json'])
            : null;

        return [
            // CMS placeholders: {title} (the page) and {site} (identity.siteName).
            'titleTemplate' => $this->l(Text::json($row?->title_template_json, [])),
            'defaultDescription' => $this->l(Text::json($row?->description_json, [])),
            // A media library image (through the public-media view only); null without it.
            'shareImage' => is_string($row?->share_image_id) ? $this->media->image($row->share_image_id) : null,
            'sitemapExcluded' => array_values(array_intersect(
                Text::strs(Text::json($row?->sitemap_excluded_json, [])),
                SiteRepository::SECTIONS,
            )),
        ];
    }

    /**
     * First path segments (after an optional /{lang}) that are real pages of the site: a redirect
     * from them would hide the page (the petitions or contact form most of all), so it is dropped.
     */
    public const RESERVED_PATHS = [...SiteRepository::SECTIONS, 'petitions', 'contact', 'social',
        'citizen-affairs', 'faq', 'media-kit', 'accessibility', 'api', '_next', 'cdn-cgi', 'sitemap.xml', 'robots.txt',
        // Hosting and browser files: Cloudflare Pages' own rule files, well-known URIs, the icon.
        '.well-known', 'favicon.ico', '_headers', '_redirects'];

    /** A plain site path: segments of letters, digits and . _ ~ % - (no *, :, ?, #, //, \, . or .. segments). */
    private const REDIRECT_PATH = '#^/(?:[A-Za-z0-9._~%-]+(?:/[A-Za-z0-9._~%-]+)*/?)?\z#';

    /**
     * Redirects for the site's _redirects file (Cloudflare Pages). The CMS accepts more than we do;
     * every rule must pass all of these or it is dropped:
     * - from: a plain site path; not "/", not a language root, not a real page (RESERVED_PATHS or a
     *   content/pages file), no wildcard (*), no placeholder (:name), no query;
     * - to: a plain site path (a query is allowed), or https:// to a host in SITE_REDIRECT_HOSTS
     *   (the public site's own host by default); never "//host", "/\host", http://, *, :name;
     * - status 301 or 302; from ≠ to.
     *
     * @return list<array{from: string, to: string, status: int}>
     */
    public function redirects(): array
    {
        if (! $this->features->seo()) {
            return [];
        }

        $out = [];
        foreach (V::db()->table('seo_redirects')->orderBy('from_path')->limit(5000)->get(['from_path', 'to_path', 'code']) as $row) {
            $from = self::redirectFrom($row->from_path);
            $to = self::redirectTo($row->to_path);
            $status = (int) $row->code;
            if ($from === null || $to === null || $from === $to || ! in_array($status, [301, 302], true)) {
                continue;
            }
            $out[] = ['from' => $from, 'to' => $to, 'status' => $status];
        }

        return $out;
    }

    public static function redirectFrom(mixed $value): ?string
    {
        $path = is_string($value) ? trim(Safe::visible($value)) : null;
        if ($path === null || strlen($path) > 500 || ! self::plainPath($path)) {
            return null;
        }
        $segments = array_values(array_filter(explode('/', strtolower(self::decoded($path))), static fn (string $s): bool => $s !== ''));
        if (isset($segments[0]) && in_array($segments[0], Text::LANGS, true)) {
            array_shift($segments);
        }
        $first = $segments[0] ?? null;
        if ($first === null || in_array($first, self::RESERVED_PATHS, true) || in_array($first, self::pageFiles(), true)) {
            return null; // the home page, a language root, or a real page
        }

        return $path;
    }

    public static function redirectTo(mixed $value): ?string
    {
        $to = is_string($value) ? trim(Safe::visible($value)) : null;
        if ($to === null || strlen($to) > 1000) {
            return null;
        }
        if (str_starts_with($to, '/')) {
            $path = (string) strtok($to, '?');
            $query = str_contains($to, '?') ? substr($to, strlen($path) + 1) : '';

            return self::plainPath($path) && preg_match('#^[A-Za-z0-9._~%=&+-]*\z#', $query) ? $to : null;
        }
        $url = Safe::httpsUrl($to);
        if ($url === null || preg_match('#[*\\\\]|/:[A-Za-z]|@#', substr($url, 8))) {
            return null;
        }
        $urlPath = (string) parse_url($url, PHP_URL_PATH);
        if ($urlPath !== '' && (! self::plainPath($urlPath) && $urlPath !== '/')) {
            return null; // dot segments (raw or encoded) and the rest of the path rules apply off-site too
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return in_array($host, self::redirectHosts(), true) ? $url : null;
    }

    /** REDIRECT_PATH, also once %-decoded: no "..", "//", "\\", "*" or ":" hidden as %2e%2e, %2f, %5c, %2a, %3a. */
    private static function plainPath(string $path): bool
    {
        $decoded = self::decoded($path);

        return preg_match(self::REDIRECT_PATH, $path) === 1 && ! str_contains($decoded, '..')
            && ! self::dotSegment($path) && ! self::dotSegment($decoded)
            && ! preg_match('#//|[\\\\*:\s<>"\'`%]#', $decoded) && mb_check_encoding($decoded, 'UTF-8');
    }

    /** Percent-decoded until stable (at most 3 times), so %2e and %252e count like a raw ".". */
    private static function decoded(string $path): string
    {
        for ($i = 0; $i < 3 && str_contains($path, '%'); $i++) {
            $path = rawurldecode($path);
        }

        return $path;
    }

    /** True when a segment is "." or ".." (a dot segment a server may resolve differently from us). */
    private static function dotSegment(string $path): bool
    {
        foreach (explode('/', $path) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> hosts an off-site redirect may go to (lower case) */
    public static function redirectHosts(): array
    {
        $hosts = array_map(static fn (string $h): string => strtolower(trim($h)), explode(',', (string) config('site.redirect_hosts', '')));
        $hosts[] = strtolower((string) parse_url((string) config('site.public_url', ''), PHP_URL_HOST));

        return array_values(array_filter(array_unique($hosts), static fn (string $h): bool => preg_match('/^[a-z0-9.-]{1,253}$/', $h) === 1));
    }

    /** @return list<string> names of the content/pages/*.json pages */
    private static function pageFiles(): array
    {
        $out = [];
        foreach (app(ContentFiles::class)->all() as $relative) {
            if (preg_match('#^pages/([a-z0-9-]+)\.json$#', $relative, $m)) {
                $out[] = $m[1];
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ programme

    /**
     * Live programme files, in the CMS's order. Linked news: visible items only (with $lang: available
     * in that language); `news` = their slugs, `newsLinks` = { slug, languages } for each.
     *
     * @return list<array<string, mixed>>
     */
    public function programme(CarbonInterface $now, ?string $lang = null): array
    {
        if (! $this->features->programme()) {
            return [];
        }

        $db = V::db();
        $versions = $db->table('programme_file_versions')
            ->join('programme_files', 'programme_files.id', '=', 'programme_file_versions.programme_id')
            ->where('programme_file_versions.version_type', 'live')
            ->orderBy('programme_files.sort_order')->orderBy('programme_files.id')
            ->limit(500)
            ->get(['programme_file_versions.id', 'programme_file_versions.programme_id', 'programme_file_versions.slug',
                'programme_file_versions.icon', 'programme_file_versions.stage', 'programme_file_versions.committee_id']);
        if ($versions->isEmpty()) {
            return [];
        }
        $ids = $versions->pluck('id')->all();

        $texts = [];
        foreach ($db->table('programme_file_translations')->whereIn('version_id', $ids)->get(['version_id', 'lang', 'title', 'goal']) as $r) {
            $texts[$r->version_id]['title'][$r->lang] = $r->title;
            $texts[$r->version_id]['goal'][$r->lang] = $r->goal;
        }
        $steps = [];
        foreach ($db->table('programme_file_steps')->whereIn('version_id', $ids)->orderBy('sort_order')
            ->get(['version_id', 'text_ar', 'text_en', 'text_ku', 'text_syr']) as $r) {
            $steps[$r->version_id][] = Text::fromColumns($r, 'text');
        }
        $news = [];
        foreach ($db->table('programme_file_news')->whereIn('version_id', $ids)->orderBy('sort_order')->get(['version_id', 'content_id']) as $r) {
            if (($link = $this->content->link((string) $r->content_id, $now, $lang)) !== null) {
                $news[$r->version_id][] = $link;
            }
        }
        // A linked committee only if it is live, by its public slug.
        $committees = array_filter(V::liveCommittees()->get(['committee_id', 'slug'])->pluck('slug', 'committee_id')->all(), static fn ($s): bool => Safe::slug($s) !== null);

        $out = [];
        foreach ($versions as $v) {
            $slug = Safe::slug($v->slug);
            $out[] = [
                'id' => $v->programme_id,
                'slug' => $slug,
                // Fixed set (CMS contract C49).
                'icon' => in_array($v->icon, ['services', 'digital', 'economy', 'admin', 'health', 'education', 'security', 'energy'], true) ? $v->icon : null,
                'stage' => in_array($v->stage, ['planning', 'underway', 'delivered'], true) ? $v->stage : null,
                'title' => Text::l($texts[$v->id]['title'] ?? []),
                'goal' => Text::l($texts[$v->id]['goal'] ?? []),
                'steps' => $steps[$v->id] ?? [],
                'committee' => $v->committee_id !== null ? ($committees[$v->committee_id] ?? null) : null,
                'news' => array_column($news[$v->id] ?? [], 'slug'),
                'newsLinks' => $news[$v->id] ?? [],
            ];
        }

        return $out;
    }

    // ------------------------------------------------------------------ info pages

    /** @return list<string> API keys of the published info pages */
    public function infoPageKeys(): array
    {
        if (! $this->features->infoPages()) {
            return [];
        }
        $published = V::db()->table('info_documents')->whereNotNull('live_json')->pluck('doc_key')->all();

        return array_keys(array_filter(self::INFO_PAGES, static fn (string $doc): bool => in_array($doc, $published, true)));
    }

    /** @return array<string, mixed>|null the published page, or null */
    public function infoPage(string $key): ?array
    {
        $doc = self::INFO_PAGES[$key] ?? null;
        if ($doc === null || ! $this->features->infoPages()) {
            return null;
        }
        $live = Text::json(V::db()->table('info_documents')->where('doc_key', $doc)->value('live_json'), null);
        if (! is_array($live)) {
            return null; // never published
        }

        return ['key' => $key, 'source' => 'cms', ...match ($doc) {
            'citizenPage' => $this->citizenPage($live),
            'faq' => ['items' => $this->faq($live)],
            'mediaKit' => $this->mediaKit($live),
            'accessibility' => $this->accessibility($live),
        }];
    }

    private function citizenPage(array $p): array
    {
        $channels = [];
        foreach (array_slice((array) ($p['channels'] ?? []), 0, 10) as $ch) {
            if (! is_array($ch) || ! ($ch['visible'] ?? false) || ! in_array($ch['key'] ?? null, self::CHANNEL_KEYS, true)) {
                continue;
            }
            $raw = is_string($ch['value'] ?? null) ? trim($ch['value']) : '';
            $value = match ($ch['key']) {
                'email' => $this->email($raw),
                'hotline', 'whatsapp' => $this->phone($raw),
                default => $raw !== '' ? mb_substr($raw, 0, 200) : null,
            };
            $channels[] = ['key' => $ch['key'], 'value' => $value, 'note' => $this->l($ch['note'] ?? null)];
        }

        return [
            'intro' => $this->l($p['intro'] ?? null),
            'channels' => $channels,
            'conditions' => $this->list($p['conditions'] ?? []),
        ];
    }

    private function faq(array $items): array
    {
        $out = [];
        foreach (array_slice(array_values($items), 0, 200) as $row) {
            if (! is_array($row) || ! in_array($row['topic'] ?? null, self::FAQ_TOPICS, true)) {
                continue;
            }
            $q = $this->l($row['q'] ?? null);
            $a = $this->l($row['a'] ?? null);
            if ($q['ar'] === '' || $a['ar'] === '') {
                continue;
            }
            $id = is_string($row['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $row['id']) ? $row['id'] : null;
            $out[] = ['id' => $id, 'topic' => $row['topic'], 'q' => $q, 'a' => $a];
        }

        return $out;
    }

    private function mediaKit(array $p): array
    {
        $blocks = [];
        foreach (array_slice((array) ($p['blocks'] ?? []), 0, 50) as $b) {
            if (! is_array($b)) {
                continue;
            }
            $blocks[] = [
                'id' => is_string($b['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $b['id']) ? $b['id'] : null,
                'title' => $this->l($b['title'] ?? null),
                'text' => $this->l($b['text'] ?? null),
                // Media library files (public only, never videos): URL, name, size. Unresolvable ids are left out.
                'files' => array_values(array_filter(array_map(
                    fn ($m): ?array => $this->media->file($m),
                    array_slice((array) ($b['mediaIds'] ?? []), 0, 6)
                ))),
            ];
        }
        $contact = is_array($p['contact'] ?? null) ? $p['contact'] : [];

        return [
            'intro' => $this->l($p['intro'] ?? null),
            'blocks' => $blocks,
            'contact' => [
                'email' => $this->email($contact['email'] ?? null),
                'phone' => $this->phone($contact['phone'] ?? null),
                'note' => $this->l($contact['note'] ?? null),
            ],
            'usage' => $this->l($p['usage'] ?? null),
        ];
    }

    private function accessibility(array $p): array
    {
        $reviewed = is_string($p['reviewed'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $p['reviewed']) ? $p['reviewed'] : null;

        return [
            'commitment' => $this->l($p['commitment'] ?? null),
            'supports' => $this->list($p['supports'] ?? []),
            'limitations' => $this->list($p['limitations'] ?? []),
            'reviewed' => $reviewed,
        ];
    }

    // ------------------------------------------------------------------ helpers

    private function l(mixed $value): array
    {
        return Text::l(is_array($value) ? $value : []);
    }

    /** @return list<array> non-empty localized items */
    private function list(mixed $items): array
    {
        $out = [];
        foreach (array_slice(is_array($items) ? array_values($items) : [], 0, 100) as $item) {
            $l = $this->l($item);
            if ($l['ar'] !== '') {
                $out[] = $l;
            }
        }

        return $out;
    }

    private function email(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value !== '' && strlen($value) <= 191 && filter_var($value, FILTER_VALIDATE_EMAIL) ? $value : null;
    }

    private function phone(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return preg_match(self::PHONE, $value) ? $value : null;
    }

    private function isoOrNull(string $value): ?string
    {
        try {
            return Text::iso(Carbon::parse($value, 'UTC')->utc()->format('Y-m-d H:i:s'));
        } catch (\Throwable) {
            return null;
        }
    }
}
