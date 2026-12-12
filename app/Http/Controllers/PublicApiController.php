<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Modules\ContentFiles\ContentFiles;
use App\Modules\PublicApi\CmsExtrasRepository;
use App\Modules\PublicApi\ContentPresenter;
use App\Modules\PublicApi\ContentRepository;
use App\Modules\PublicApi\HomepageResolver;
use App\Modules\PublicApi\SeoFilesBuilder;
use App\Modules\PublicApi\SiteRepository;
use App\Modules\PublicApi\Support\Html;
use App\Modules\PublicApi\Support\Text;
use App\Modules\PublicApi\VideoRepository;
use App\Support\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * The read-only API for the public site's build. Shapes: docs/backend.md.
 * Thin: visibility rules live in App\Modules\Cms\PublicVisibility, shapes in App\Modules\PublicApi.
 */
class PublicApiController extends Controller
{
    public function __construct(
        private readonly ContentRepository $content,
        private readonly VideoRepository $videos,
        private readonly SiteRepository $site,
        private readonly ContentFiles $files,
        private readonly CmsExtrasRepository $extras,
    ) {}

    /** GET /public/settings: identity, contact, languages, maintenance, SEO, redirects, social, taxonomy. */
    public function settings(): JsonResponse
    {
        return response()->json([
            ...$this->extras->settings(),
            // Not in the CMS: from content/settings.json.
            'staffEmailUrl' => $this->files->read('settings.json')['staffEmailUrl'] ?? null,
            'seo' => $this->extras->seo(),
            'redirects' => $this->extras->redirects(),
            // The official accounts (C102), from the CMS's "social" menu; citizen channels are on /public/citizen-page.
            'social' => $this->site->social(now()),
            'categories' => $this->site->categories(),
            'tags' => $this->site->tags(now()),
        ]);
    }

    /** With ?lang: that language's menus (links to items not available in it are left out). */
    public function menus(Request $request): JsonResponse
    {
        return response()->json(['menus' => $this->site->menus(now(), $this->langQuery($request))]);
    }

    /** Lists are paged so no request can return or load an unbounded amount of data. */
    public const PER_PAGE = 200;

    /** The only values of ?lang (anything else, an empty value or an array: 422). */
    private const LANG_RULE = ['sometimes', 'required', 'string', 'in:ar,en,ku,syr'];

    public function contentIndex(Request $request): JsonResponse
    {
        ['type' => $type, 'page' => $page, 'lang' => $lang] = $this->listQuery($request, ['type' => ['nullable', 'string', 'in:'.implode(',', array_keys(ContentRepository::SECTIONS))]]);

        return $this->contentList($type, $page, $lang);
    }

    /** GET /public/announcements: the announcements on the site now (inside their publish/expire window). */
    public function announcements(Request $request): JsonResponse
    {
        ['page' => $page, 'lang' => $lang] = $this->listQuery($request);

        return $this->contentList('announcement', $page, $lang);
    }

    /** With $lang, only items available in that language; paging and totals count only those. */
    private function contentList(?string $type, int $page, ?string $lang): JsonResponse
    {
        $ids = array_keys(array_filter($this->content->index(now()), static fn (array $r): bool => ($type === null || $r['type'] === $type)
            && ($lang === null || in_array($lang, $r['langs'], true))));
        [$pageIds, $meta] = $this->paginate($ids, $page);
        $records = $this->content->many($pageIds, now());
        $videos = $this->videos->byIds(array_column($records, 'videoId'));

        return response()->json([
            'items' => array_values(array_map(static fn (array $r) => ContentPresenter::summary($r, $videos), $records)),
            ...$meta,
        ]);
    }

    /** With ?lang: 404 unless the item is available in that language. */
    public function contentShow(Request $request, string $slug): JsonResponse
    {
        $lang = $this->langQuery($request);
        $record = $this->content->bySlug($slug, now()) ?? throw ApiException::notFound('Content');
        if ($lang !== null && ! in_array($lang, $record['languages'], true)) {
            throw ApiException::notFound('Content');
        }
        $video = $record['videoId'] !== null ? ($this->videos->byIds([$record['videoId']])[$record['videoId']] ?? null) : null;

        return response()->json(ContentPresenter::full($record, $video));
    }

    /**
     * GET /public/videos: public, playable library videos attached to NO content item at all. A video
     * attached to any item, whatever the item's status (draft, scheduled, expired), is left out: it
     * appears with its item in /public/content when, and only while, the item is public.
     * If the attached videos can't be known (views mode without public_site_video_links), none is listed.
     * With ?lang, only videos with a public title in that language (VideoRepository::texts): today
     * Arabic only (the CMS's single name), per language once the CMS has video translations.
     */
    public function videos(Request $request): JsonResponse
    {
        ['page' => $page, 'lang' => $lang] = $this->listQuery($request);

        $attached = $this->videos->attachedIds();
        if ($attached === null) {
            Log::warning('The public_site_video_links view is missing: /public/videos lists nothing. Run php artisan site:grants-sql.');
        }
        // Page on ids first, then load only that page (captions and transcripts are heavy).
        $ids = $attached === null ? [] : array_values(array_filter($this->videos->libraryIds(), static fn (string $id): bool => ! isset($attached[$id])));
        if ($lang !== null) {
            $texts = $this->videos->texts($ids);
            $ids = array_values(array_filter($ids, static fn (string $id): bool => in_array($lang, $texts[$id]['languages'], true)));
        }
        [$pageIds, $meta] = $this->paginate($ids, $page);
        $videos = $this->videos->byIds($pageIds);

        return response()->json(['videos' => array_values(array_filter(array_map(static fn (string $id): ?array => $videos[$id] ?? null, $pageIds))), ...$meta]);
    }

