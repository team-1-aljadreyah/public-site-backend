<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Modules\ContentFiles\ContentFiles;
use App\Modules\PublicApi\CmsExtrasRepository;
use App\Modules\PublicApi\ContentPresenter;
use App\Modules\PublicApi\ContentRepository;
use App\Modules\PublicApi\HomepageResolver;
use App\Modules\PublicApi\SiteRepository;
use App\Modules\PublicApi\Support\Safe;
use App\Modules\PublicApi\Support\Text;
use App\Modules\PublicApi\VideoRepository;
use App\Support\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

    public function site(): JsonResponse
    {
        $settings = $this->extras->settings();

        return response()->json([
            ...$settings,
            // Not in the CMS: from content/settings.json.
            'staffEmailUrl' => $this->files->read('settings.json')['staffEmailUrl'] ?? null,
            'seo' => $this->extras->seo(),
            'redirects' => $this->extras->redirects(),
            // The official accounts (C102), from the CMS's "social" menu; citizen channels are on /pages/citizen-affairs.
            'social' => $this->site->social(now()),
            'menus' => $this->site->menus(now()),
            'categories' => $this->site->categories(),
            'tags' => $this->site->tags(),
        ]);
    }

    /** Lists are paged so no request can return or load an unbounded amount of data. */
    public const PER_PAGE = 200;

    public function contentIndex(Request $request): JsonResponse
    {
        ['type' => $type, 'page' => $page] = $this->listQuery($request, ['type' => ['nullable', 'string', 'in:'.implode(',', array_keys(ContentRepository::SECTIONS))]]);

        $ids = array_keys(array_filter($this->content->index(now()), static fn (array $r): bool => $type === null || $r['type'] === $type));
        [$pageIds, $meta] = $this->paginate($ids, $page);
        $records = $this->content->many($pageIds, now());
        $videos = $this->videos->byIds(array_column($records, 'videoId'));

        return response()->json([
            'items' => array_values(array_map(static fn (array $r) => ContentPresenter::summary($r, $videos), $records)),
            ...$meta,
        ]);
    }

    public function contentShow(string $slug): JsonResponse
    {
        $record = $this->content->bySlug($slug, now()) ?? throw ApiException::notFound('Content');
        $video = $record['videoId'] !== null ? ($this->videos->byIds([$record['videoId']])[$record['videoId']] ?? null) : null;

        return response()->json(ContentPresenter::full($record, $video));
    }

    /**
     * Every public, playable video of the library: those attached to a public item carry the
     * item's slug, type, date and titles; library-only videos have null there.
     */
    public function videos(Request $request): JsonResponse
    {
        ['page' => $page] = $this->listQuery($request);

        $library = $this->videos->library();
        // Newest public item per video.
        $itemOf = [];
        foreach ($this->content->index(now()) as $id => $r) {
            if ($r['videoId'] !== null && isset($library[$r['videoId']]) && ! isset($itemOf[$r['videoId']])) {
                $itemOf[$r['videoId']] = $id;
            }
        }
        [$pageIds, $meta] = $this->paginate(array_keys($library), $page);
        $items = $this->content->many(array_values(array_intersect_key($itemOf, array_flip($pageIds))), now());

        $out = [];
        foreach ($pageIds as $mediaId) {
            $item = isset($itemOf[$mediaId]) ? ($items[$itemOf[$mediaId]] ?? null) : null;
            $titles = null;
            if ($item !== null) {
                $titles = [];
                foreach (ContentPresenter::texts($item, false) as $lang => $t) {
                    $titles[$lang] = $t['title'] ?? null;
                }
            }
            $out[] = [
                ...$library[$mediaId],
                'contentSlug' => $item['slug'] ?? null,
                'type' => $item['type'] ?? null,
                'publishAt' => $item['date'] ?? null,
                'title' => $titles,
            ];
        }

        return response()->json(['videos' => $out, ...$meta]);
    }

    /**
     * Validates list query strings: only the given keys plus page; arrays and junk are 422.
     *
     * @param  array<string, list<string>>  $extra
     * @return array{type: ?string, page: int}
     */
    private function listQuery(Request $request, array $extra = []): array
    {
        $unknown = array_diff(array_keys($request->query()), ['page', ...array_keys($extra)]);
        if ($unknown !== []) {
            throw ApiException::validation('Unknown query parameter.', [(string) reset($unknown) => 'unknown']);
        }
        $data = $request->validate([...$extra, 'page' => ['nullable', 'integer', 'min:1', 'max:100000']]);

        return ['type' => $data['type'] ?? null, 'page' => (int) ($data['page'] ?? 1)];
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

    public function committees(): JsonResponse
    {
        return response()->json(['committees' => $this->site->committees(now())]);
    }

    public function homepage(HomepageResolver $homepage): JsonResponse
    {
        return response()->json(['blocks' => $homepage->blocks(now())]);
    }

    public function file(string $name): JsonResponse
    {
        return response()->json($this->files->read("{$name}.json"));
    }

    private function biographyPage(): ?array
    {
        $code = $this->files->read('settings.json')['biographyPersonCode'] ?? null;

        return $this->site->biography(is_string($code) ? $code : null);
    }

    public function programme(): JsonResponse
    {
        return response()->json(['files' => $this->extras->programme(now())]);
    }

    /** Fixed pages: the CMS's info pages (v2), then pages kept as content/pages/*.json. */
    public function pages(): JsonResponse
    {
        $keys = $this->extras->infoPageKeys();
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

    public function page(string $key): JsonResponse
    {
        $fromCms = $key === 'biography' ? $this->biographyPage() : $this->extras->infoPage($key);
        if ($fromCms !== null) {
            return response()->json($fromCms);
        }

        $page = $this->files->read("pages/{$key}.json");
        $body = [];
        foreach (Text::LANGS as $lang) {
            $body[$lang] = isset($page['body'][$lang]) ? Safe::doc($page['body'][$lang]) : null;
        }

        return response()->json([...$page, 'key' => $key, 'source' => 'file', 'body' => $body]);
    }
}
