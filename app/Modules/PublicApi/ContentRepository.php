<?php

declare(strict_types=1);

namespace App\Modules\PublicApi;

use App\Modules\Cms\CmsFeatures;
use App\Modules\Cms\PublicVisibility as V;
use App\Modules\PublicApi\Support\Fields;
use App\Modules\PublicApi\Support\Html;
use App\Modules\PublicApi\Support\Media;
use App\Modules\PublicApi\Support\Safe;
use App\Modules\PublicApi\Support\Text;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The content items visible right now, memoised per request.
 *
 * Cost is kept flat as the archive grows:
 * - index(): light queries (ids, type, category, video, dates, two slug columns) → slug and sort
 *   order of every item. Menus, homepage, committees and list paging only need this.
 * - many(): the given items with texts but WITHOUT bodies (one page of a list).
 * - bySlug(): a single item with bodies (detail page).
 *
 * An item is available in a language when that translation is public (approved, or the live
 * snapshot while it is re-edited) AND has a title. Arabic, the original, always is. A language the
 * item isn't available in has texts[lang] = null and is missing from `languages`.
 *
 * Record (internal, not the API shape):
 *   id, slug, type, section, categoryId, art, videoId, date, updated, fields, files, languages,
 *   texts: { lang: { title, summary, body?, seoTitle, seoDescription } | null },
 *   tags: [id], people: [{ id, role }]
 */
final class ContentRepository
{
    /** CMS type → the site's section (its URL segment and list page). */
    public const SECTIONS = [
        'news' => 'news',
        'activity' => 'activities',
        'visit' => 'visits',
        'statement' => 'statements',
        'speech' => 'speeches',
        'decision' => 'decisions',
        'announcement' => 'announcements',
        'page' => 'pages',
    ];

    private const ITEM_COLUMNS = ['id', 'type', 'category_id', 'art', 'video_id', 'publish_at', 'expire_at', 'fields_json', 'files_json', 'updated_at'];

    /** @var array<string, mixed> */
    private array $memo = [];

    /**
     * Every visible item's slug and sort keys, newest first.
     *
     * @return array<string, array{slug: string, date: ?string, type: string, categoryId: ?string, videoId: ?string, langs: list<string>}> id => …
     */
    public function index(CarbonInterface $now): array
    {
        return $this->memo['index:'.$now->getTimestamp()] ??= $this->loadIndex($now);
    }

    /** @return array<string, string> content id => slug, visible items only */
    public function slugs(CarbonInterface $now): array
    {
        return array_map(static fn (array $r): string => $r['slug'], $this->index($now));
    }

