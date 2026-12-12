<?php

declare(strict_types=1);

namespace App\Modules\PublicApi;

use App\Modules\Cms\CmsFeatures;
use App\Modules\Cms\PublicVisibility as V;
use App\Modules\ContentFiles\ContentFiles;
use App\Modules\PublicApi\Support\Safe;
use App\Modules\PublicApi\Support\Text;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use XMLWriter;

/**
 * Builds the canonical multilingual XML sitemap (Sitemaps 0.9 + verified ISO 639-1
 * xhtml:link alternates + active image:loc tags) and robots.txt server-side from
 * live published CMS records and content/ files.
 */
final class SeoFilesBuilder
{
    public const MAX_URLS = 50000;

    private const MAX_IMAGES_PER_URL = 20;

    /**
     * Validated ISO 639-1 (+ optional ISO 3166-1 Alpha-2 region) hreflang codes.
     * Syriac (syr) has no ISO 639-1 two-letter code, so Syriac URLs are indexed as
     * standalone <url> entries without emitting invalid hreflang="syr" annotations.
     */
    private const HREFLANG_MAP = [
        'ar' => 'ar-IQ',
        'en' => 'en',
        'ku' => 'ku',
    ];

    /** Content types whose canonical detail pages exist at /{lang}/news/{slug} and /{lang}/photos/{slug}. */
    private const EDITORIAL_DETAIL_TYPES = ['news', 'activity', 'visit', 'statement', 'speech', 'decision'];

    /** Sections permanently excluded from XML sitemaps. */
    private const ALWAYS_EXCLUDED_SECTIONS = ['search'];

    /** Utility/ephemeral routes disallowed from crawling in production robots.txt. */
    private const ROBOTS_DISALLOW_PATHS = [
        '/_next/',
        '/*/search',
        '/api/',
        '/cdn-cgi/',
    ];

