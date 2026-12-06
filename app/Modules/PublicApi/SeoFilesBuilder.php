<?php

declare(strict_types=1);

namespace App\Modules\PublicApi;

use App\Modules\ContentFiles\ContentFiles;
use App\Modules\PublicApi\Support\Safe;
use App\Modules\PublicApi\Support\Text;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use XMLWriter;

/**
 * Builds the canonical public sitemap.xml (XML 0.9 + xhtml:link hreflang + image:image)
 * and robots.txt server-side from published CMS data and static content/ files so Cloudflare
 * Pages only clones the finished artifacts at build time.
 */
final class SeoFilesBuilder
{
    public const MAX_URLS = 50000;

    private const MAX_IMAGES_PER_URL = 10;

    /** BCP-47 hreflang codes emitted by the public site frontend. */
    private const HREFLANG_MAP = [
        'ar' => 'ar-IQ',
        'en' => 'en',
        'ku' => 'ckb',
        'syr' => 'syr',
    ];

    /** Content types whose canonical detail pages are built at /{lang}/news/{slug}. */
    private const NEWS_DETAIL_TYPES = ['news', 'activity', 'visit', 'statement', 'speech', 'decision'];

    /** Sections always omitted from search-engine sitemaps regardless of CMS settings. */
    private const ALWAYS_EXCLUDED_SECTIONS = ['search'];

    /** Utility/ephemeral routes disallowed from crawling in production robots.txt. */
    private const ROBOTS_DISALLOW_PATHS = [
        '/_next/',
        '/*/search',
        '/*/newsletter/confirm',
        '/*/newsletter/unsubscribe',
        '/api/',
        '/cdn-cgi/',
    ];

    public function __construct(
        private readonly ContentRepository $content,
        private readonly SiteRepository $site,
        private readonly CmsExtrasRepository $extras,
        private readonly ContentFiles $files,
    ) {}

    public function publicBaseUrl(): string
    {
        $configured = Safe::httpsUrl(config('site.public_url'));
        if ($configured !== null) {
            return rtrim($configured, '/');
        }

        foreach (explode(',', (string) config('site.forms.origins', '')) as $origin) {
            $valid = Safe::httpsUrl(trim($origin));
            if ($valid !== null) {
                return rtrim($valid, '/');
            }
        }

        return 'https://mp.ama8.uk';
    }