    /**
     * A link to a content item, for menus, homepage, committees and programme files: its slug and
     * the languages it is available in. Null when the item isn't public, or (with $lang) isn't
     * available in that language.
     *
     * @return array{slug: string, languages: list<string>}|null
     */
    public function link(string $id, CarbonInterface $now, ?string $lang = null): ?array
    {
        $r = $this->index($now)[$id] ?? null;
        if ($r === null || ($lang !== null && ! in_array($lang, $r['langs'], true))) {
            return null;
        }

        return ['slug' => $r['slug'], 'languages' => $r['langs']];
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array<string, mixed>> id => record (no bodies), newest first
     */
    public function many(array $ids, CarbonInterface $now): array
    {
        return $this->load($now, $ids, false);
    }

    /** One item with its bodies, or null if no visible item has this slug. */
    public function bySlug(string $slug, CarbonInterface $now): ?array
    {
        $id = array_search($slug, $this->slugs($now), true);

        return $id === false ? null : ($this->load($now, [(string) $id], true)[$id] ?? null);
    }

    /** @return array<string, array{slug: string, date: ?string}> */
    private function loadIndex(CarbonInterface $now): array
    {
        $rows = V::contentItems($now)->get(['id', 'type', 'category_id', 'video_id', 'publish_at', 'updated_at']);
        if ($rows->isEmpty()) {
            return [];
        }

        $slugs = [];
        foreach (V::db()->table('content_translations')->whereIn('content_id', V::contentItems($now)->select('id'))
            ->where('lang', V::ORIGINAL_LANG)->get(['content_id', 'seo_slug']) as $r) {
            $slugs[$r->content_id]['ar'] = is_string($r->seo_slug) ? $r->seo_slug : null;
        }
        $langs = [];
        foreach (V::translations($now)->get($this->translationColumns(['content_id', 'lang', 'seo_slug', 'title'])) as $r) {
            try {
                // A public translation without a title doesn't count: the item isn't in that language.
                $title = V::usesSnapshot($r) ? ($this->snapshot($r)['title'] ?? null) : $r->title;
                if (! is_string($title) || trim($title) === '') {
                    continue;
                }
                if ($r->lang === 'en') {
                    // While a public English translation is re-edited (v2), its live slug is the snapshot's.
                    $slug = V::usesSnapshot($r) ? ($this->snapshot($r)['seo']['slug'] ?? null) : $r->seo_slug;
                    $slugs[$r->content_id]['en'] = is_string($slug) ? $slug : null;
                }
                $langs[$r->content_id][] = $r->lang;
            } catch (Throwable $e) {
                self::skipped('translation', $r->content_id, $e);
            }
        }

        $index = [];
        foreach ($rows as $row) {
            try {
                $index[$row->id] = self::indexEntry($row, $slugs, $langs);
            } catch (Throwable $e) {
                self::skipped('item', $row->id, $e); // one bad row is left out; the others are served
            }
        }
        $this->assignSlugs($index);
        uasort($index, static fn (array $a, array $b): int => [$b['date'], self::key($b)] <=> [$a['date'], self::key($a)]);

        return array_map(static fn (array $r): array => [
            'slug' => $r['slug'], 'date' => $r['date'], 'type' => $r['type'], 'categoryId' => $r['categoryId'], 'videoId' => $r['videoId'], 'langs' => $r['langs'],
        ], $index);
    }

    /** Logs (ids and the error class only, never content) and leaves out one malformed CMS row. */
    private static function skipped(string $what, mixed $id, Throwable $e): void
    {
        Log::warning("Skipped a malformed CMS content {$what}.", ['id' => is_scalar($id) ? (string) $id : null, 'error' => class_basename($e)]);
    }

    /**
     * @param  array<string, array<string, ?string>>  $slugs
     * @param  array<string, list<string>>  $langs
     * @return array<string, mixed>
     */
    private static function indexEntry(object $row, array $slugs, array $langs): array
    {
        return [
            'id' => (string) $row->id,
            'type' => (string) $row->type,
            'categoryId' => $row->category_id,
            'videoId' => $row->video_id,
            'slug' => '',
            'date' => Text::iso($row->publish_at) ?? Text::iso($row->updated_at),
            'ar' => $slugs[$row->id]['ar'] ?? null,
            'en' => $slugs[$row->id]['en'] ?? null,
            // Languages this item is public in (Arabic always): per-language homepage blocks.
            'langs' => array_values(array_intersect(Text::LANGS, ['ar', ...($langs[$row->id] ?? [])])),
        ];
    }

    /**
     * @param  list<string>  $onlyIds
     * @return array<string, array<string, mixed>>
     */
    private function load(CarbonInterface $now, array $onlyIds, bool $withBody): array
    {
        $index = $this->index($now);
        $ids = array_values(array_filter($onlyIds, static fn (string $id): bool => isset($index[$id])));
        if ($ids === []) {
            return [];
        }

        $db = V::db();
        $textColumns = ['content_id', 'lang', 'title', 'summary', 'seo_slug', 'seo_title', 'seo_description'];
        if ($withBody) {
            $textColumns[] = 'body_json';
        }

        $records = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $features = app(CmsFeatures::class);
            $items = V::contentItems($now)->whereIn('id', $chunk)
                ->get([...self::ITEM_COLUMNS, ...($features->noindex() ? ['noindex'] : []), ...($features->albums() ? ['photos_json'] : [])])
                ->keyBy('id');
            // One query for every picture id of this page (covers and albums).
            $albums = [];
            foreach ($items as $id => $item) {
                $albums[$id] = array_values(array_filter(
                    array_slice((array) Text::json($item->photos_json ?? null, []), 0, 30),
                    static fn ($m): bool => is_string($m) && MediaLibrary::isId($m)
                ));
            }
            $fileIds = [];
            foreach ($items as $item) {
                foreach (array_slice((array) Text::json($item->files_json, []), 0, 50) as $f) {
                    $fileIds[] = is_array($f) ? ($f['mediaId'] ?? null) : null;
                }
            }
            app(MediaLibrary::class)->prefetch([...$items->pluck('art')->all(), ...array_merge([], ...array_values($albums)), ...$fileIds]);

            $texts = [];
            foreach ($db->table('content_translations')->whereIn('content_id', $chunk)->where('lang', V::ORIGINAL_LANG)->get($textColumns) as $row) {
                $texts[$row->content_id]['ar'] = $row;
            }
            foreach (V::translations($now)->whereIn('content_id', $chunk)->get($this->translationColumns($textColumns)) as $row) {
                $texts[$row->content_id][$row->lang] = $row;
            }

            $tags = [];
            foreach ($db->table('content_tags')->whereIn('content_id', $chunk)->orderBy('tag_id')->get(['content_id', 'tag_id']) as $row) {
                $tags[$row->content_id][] = $row->tag_id;
            }

            // Only people with an approved public snapshot may be linked.
            $people = [];
            foreach ($db->table('content_people')->whereIn('content_id', $chunk)
                ->whereIn('person_id', V::people()->select('id'))
                ->orderBy('sort_order')->get(['content_id', 'person_id', 'role']) as $row) {
                $people[$row->content_id][] = ['id' => $row->person_id, 'role' => $row->role];
            }

            foreach ($items as $id => $item) {
                $byLang = [];
                foreach (Text::LANGS as $lang) {
                    $row = $texts[$id][$lang] ?? null;
                    // Only the languages the item is available in (a public translation with a title).
                    $byLang[$lang] = ($row === null || ! in_array($lang, $index[$id]['langs'], true)) ? null : $this->texts($row, $withBody);
                }

                $records[$id] = [
                    'id' => $id,
                    'slug' => $index[$id]['slug'],
                    'type' => $item->type,
                    'section' => self::SECTIONS[$item->type] ?? 'news',
                    'categoryId' => $item->category_id,
                    ...Media::ref($item->art),
                    'noindex' => (bool) ($item->noindex ?? false),
                    // The album after the cover (CMS C100): public images only, in the CMS's order.
                    'photos' => array_values(array_filter(array_map(
                        static fn (string $m): ?array => app(MediaLibrary::class)->image($m), $albums[$id]
                    ))),
                    'videoId' => $item->video_id,
                    'date' => $index[$id]['date'],
                    'updated' => Text::iso($item->updated_at),
                    'fields' => Fields::for($item->type, (array) Text::json($item->fields_json, []), $item->expire_at),
                    'files' => $this->files(Text::json($item->files_json, [])),
                    'texts' => $byLang,
                    'languages' => $index[$id]['langs'],
                    'tags' => $tags[$id] ?? [],
                    'people' => $people[$id] ?? [],
                ];
            }
        }

        // Same order as the index (newest first).
        return array_replace(array_intersect_key($index, $records), $records);
    }