    public function __construct(
        private readonly ContentRepository $content,
        private readonly SiteRepository $site,
        private readonly CmsExtrasRepository $extras,
        private readonly ContentFiles $files,
        private readonly CmsFeatures $features,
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
            ...Text::strs($seo['sitemapExcluded'] ?? []),
        ]));
        $redirectedPaths = $this->redirectFromLookup($this->extras->redirects());

        $index = $this->content->index($now);
        $records = $this->content->many(array_keys($index), $now);
        $sectionLastMods = $this->sectionLatestDates($records);
        $photoItemDates = array_values(array_filter(array_map(
            fn (array $r): ?string => (in_array(Text::str($r['type'] ?? ''), self::EDITORIAL_DETAIL_TYPES, true) && count((array) ($r['photos'] ?? [])) > 0)
                ? $this->formatIsoString($r['updated'] ?? $r['date'] ?? null)
                : null,
            $records
        )));
        $homeLastMod = $this->maxIso(array_filter([
            $this->maxIso($sectionLastMods),
            $this->homepageLastMod(),
        ]));

        $committeeLastMods = $this->committeeLastMods();
        $infoLastMods = $this->infoDocumentLastMods();
        $programmeLastMod = $this->programmeLastMod();
        $biographyLastMod = $this->biographyLastMod();
        $albumsData = $this->files->read('albums.json');
        $downloadsData = $this->files->read('downloads.json');

        $entries = [];

        // 1. Multilingual homepages (/{lang})
        $this->appendMultilingualEntries($entries, $baseUrl, '', $enabledLangs, $defaultLang, $homeLastMod, [], $redirectedPaths);

        // 2. Public section & fixed pages (use only genuine modification timestamps; omit if static)
        $sectionTimestamps = [
            ...$sectionLastMods,
            'committees' => $this->maxIso($committeeLastMods),
            'programme' => $programmeLastMod,
            'biography' => $biographyLastMod,
            'citizen-affairs' => $infoLastMods['citizen-affairs'] ?? null,
            'faq' => $infoLastMods['faq'] ?? null,
            'media-kit' => $infoLastMods['media-kit'] ?? null,
            'accessibility' => $infoLastMods['accessibility'] ?? null,
            'photos' => $this->maxIso(array_merge($photoItemDates, $this->albumDates($albumsData))),
            'downloads' => $this->maxIso($this->downloadDates($downloadsData)),
        ];

        foreach ($this->indexableSections($excluded) as $section) {
            $lastmod = $sectionTimestamps[$section] ?? $this->staticPageFileLastMod($section);
            $this->appendMultilingualEntries($entries, $baseUrl, '/'.$section, $enabledLangs, $defaultLang, $lastmod, [], $redirectedPaths);
        }

        // 3. Live committees (/{lang}/committees/{slug})
        if (! in_array('committees', $excluded, true)) {
            foreach ($this->site->committees($now) as $committee) {
                $slug = Safe::slug($committee['slug'] ?? null);
                if ($slug === null) {
                    continue;
                }
                $lastmod = $committeeLastMods[$committee['id'] ?? ''] ?? $this->formatDate($committee['formed'] ?? null);
                $images = $this->singleImageList($committee['image']['src'] ?? null);
                $this->appendMultilingualEntries($entries, $baseUrl, '/committees/'.$slug, $enabledLangs, $defaultLang, $lastmod, $images, $redirectedPaths);
            }
        }

        // 4. Published non-noindex editorial articles (/{lang}/news/{slug}) & photo albums (/{lang}/photos/{slug})
        foreach ($records as $record) {
            if (($record['noindex'] ?? false) === true) {
                continue;
            }

            $section = Text::str($record['section'] ?? 'news');
            $type = Text::str($record['type'] ?? 'news');
            $slug = Safe::slug($record['slug'] ?? null);
            if ($slug === null || in_array($section, $excluded, true) || ! in_array($type, self::EDITORIAL_DETAIL_TYPES, true)) {
                continue;
            }

            $itemLangs = $this->availableItemLanguages($record, $enabledLangs, $defaultLang);
            $lastmod = $this->formatIsoString($record['updated'] ?? $record['date'] ?? null);
            $images = $this->contentImages($record);

            $this->appendMultilingualEntries($entries, $baseUrl, '/news/'.$slug, $itemLangs, $defaultLang, $lastmod, $images, $redirectedPaths);

            if (! in_array('photos', $excluded, true) && count((array) ($record['photos'] ?? [])) > 0) {
                $this->appendMultilingualEntries($entries, $baseUrl, '/photos/'.$slug, $itemLangs, $defaultLang, $lastmod, $images, $redirectedPaths);
            }
        }

        // 5. Dedicated curated albums from content/albums.json (/{lang}/photos/{slug})
        if (! in_array('photos', $excluded, true)) {
            foreach ((array) ($albumsData['albums'] ?? []) as $album) {
                if (! is_array($album)) {
                    continue;
                }
                $slug = is_string($album['slug'] ?? null) ? $album['slug'] : '';
                if (Safe::slug($slug) === null) {
                    continue;
                }
                $lastmod = $this->formatDate($album['date'] ?? null);
                $images = $this->albumImages($album);
                $this->appendMultilingualEntries($entries, $baseUrl, '/photos/'.$slug, $enabledLangs, $defaultLang, $lastmod, $images, $redirectedPaths);
            }
        }

        return $this->renderXml(array_slice(array_values($entries), 0, self::MAX_URLS));
    }

    public function buildRobots(CarbonInterface $now): string
    {
        $baseUrl = $this->publicBaseUrl();

        if (! config('site.robots_allow', true)) {
            return implode("\n", [
                '# Robots policy (non-production mode): disallow crawling.',
                'User-agent: *',
                'Disallow: /',
                '',
            ]);
        }

        $lines = [
            '# Robots Exclusion Policy for '.$baseUrl,
            'User-agent: *',
            'Allow: /',
            '',
        ];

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
            Text::strs($settings['languages']['enabled'] ?? ['ar'])
        ));
        if (! in_array('ar', $enabled, true)) {
            array_unshift($enabled, 'ar');
        }

        $order = array_values(array_unique([
            ...array_values(array_intersect(Text::strs($settings['languages']['order'] ?? Text::LANGS), Text::LANGS)),
            ...Text::LANGS,
        ]));

        return array_values(array_intersect($order, $enabled));
    }

    /**
     * @param  list<string>  $excluded
     * @return list<string>
     */
    private function indexableSections(array $excluded): array
    {
        $sections = [
            'news', 'decisions', 'announcements', 'activities', 'visits', 'statements', 'speeches',
            'committees', 'programme', 'photos', 'videos', 'downloads', 'archive',
            'about', 'structure', 'contact', 'petitions', 'social', 'gov-links', 'privacy', 'sitemap',
        ];

        $bioCode = $this->files->read('settings.json')['biographyPersonCode'] ?? null;
        if (is_string($bioCode) && $this->site->biography($bioCode) !== null) {
            $sections[] = 'biography';
        }

        foreach ($this->extras->infoPageKeys() as $infoKey) {
            if (! in_array($infoKey, $sections, true)) {
                $sections[] = $infoKey;
            }
        }

        foreach ($this->files->all() as $relative) {
            if (preg_match('#^pages/([a-z0-9-]+)\.json$#', $relative, $m) && ! in_array($m[1], $sections, true)) {
                $sections[] = $m[1];
            }
        }

        return array_values(array_diff($sections, $excluded));
    }

    /**
     * @param  list<array{from: string, to: string, status: int}>  $redirects
     * @return array<string, true>
     */
    private function redirectFromLookup(array $redirects): array
    {
        $set = [];
        foreach ($redirects as $r) {
            $from = rtrim((string) ($r['from'] ?? ''), '/');
            if ($from !== '') {
                $set[$from] = true;
            }
        }

        return $set;
    }

    /**
     * @param  array<string, array<string, mixed>>  $entries
     * @param  list<string>  $langs
     * @param  list<string>  $images
     * @param  array<string, true>  $redirectedPaths
     */
    private function appendMultilingualEntries(
        array &$entries,
        string $baseUrl,
        string $suffixPath,
        array $langs,
        string $defaultLang,
        ?string $lastmod,
        array $images,
        array $redirectedPaths,
    ): void {
        if ($langs === []) {
            return;
        }

        // Only emit URLs that are not redirected by seo_redirects
        $indexableLangs = [];
        foreach ($langs as $lang) {
            $relPath = rtrim('/'.$lang.$suffixPath, '/');
            $unprefixed = $suffixPath === '' ? '/' : $suffixPath;
            if (isset($redirectedPaths[$relPath]) || ($unprefixed !== '/' && isset($redirectedPaths[$unprefixed]))) {
                continue;
            }
            $indexableLangs[] = $lang;
        }

        if ($indexableLangs === []) {
            return;
        }

        // Build reciprocal ISO 639-1 hreflang cluster only for languages with valid hreflang tags
        $hreflangLangs = array_values(array_filter(
            $indexableLangs,
            static fn (string $lang): bool => isset(self::HREFLANG_MAP[$lang])
        ));

        $alternates = [];
        if (count($hreflangLangs) >= 2) {
            foreach ($hreflangLangs as $lang) {
                $alternates[] = [
                    'hreflang' => self::HREFLANG_MAP[$lang],
                    'href' => $baseUrl.'/'.$lang.$suffixPath,
                ];
            }
            $fallbackLang = in_array($defaultLang, $hreflangLangs, true) ? $defaultLang : $hreflangLangs[0];
            $alternates[] = [
                'hreflang' => 'x-default',
                'href' => $baseUrl.'/'.$fallbackLang.$suffixPath,
            ];
        }

        $cappedImages = array_slice($images, 0, self::MAX_IMAGES_PER_URL);

        foreach ($indexableLangs as $lang) {
            $loc = $baseUrl.'/'.$lang.$suffixPath;
            if (isset($entries[$loc])) {
                continue;
            }

            $entries[$loc] = [
                'loc' => $loc,
                'lastmod' => $lastmod,
                // Do not emit ISO 639-1 cluster links on non-ISO-639-1 language pages (e.g. /syr) to preserve strict cluster reciprocity
                'alternates' => isset(self::HREFLANG_MAP[$lang]) ? $alternates : [],
                'images' => $cappedImages,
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
        // Only the languages the item is available in (a public translation with a title; Arabic always),
        // so each language's sitemap lists only its own items and hreflang links only those versions.
        $available = array_values(array_intersect($enabledLangs, (array) ($record['languages'] ?? ['ar'])));

        return $available !== [] ? $available : [$defaultLang];
    }

    /**
     * @param  array<string, array<string, mixed>>  $records
     * @return array<string, string>
     */
    private function sectionLatestDates(array $records): array
    {
        $latest = [];
        foreach ($records as $r) {
            $section = Text::str($r['section'] ?? 'news');
            $iso = $this->formatIsoString($r['updated'] ?? $r['date'] ?? null);
            if ($iso !== null && (! isset($latest[$section]) || $iso > $latest[$section])) {
                $latest[$section] = $iso;
            }
        }
        $archiveMax = $this->maxIso($latest);
        if ($archiveMax !== null) {
            $latest['archive'] = $archiveMax;
        }

        return $latest;
    }

    private function homepageLastMod(): ?string
    {
        try {
            $publishedAt = V::db()->table('homepage_versions')
                ->where('version_type', 'live')
                ->max('published_at');

            return $this->formatIsoString($publishedAt);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, string> */
    private function committeeLastMods(): array
    {
        $out = [];
        try {
            foreach (V::liveCommittees()->get(['committee_id', 'updated_at']) as $row) {
                $iso = $this->formatIsoString($row->updated_at);
                if ($iso !== null) {
                    $out[(string) $row->committee_id] = $iso;
                }
            }
        } catch (\Throwable) {
        }

        return $out;
    }

    /** @return array<string, string> */
    private function infoDocumentLastMods(): array
    {
        if (! $this->features->infoPages()) {
            return [];
        }

        $byDoc = array_flip(CmsExtrasRepository::INFO_PAGES);
        $out = [];
        try {
            // published_at, not updated_at: only granted columns can be read (CmsTables::CORE).
            foreach (V::db()->table('info_documents')->whereNotNull('live_json')->get(['doc_key', 'published_at']) as $row) {
                $pageKey = $byDoc[(string) $row->doc_key] ?? null;
                $iso = $this->formatIsoString($row->published_at);
                if ($pageKey !== null && $iso !== null) {
                    $out[$pageKey] = $iso;
                }
            }
        } catch (\Throwable) {
        }

        return $out;
    }

    private function programmeLastMod(): ?string
    {
        if (! $this->features->programme()) {
            return null;
        }
        try {
            $val = V::db()->table('programme_file_versions')
                ->where('version_type', 'live')
                ->max('updated_at');

            return $this->formatIsoString($val);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The biography has no date we may read: people's granted columns are id, code and
     * approved_snapshot_json only (CmsTables::CORE), so it falls back to its page file's date.
     */
    private function biographyLastMod(): ?string
    {
        return null;
    }

    /**
     * @param  array<string, mixed>  $albumsData
     * @return list<string>
     */
    private function albumDates(array $albumsData): array
    {
        $out = [];
        foreach ((array) ($albumsData['albums'] ?? []) as $album) {
            $d = $this->formatDate($album['date'] ?? null);
            if ($d !== null) {
                $out[] = $d;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $downloadsData
     * @return list<string>
     */
    private function downloadDates(array $downloadsData): array
    {
        $out = [];
        foreach ((array) ($downloadsData['files'] ?? []) as $file) {
            $d = $this->formatDate($file['date'] ?? null);
            if ($d !== null) {
                $out[] = $d;
            }
        }

        return $out;
    }

    private function staticPageFileLastMod(string $section): ?string
    {
        $path = rtrim((string) config('site.content_path', base_path('content')), DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR.'pages'.DIRECTORY_SEPARATOR."{$section}.json";
        if (! is_file($path)) {
            return null;
        }
        $mtime = @filemtime($path);

        return is_int($mtime) ? Carbon::createFromTimestampUTC($mtime)->format('Y-m-d\TH:i:s\Z') : null;
    }

    /**
     * @param  array<array-key, ?string>  $dates
     */
    private function maxIso(array $dates): ?string
    {
        $valid = array_values(array_filter($dates, static fn (?string $d): bool => is_string($d) && $d !== ''));
        if ($valid === []) {
            return null;
        }
        rsort($valid);

        return $valid[0];
    }

    /**
     * @param  array<string, mixed>  $record
     * @return list<string>
     */
    private function contentImages(array $record): array
    {
        $urls = [];
        $coverSrc = Safe::mediaUrl($record['image']['src'] ?? null);
        if ($coverSrc !== null) {
            $urls[$coverSrc] = true;
        }
        foreach ((array) ($record['photos'] ?? []) as $photo) {
            $src = Safe::mediaUrl($photo['src'] ?? null);
            if ($src !== null) {
                $urls[$src] = true;
            }
        }

        return array_keys($urls);
    }

    /**
     * @param  array<string, mixed>  $album
     * @return list<string>
     */
    private function albumImages(array $album): array
    {
        $urls = [];
        foreach ((array) ($album['photos'] ?? []) as $photo) {
            if (! is_array($photo)) {
                continue;
            }
            $src = Safe::mediaUrl($photo['src'] ?? null);
            if ($src !== null) {
                $urls[$src] = true;
            }
        }

        return array_keys($urls);
    }

    /** @return list<string> */
    private function singleImageList(mixed $src): array
    {
        $valid = Safe::mediaUrl($src);

        return $valid !== null ? [$valid] : [];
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

    /** Format YYYY-MM-DD dates cleanly as W3C Date without inventing time-of-day. */
    private function formatDate(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value)) !== 1) {
            return null;
        }

        return trim($value);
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
        $hasAlternates = false;
        $hasImages = false;
        foreach ($entries as $entry) {
            if ($entry['alternates'] !== []) {
                $hasAlternates = true;
            }
            if ($entry['images'] !== []) {
                $hasImages = true;
            }
            if ($hasAlternates && $hasImages) {
                break;
            }
        }

        $w = new XMLWriter;
        $w->openMemory();
        $w->setIndent(true);
        $w->setIndentString('  ');
        $w->startDocument('1.0', 'UTF-8');

        $w->startElement('urlset');
        $w->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        if ($hasAlternates) {
            $w->writeAttribute('xmlns:xhtml', 'http://www.w3.org/1999/xhtml');
        }
        if ($hasImages) {
            $w->writeAttribute('xmlns:image', 'http://www.google.com/schemas/sitemap-image/1.1');
        }

        foreach ($entries as $entry) {
            $w->startElement('url');
            $w->writeElement('loc', self::xmlText($entry['loc']));
            if ($entry['lastmod'] !== null) {
                $w->writeElement('lastmod', $entry['lastmod']);
            }

            foreach ($entry['alternates'] as $alt) {
                $w->startElement('xhtml:link');
                $w->writeAttribute('rel', 'alternate');
                $w->writeAttribute('hreflang', $alt['hreflang']);
                $w->writeAttribute('href', self::xmlText($alt['href']));
                $w->endElement();
            }

            foreach ($entry['images'] as $imageLoc) {
                $w->startElement('image:image');
                $w->writeElement('image:loc', self::xmlText($imageLoc));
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