    public function buildSitemap(CarbonInterface $now): string
    {
        $baseUrl = $this->publicBaseUrl();
        $settings = $this->extras->settings();
        $seo = $this->extras->seo();

        $enabledLangs = $this->enabledLanguages($settings);
        $defaultLang = in_array('ar', $enabledLangs, true) ? 'ar' : $enabledLangs[0];
        $excluded = array_values(array_unique([
            ...self::ALWAYS_EXCLUDED_SECTIONS,
            ...array_map('strval', (array) ($seo['sitemapExcluded'] ?? [])),
        ]));

        $index = $this->content->index($now);
        $records = $this->content->many(array_keys($index), $now);
        $sectionLatest = $this->sectionLatestDates($records, $now);
        $siteLatest = $this->maxIso($sectionLatest) ?? $this->formatIso($now);

        $entries = [];

        // 1. Multilingual homepages
        $this->appendMultilingualEntries($entries, $baseUrl, '', $enabledLangs, $defaultLang, $siteLatest, 'daily', '1.0');

        // 2. Core static, listing, and published info sections
        foreach ($this->indexableSections($excluded) as $section => $meta) {
            $lastmod = $sectionLatest[$section] ?? $siteLatest;
            $this->appendMultilingualEntries(
                $entries,
                $baseUrl,
                '/'.$section,
                $enabledLangs,
                $defaultLang,
                $lastmod,
                $meta['changefreq'],
                $meta['priority'],
            );
        }

        // 3. Live committees (/{lang}/committees/{slug})
        if (! in_array('committees', $excluded, true)) {
            foreach ($this->site->committees($now) as $committee) {
                $slug = Safe::slug($committee['slug'] ?? null);
                if ($slug === null) {
                    continue;
                }
                $images = $this->singleImageList($committee['image']['src'] ?? null, $committee['name'] ?? null);
                $this->appendMultilingualEntries(
                    $entries,
                    $baseUrl,
                    '/committees/'.$slug,
                    $enabledLangs,
                    $defaultLang,
                    $this->formatDateOrFallback($committee['formed'] ?? null, $siteLatest),
                    'weekly',
                    '0.7',
                    $images,
                );
            }
        }

        // 4. Published non-noindex content items (/{lang}/news/{slug}) and content photo albums (/{lang}/photos/{slug})
        foreach ($records as $record) {
            if (($record['noindex'] ?? false) === true) {
                continue;
            }

            $section = (string) ($record['section'] ?? 'news');
            $type = (string) ($record['type'] ?? 'news');
            $slug = Safe::slug($record['slug'] ?? null);
            if ($slug === null || in_array($section, $excluded, true)) {
                continue;
            }

            $itemLangs = $this->availableItemLanguages($record, $enabledLangs, $defaultLang);
            $lastmod = $this->formatIsoString($record['updated'] ?? $record['date'] ?? null) ?? $siteLatest;
            $isRecent = $this->isWithinDays($record['date'] ?? null, $now, 30);
            $changefreq = $isRecent ? 'weekly' : 'monthly';
            $priority = $isRecent ? '0.8' : '0.7';
            $images = $this->contentImages($record);

            if (in_array($type, self::NEWS_DETAIL_TYPES, true)) {
                $this->appendMultilingualEntries(
                    $entries,
                    $baseUrl,
                    '/news/'.$slug,
                    $itemLangs,
                    $defaultLang,
                    $lastmod,
                    $changefreq,
                    $priority,
                    $images,
                );
            }

            if (! in_array('photos', $excluded, true) && count((array) ($record['photos'] ?? [])) > 0) {
                $this->appendMultilingualEntries(
                    $entries,
                    $baseUrl,
                    '/photos/'.$slug,
                    $itemLangs,
                    $defaultLang,
                    $lastmod,
                    'monthly',
                    '0.6',
                    $images,
                );
            }
        }

        // 5. Dedicated albums from content/albums.json (/{lang}/photos/{slug})
        if (! in_array('photos', $excluded, true)) {
            $albumsData = $this->files->read('albums.json');
            foreach ((array) ($albumsData['albums'] ?? []) as $album) {
                if (! is_array($album)) {
                    continue;
                }
                $slug = is_string($album['slug'] ?? null) ? $album['slug'] : '';
                if (Safe::slug($slug) === null) {
                    continue;
                }
                $images = $this->albumImages($album);
                $this->appendMultilingualEntries(
                    $entries,
                    $baseUrl,
                    '/photos/'.$slug,
                    $enabledLangs,
                    $defaultLang,
                    $this->formatDateOrFallback($album['date'] ?? null, $siteLatest),
                    'monthly',
                    '0.6',
                    $images,
                );
            }
        }

        return $this->renderXml(array_slice($entries, 0, self::MAX_URLS));
    }