    /**
     * The public text of one translation row: its own columns, or (CMS v2, re-edited after approval)
     * the last approved snapshot, never the unapproved draft in the row.
     *
     * @return array{title: string, summary: string, seoTitle: string, seoDescription: string, body?: array}
     */
    private function texts(object $row, bool $withBody): array
    {
        if (V::usesSnapshot($row)) {
            $snap = $this->snapshot($row);
            $seo = is_array($snap['seo'] ?? null) ? $snap['seo'] : [];

            return [
                'title' => is_string($snap['title'] ?? null) ? $snap['title'] : '',
                'summary' => is_string($snap['summary'] ?? null) ? $snap['summary'] : '',
                'seoSlug' => is_string($seo['slug'] ?? null) ? $seo['slug'] : null,
                'seoTitle' => is_string($seo['title'] ?? null) ? $seo['title'] : '',
                'seoDescription' => is_string($seo['description'] ?? null) ? $seo['description'] : '',
            ] + ($withBody ? ['body' => Html::fromDoc($snap['body'] ?? null)] : []);
        }

        return [
            'title' => (string) $row->title,
            'summary' => (string) $row->summary,
            'seoSlug' => $row->seo_slug ?? null,
            'seoTitle' => (string) $row->seo_title,
            'seoDescription' => (string) $row->seo_description,
        ] + ($withBody ? ['body' => Html::fromDoc(Text::json($row->body_json, null))] : []);
    }