    /**
     * Validates list query strings: only the given keys plus page and lang; arrays and junk are 422.
     *
     * @param  array<string, list<string>>  $extra
     * @return array{type: ?string, page: int, lang: ?string}
     */
    private function listQuery(Request $request, array $extra = []): array
    {
        $unknown = array_diff(array_keys($request->query()), ['page', 'lang', ...array_keys($extra)]);
        if ($unknown !== []) {
            throw ApiException::validation('Unknown query parameter.', [(string) reset($unknown) => 'unknown']);
        }
        $data = $request->validate([...$extra, 'page' => ['nullable', 'integer', 'min:1', 'max:100000'], 'lang' => self::LANG_RULE]);

        return ['type' => $data['type'] ?? null, 'page' => (int) ($data['page'] ?? 1), 'lang' => self::exactLang($request, $data['lang'] ?? null)];
    }

    /** Endpoints whose only query parameter is ?lang (ar, en, ku, syr); anything else is 422. */
    private function langQuery(Request $request): ?string
    {
        $unknown = array_diff(array_keys($request->query()), ['lang']);
        if ($unknown !== []) {
            throw ApiException::validation('Unknown query parameter.', [(string) reset($unknown) => 'unknown']);
        }

        return self::exactLang($request, $request->validate(['lang' => self::LANG_RULE])['lang'] ?? null);
    }

    /**
     * Laravel trims query values before validation (" ku", "ku\0" become "ku"): ?lang must be exactly
     * one of the four values as sent, so the raw query string is checked too.
     */
    private static function exactLang(Request $request, ?string $lang): ?string
    {
        parse_str((string) $request->server('QUERY_STRING', ''), $raw);
        if (array_key_exists('lang', $raw) && $raw['lang'] !== $lang) {
            throw ApiException::validation('Validation failed.', ['lang' => 'invalid']);
        }

        return $lang;
    }

    /**
     * @param  list<string>  $ids
     * @return array{0: list<string>, 1: array{page: int, perPage: int, total: int, pages: int}}
     */
    private function paginate(array $ids, int $page): array
    {
        $total = count($ids);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        if ($page > $pages) {
            throw ApiException::validation('Page out of range.', ['page' => 'range']);
        }

        return [
            array_slice($ids, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            ['page' => $page, 'perPage' => self::PER_PAGE, 'total' => $total, 'pages' => $pages],
        ];
    }

    public function people(): JsonResponse
    {
        return response()->json(['people' => $this->site->people()]);
    }

    public function committees(Request $request): JsonResponse
    {
        return response()->json(['committees' => $this->site->committees(now(), $this->langQuery($request))]);
    }

    public function homepage(Request $request, HomepageResolver $homepage): JsonResponse
    {
        return response()->json(['blocks' => $homepage->blocks(now(), $this->langQuery($request))]);
    }

    public function file(string $name): JsonResponse
    {
        return response()->json($this->files->read("{$name}.json"));
    }

    /** GET /public/sitemap.xml: canonical multilingual + image XML sitemap built server-side. */
    public function sitemapXml(SeoFilesBuilder $seo): Response
    {
        return response($seo->buildSitemap(now()), 200, [
            'Content-Type' => 'application/xml; charset=utf-8',
        ]);
    }

    /** GET /public/robots.txt: canonical crawler policy + Sitemap directive built server-side. */
    public function robotsTxt(SeoFilesBuilder $seo): Response
    {
        return response($seo->buildRobots(now()), 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    private function biographyPage(): ?array
    {
        $code = $this->files->read('settings.json')['biographyPersonCode'] ?? null;

        return $this->site->biography(is_string($code) ? $code : null);
    }

    public function programme(Request $request): JsonResponse
    {
        return response()->json(['files' => $this->extras->programme(now(), $this->langQuery($request))]);
    }

    /** Served at their own paths (/public/faq, /public/citizen-page), not under /public/info-pages. */
    private const OWN_PATH = ['faq', 'citizen-affairs'];

    /** GET /public/info-pages: the keys of the fixed pages (CMS info pages, biography, content/pages/*.json). */
    public function infoPages(): JsonResponse
    {
        $keys = array_values(array_diff($this->extras->infoPageKeys(), self::OWN_PATH));
        if ($this->biographyPage() !== null) {
            $keys[] = 'biography';
        }
        foreach ($this->files->all() as $relative) {
            if (preg_match('#^pages/([a-z0-9-]+)\.json$#', $relative, $m) && ! in_array($m[1], $keys, true)) {
                $keys[] = $m[1];
            }
        }

        return response()->json(['pages' => $keys]);
    }

    public function faq(): JsonResponse
    {
        return response()->json($this->extras->infoPage('faq') ?? throw ApiException::notFound('Page'));
    }

    public function citizenPage(): JsonResponse
    {
        return response()->json($this->extras->infoPage('citizen-affairs') ?? throw ApiException::notFound('Page'));
    }

    public function infoPage(string $key): JsonResponse
    {
        if (in_array($key, self::OWN_PATH, true)) {
            throw ApiException::notFound('Page');
        }
        $fromCms = $key === 'biography' ? $this->biographyPage() : $this->extras->infoPage($key);
        if ($fromCms !== null) {
            return response()->json($fromCms);
        }

        $page = $this->files->read("pages/{$key}.json");
        $body = [];
        foreach (Text::LANGS as $lang) {
            $body[$lang] = isset($page['body'][$lang]) ? Html::fromDoc($page['body'][$lang]) : null;
        }

        return response()->json([...$page, 'key' => $key, 'source' => 'file', 'body' => $body]);
    }
}