    public function buildRobots(CarbonInterface $now): string
    {
        $baseUrl = $this->publicBaseUrl();
        $settings = $this->extras->settings();

        if (! config('site.robots_allow', true)) {
            return implode("\n", [
                '# Robots policy (staging/non-production mode): block all crawlers.',
                'User-agent: *',
                'Disallow: /',
                '',
            ]);
        }

        $lines = [
            '# Robots Exclusion Policy for '.$baseUrl,
            '# Generated by Public Site Backend (UTC '.$now->copy()->utc()->format('Y-m-d\TH:i:s\Z').')',
        ];

        if (($settings['maintenance']['enabled'] ?? false) === true) {
            $lines[] = '# Note: site maintenance banner is currently active.';
        }

        $lines[] = '';
        $lines[] = 'User-agent: *';
        $lines[] = 'Allow: /';
        $lines[] = '';

        foreach (self::ROBOTS_DISALLOW_PATHS as $path) {
            $lines[] = 'Disallow: '.$path;
        }

        $lines[] = '';
        $lines[] = 'Sitemap: '.$baseUrl.'/sitemap.xml';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * Atomically build and write sitemap.xml and robots.txt onto backend disk.
     *
     * @return array{directory: string, sitemapPath: string, robotsPath: string, sitemapBytes: int, robotsBytes: int}
     */
    public function writeToDisk(CarbonInterface $now): array
    {
        $dir = rtrim((string) config('site.seo_build_path', storage_path('app/public-seo')), DIRECTORY_SEPARATOR);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $sitemap = $this->buildSitemap($now);
        $robots = $this->buildRobots($now);

        $sitemapPath = $dir.DIRECTORY_SEPARATOR.'sitemap.xml';
        $robotsPath = $dir.DIRECTORY_SEPARATOR.'robots.txt';

        $this->atomicWrite($sitemapPath, $sitemap);
        $this->atomicWrite($robotsPath, $robots);

        return [
            'directory' => $dir,
            'sitemapPath' => $sitemapPath,
            'robotsPath' => $robotsPath,
            'sitemapBytes' => strlen($sitemap),
            'robotsBytes' => strlen($robots),
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<string>
     */
    private function enabledLanguages(array $settings): array
    {
        $enabled = array_values(array_intersect(
            Text::LANGS,
            array_map('strval', (array) ($settings['languages']['enabled'] ?? ['ar']))
        ));
        if (! in_array('ar', $enabled, true)) {
            array_unshift($enabled, 'ar');
        }

        $order = array_values(array_unique([
            ...array_values(array_intersect(array_map('strval', (array) ($settings['languages']['order'] ?? Text::LANGS)), Text::LANGS)),
            ...Text::LANGS,
        ]));

        return array_values(array_intersect($order, $enabled));
    }

    /**
     * @param  list<string>  $excluded
     * @return array<string, array{changefreq: string, priority: string}>
     */
    private function indexableSections(array $excluded): array
    {
        $sections = [
            'news' => ['changefreq' => 'daily', 'priority' => '0.9'],
            'decisions' => ['changefreq' => 'weekly', 'priority' => '0.9'],
            'announcements' => ['changefreq' => 'daily', 'priority' => '0.9'],
            'activities' => ['changefreq' => 'daily', 'priority' => '0.8'],
            'visits' => ['changefreq' => 'weekly', 'priority' => '0.8'],
            'statements' => ['changefreq' => 'weekly', 'priority' => '0.8'],
            'speeches' => ['changefreq' => 'weekly', 'priority' => '0.8'],
            'committees' => ['changefreq' => 'weekly', 'priority' => '0.8'],
            'programme' => ['changefreq' => 'weekly', 'priority' => '0.8'],
            'photos' => ['changefreq' => 'weekly', 'priority' => '0.7'],
            'videos' => ['changefreq' => 'weekly', 'priority' => '0.7'],
            'downloads' => ['changefreq' => 'weekly', 'priority' => '0.7'],
            'archive' => ['changefreq' => 'weekly', 'priority' => '0.7'],
            'about' => ['changefreq' => 'monthly', 'priority' => '0.7'],
            'structure' => ['changefreq' => 'monthly', 'priority' => '0.7'],
            'contact' => ['changefreq' => 'monthly', 'priority' => '0.7'],
            'petitions' => ['changefreq' => 'monthly', 'priority' => '0.7'],
            'social' => ['changefreq' => 'monthly', 'priority' => '0.6'],
            'gov-links' => ['changefreq' => 'monthly', 'priority' => '0.6'],
            'privacy' => ['changefreq' => 'yearly', 'priority' => '0.5'],
            'sitemap' => ['changefreq' => 'weekly', 'priority' => '0.5'],
        ];

        $bioCode = $this->files->read('settings.json')['biographyPersonCode'] ?? null;
        if (is_string($bioCode) && $this->site->biography($bioCode) !== null) {
            $sections['biography'] = ['changefreq' => 'monthly', 'priority' => '0.8'];
        }

        foreach ($this->extras->infoPageKeys() as $infoKey) {
            if (! isset($sections[$infoKey])) {
                $priority = in_array($infoKey, ['citizen-affairs', 'faq'], true) ? '0.8' : '0.6';
                $sections[$infoKey] = ['changefreq' => 'monthly', 'priority' => $priority];
            }
        }

        foreach ($this->files->all() as $relative) {
            if (preg_match('#^pages/([a-z0-9-]+)\.json$#', $relative, $m) && ! isset($sections[$m[1]])) {
                $sections[$m[1]] = ['changefreq' => 'monthly', 'priority' => '0.6'];
            }
        }

        return array_diff_key($sections, array_flip($excluded));
    }

    /**
     * @param  array<string, array<string, mixed>>  $entries
     * @param  list<string>  $langs
     * @param  list<array{loc: string, title?: array<string, ?string>, caption?: array<string, ?string>}>  $images
     */
    private function appendMultilingualEntries(
        array &$entries,
        string $baseUrl,
        string $suffixPath,
        array $langs,
        string $defaultLang,
        string $lastmod,
        string $changefreq,
        string $priority,
        array $images = [],
    ): void {
        if ($langs === []) {
            return;
        }

        $alternates = [];
        foreach ($langs as $lang) {
            $alternates[] = [
                'hreflang' => self::HREFLANG_MAP[$lang] ?? $lang,
                'href' => $baseUrl.'/'.$lang.$suffixPath,
            ];
        }
        $fallbackLang = in_array($defaultLang, $langs, true) ? $defaultLang : $langs[0];
        $alternates[] = [
            'hreflang' => 'x-default',
            'href' => $baseUrl.'/'.$fallbackLang.$suffixPath,
        ];

        foreach ($langs as $lang) {
            $loc = $baseUrl.'/'.$lang.$suffixPath;
            if (isset($entries[$loc])) {
                continue;
            }

            $localizedImages = [];
            foreach (array_slice($images, 0, self::MAX_IMAGES_PER_URL) as $img) {
                $localizedImages[] = [
                    'loc' => $img['loc'],
                    'title' => $this->pickLocalizedText($img['title'] ?? [], $lang, $fallbackLang),
                    'caption' => $this->pickLocalizedText($img['caption'] ?? [], $lang, $fallbackLang),
                ];
            }

            $entries[$loc] = [
                'loc' => $loc,
                'lastmod' => $lastmod,
                'changefreq' => $changefreq,
                'priority' => $priority,
                'alternates' => $alternates,
                'images' => $localizedImages,
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  list<string>  $enabledLangs
     * @return list<string>
     */
    private function availableItemLanguages(array $record, array $enabledLangs, string $defaultLang): array
    {
        $available = [];
        foreach ($enabledLangs as $lang) {
            if (($record['texts'][$lang] ?? null) !== null) {
                $available[] = $lang;
            }
        }

        return $available !== [] ? $available : [$defaultLang];
    }

    /**
     * @param  array<string, array<string, mixed>>  $records
     * @return array<string, string>
     */
    private function sectionLatestDates(array $records, CarbonInterface $now): array
    {
        $latest = [];
        foreach ($records as $r) {
            $section = (string) ($r['section'] ?? 'news');
            $iso = $this->formatIsoString($r['updated'] ?? $r['date'] ?? null);
            if ($iso !== null && (! isset($latest[$section]) || $iso > $latest[$section])) {
                $latest[$section] = $iso;
            }
        }
        $latest['archive'] = $this->maxIso($latest) ?? $this->formatIso($now);

        return $latest;
    }

    /**
     * @param  array<string, string>  $dates
     */
    private function maxIso(array $dates): ?string
    {
        if ($dates === []) {
            return null;
        }
        rsort($dates);

        return $dates[0];
    }

    /**
     * @param  array<string, mixed>  $record
     * @return list<array{loc: string, title?: array<string, ?string>, caption?: array<string, ?string>}>
     */
    private function contentImages(array $record): array
    {
        $titles = [];
        foreach (Text::LANGS as $lang) {
            $t = $record['texts'][$lang]['title'] ?? null;
            if (is_string($t) && trim($t) !== '') {
                $titles[$lang] = trim($t);
            }
        }

        $urls = [];
        $coverSrc = Safe::httpsUrl($record['image']['src'] ?? null);
        if ($coverSrc !== null) {
            $urls[$coverSrc] = ['loc' => $coverSrc, 'title' => $titles];
        }
        foreach ((array) ($record['photos'] ?? []) as $photo) {
            $src = Safe::httpsUrl($photo['src'] ?? null);
            if ($src !== null && ! isset($urls[$src])) {
                $urls[$src] = ['loc' => $src, 'title' => $titles];
            }
        }

        return array_values($urls);
    }

    /**
     * @param  array<string, mixed>  $album
     * @return list<array{loc: string, title?: array<string, ?string>, caption?: array<string, ?string>}>
     */
    private function albumImages(array $album): array
    {
        $urls = [];
        $albumTitle = is_array($album['title'] ?? null) ? $album['title'] : [];
        foreach ((array) ($album['photos'] ?? []) as $photo) {
            if (! is_array($photo)) {
                continue;
            }
            $src = Safe::httpsUrl($photo['src'] ?? null);
            if ($src !== null && ! isset($urls[$src])) {
                $alt = is_array($photo['alt'] ?? null) ? $photo['alt'] : $albumTitle;
                $cap = is_array($photo['caption'] ?? null) ? $photo['caption'] : [];
                $urls[$src] = ['loc' => $src, 'title' => $alt, 'caption' => $cap];
            }
        }

        return array_values($urls);
    }

    /**
     * @return list<array{loc: string, title?: array<string, ?string>, caption?: array<string, ?string>}>
     */
    private function singleImageList(mixed $src, mixed $names): array
    {
        $valid = Safe::httpsUrl($src);
        if ($valid === null) {
            return [];
        }

        return [['loc' => $valid, 'title' => is_array($names) ? $names : []]];
    }

    /** @param array<string, mixed> $map */
    private function pickLocalizedText(array $map, string $lang, string $fallbackLang): ?string
    {
        $candidate = $map[$lang] ?? $map[$fallbackLang] ?? null;
        if (! is_string($candidate)) {
            return null;
        }
        $trimmed = trim(preg_replace('/\s+/u', ' ', $candidate) ?? '');

        return $trimmed !== '' ? mb_substr($trimmed, 0, 200) : null;
    }

    private function formatIso(CarbonInterface $dt): string
    {
        return $dt->copy()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private function formatIsoString(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->utc()->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return null;
        }
    }

    private function formatDateOrFallback(mixed $value, string $fallback): string
    {
        if (! is_string($value) || trim($value) === '') {
            return $fallback;
        }
        try {
            return Carbon::parse($value, 'UTC')->utc()->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return $fallback;
        }
    }

    private function isWithinDays(mixed $value, CarbonInterface $now, int $days): bool
    {
        if (! is_string($value) || trim($value) === '') {
            return false;
        }
        try {
            return Carbon::parse($value)->greaterThanOrEqualTo($now->copy()->subDays($days));
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Text that XML 1.0 allows: control characters (other than tab and newlines), lone surrogates and
     * U+FFFE/U+FFFF out, invalid UTF-8 replaced. CMS titles can hold anything; the sitemap must stay valid.
     */
    public static function xmlText(string $value): string
    {
        $value = mb_scrub($value, 'UTF-8');

        return (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value);
    }

    /** @param list<array<string, mixed>> $entries */
    private function renderXml(array $entries): string
    {
        $w = new XMLWriter;
        $w->openMemory();
        $w->setIndent(true);
        $w->setIndentString('  ');
        $w->startDocument('1.0', 'UTF-8');

        $w->startElement('urlset');
        $w->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $w->writeAttribute('xmlns:xhtml', 'http://www.w3.org/1999/xhtml');
        $w->writeAttribute('xmlns:image', 'http://www.google.com/schemas/sitemap-image/1.1');

        foreach ($entries as $entry) {
            $w->startElement('url');
            $w->writeElement('loc', self::xmlText($entry['loc']));
            $w->writeElement('lastmod', $entry['lastmod']);
            $w->writeElement('changefreq', $entry['changefreq']);
            $w->writeElement('priority', $entry['priority']);

            foreach ($entry['alternates'] as $alt) {
                $w->startElement('xhtml:link');
                $w->writeAttribute('rel', 'alternate');
                $w->writeAttribute('hreflang', $alt['hreflang']);
                $w->writeAttribute('href', self::xmlText($alt['href']));
                $w->endElement();
            }

            foreach ($entry['images'] as $img) {
                $w->startElement('image:image');
                $w->writeElement('image:loc', self::xmlText($img['loc']));
                if ($img['title'] !== null) {
                    $w->writeElement('image:title', self::xmlText($img['title']));
                }
                if ($img['caption'] !== null) {
                    $w->writeElement('image:caption', self::xmlText($img['caption']));
                }
                $w->endElement();
            }

            $w->endElement();
        }

        $w->endElement();
        $w->endDocument();

        return $w->outputMemory();
    }

    private function atomicWrite(string $path, string $contents): void
    {
        $tmp = $path.'.tmp.'.bin2hex(random_bytes(4));
        file_put_contents($tmp, $contents, LOCK_EX);
        rename($tmp, $path);
    }
}