    /** @return array<string, mixed> */
    private function snapshot(object $row): array
    {
        $snap = Text::json($row->live_snapshot_json ?? null, []);

        return is_array($snap) ? $snap : [];
    }

    /**
     * Translation columns to select; with v2 snapshots also status/live/live_snapshot_json.
     *
     * @param  list<string>  $columns
     * @return list<string>
     */
    private function translationColumns(array $columns): array
    {
        return app(CmsFeatures::class)->translationSnapshots()
            ? array_values(array_unique([...$columns, 'status', 'live', 'live_snapshot_json']))
            : $columns;
    }

    /**
     * One slug per item, the same in every language, unique across all types.
     * The CMS keeps an optional slug per language, unique only within a type, so:
     *   1. the Arabic SEO slug, if it is a plain ASCII slug (editors can type an English one there);
     *   2. else the English SEO slug, but only if the English translation is public;
     *   3. else the item's id (always unique and stable).
     * A slug used by two visible items gets "-" + the last 6 characters of the id on all but the oldest.
     */
    private function assignSlugs(array &$index): void
    {
        // At most 93 characters, so even with the 7-character suffix below a slug stays within 100.
        $ascii = static fn (?string $s): ?string => ($s !== null && strlen($s) <= 93) ? Safe::slug($s) : null;

        foreach ($index as $id => &$r) {
            $r['slug'] = $ascii($r['ar']) ?? $ascii($r['en']) ?? self::idSlug((string) $id);
        }
        unset($r);

        $byOldest = $index;
        uasort($byOldest, static fn (array $a, array $b): int => [$a['date'], self::key($a)] <=> [$b['date'], self::key($b)]);
        $taken = [];
        foreach ($byOldest as $id => $r) {
            $slug = $r['slug'];
            if (isset($taken[$slug])) {
                $slug .= '-'.substr(self::idSlug((string) $id), -6);
            }
            $taken[$slug] = true;
            $index[$id]['slug'] = $slug;
        }
    }

    /** The id as a slug: lowercase, anything outside [a-z0-9] becomes "-", at most 93 characters. */
    private static function idSlug(string $id): string
    {
        return trim(substr(trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($id)), '-'), 0, 93), '-') ?: 'item';
    }

    /** Tie-break for items published at the same second: the id (stable). */
    private static function key(array $r): string
    {
        return $r['id'];
    }

    /**
     * Attached files: the CMS stores { name, kind, size, url? }. `url` is an https:// address for a
     * public file (https://<storage>/public/…) or the CMS's logged-in path /api/v1/media/{id}/download
     * for a private one: only public media-host URLs pass (Safe::mediaUrl). A file without a public URL is
     * left out completely: not even its name or size is shown.
     * A `mediaId` (if the CMS ever adds one) wins: only the public-media view's URL is used, so a file
     * made private after it was attached disappears even if its old public url is still stored.
     *
     * @return list<array{name: string, kind: ?string, size: ?string, url: string}>
     */
    private function files(mixed $raw): array
    {
        $out = [];
        $media = app(MediaLibrary::class);
        foreach (is_array($raw) ? array_slice($raw, 0, 50) : [] as $file) {
            if (is_array($file) && is_string($file['name'] ?? null) && trim($file['name']) !== '') {
                $mediaId = $file['mediaId'] ?? null;
                $public = $media->file($mediaId);
                // With a media id, the public-media view decides: a stored url of a file that has
                // since been made private (or deleted) is never served.
                $url = is_string($mediaId) && MediaLibrary::isId($mediaId)
                    ? ($public['url'] ?? null)
                    : Safe::mediaUrl($file['url'] ?? null);
                if ($url === null) {
                    continue; // private (or unreadable): nothing about it leaves this API
                }
                $out[] = [
                    'name' => mb_substr(trim($file['name']), 0, 255),
                    'kind' => Safe::name($file['kind'] ?? null),
                    'size' => is_string($file['size'] ?? null) ? mb_substr($file['size'], 0, 32) : ($public['size'] ?? null),
                    'url' => $url,
                ];
            }
        }

        return $out;
    }
}
