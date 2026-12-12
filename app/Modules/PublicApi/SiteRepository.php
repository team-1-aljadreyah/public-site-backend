<?php

declare(strict_types=1);

namespace App\Modules\PublicApi;

use App\Modules\Cms\PublicVisibility as V;
use App\Modules\PublicApi\Support\Media;
use App\Modules\PublicApi\Support\Safe;
use App\Modules\PublicApi\Support\Text;
use Carbon\CarbonInterface;

/** Menus, taxonomy, people and committees: the live/approved parts of the CMS. */
final class SiteRepository
{
    /** Sections a menu or homepage link may point at (cms-backend v2 MenuService::SITE_SECTIONS). */
    public const SECTIONS = [
        'home', 'about', 'biography', 'structure', 'news', 'activities', 'visits', 'statements',
        'speeches', 'committees', 'programme', 'decisions', 'photos', 'videos', 'downloads',
        'archive', 'announcements', 'contact', 'gov-links', 'privacy', 'sitemap', 'search',
    ];

    /** Social platforms (CMS contract C102). YouTube is never one of them. */
    public const PLATFORMS = ['facebook', 'x', 'instagram', 'tiktok', 'threads', 'telegram'];

    public function __construct(private readonly ContentRepository $content) {}

    /**
     * Links the CMS can point at (menus, homepage links) → site paths without the /{lang} prefix.
     * A link to content that isn't visible (or, with $lang, isn't available in that language) is
     * dropped; a content link carries the languages its item is available in. A category has no page
     * on the site yet (href null).
     *
     * @return array{kind: string, href: ?string, contentSlug?: string, languages?: list<string>, categoryId?: string}|null
     */
    public function resolveTarget(array $target, CarbonInterface $now, ?string $lang = null): ?array
    {
        $kind = Text::str($target['kind'] ?? '');

        return match ($kind) {
            'url' => ($url = Safe::httpsUrl($target['url'] ?? null)) !== null ? ['kind' => 'url', 'href' => $url] : null,
            'section' => in_array($section = Text::str($target['section'] ?? ''), self::SECTIONS, true)
                ? ['kind' => 'section', 'href' => $section === 'home' ? '/' : '/'.$section]
                : null,
            'content' => ($link = $this->content->link(Text::str($target['id'] ?? ''), $now, $lang)) !== null
                ? ['kind' => 'content', 'href' => '/news/'.$link['slug'], 'contentSlug' => $link['slug'], 'languages' => $link['languages']]
                : null,
            'category' => ($cat = Safe::name($target['id'] ?? null)) !== null ? ['kind' => 'category', 'href' => null, 'categoryId' => $cat] : null,
            default => null,
        };
    }

    /**
     * The live menus; with $lang, links to items not available in that language are left out.
     *
     * @return array{main: list<array>, footer: list<array>, social: list<array>}
     */
    public function menus(CarbonInterface $now, ?string $lang = null): array
    {
        $out = ['main' => [], 'footer' => [], 'social' => []];
        foreach (V::liveMenus()->get(['menu_key', 'snapshot_json']) as $row) {
            if (array_key_exists($row->menu_key, $out)) {
                $out[$row->menu_key] = $this->menuItems((array) Text::json($row->snapshot_json, []), $now, $lang);
            }
        }

        return $out;
    }

    private function menuItems(array $items, CarbonInterface $now, ?string $lang): array
    {
        $out = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $target = $this->resolveTarget((array) ($item['target'] ?? []), $now, $lang);
            if ($target === null) {
                continue; // unknown target, unpublished content, or content not in this language: leave it out
            }
            $node = [
                'id' => Text::str($item['id'] ?? ''),
                'label' => Text::l((array) ($item['label'] ?? [])),
                ...$target,
            ];
            if (in_array($item['platform'] ?? null, self::PLATFORMS, true)) {
                $node['platform'] = $item['platform'];
            }
            if (! empty($item['children']) && is_array($item['children'])) {
                $node['children'] = $this->menuItems($item['children'], $now, $lang);
            }
            $out[] = $node;
        }

        return $out;
    }

    /**
     * The official accounts (C102), from the live "social" menu: platform, handle (the item's label)
     * and https URL. Unknown platforms, YouTube and bad links are left out.
     *
     * @return list<array{platform: string, handle: array, url: string}>
     */
    public function social(CarbonInterface $now): array
    {
        $out = [];
        foreach ($this->menus($now)['social'] as $item) {
            if (in_array($item['platform'] ?? null, self::PLATFORMS, true) && ($item['kind'] ?? null) === 'url') {
                $out[] = ['platform' => $item['platform'], 'handle' => $item['label'], 'url' => $item['href']];
            }
        }

        return $out;
    }

    /**
     * The biography page: the approved record of one person (content/settings.json biographyPersonCode).
     * Name, current title, portrait, bio and the CV (positions with their years). Never the email.
     *
     * @return array<string, mixed>|null
     */
    public function biography(?string $code): ?array
    {
        if ($code === null || ! preg_match('/^P-[A-Z0-9]{1,20}$/', $code)) {
            return null;
        }
        $person = collect($this->people())->firstWhere('code', $code);
        if ($person === null) {
            return null; // not approved (or not existing): no page
        }
        $entries = $person['positions'];
        usort($entries, static fn (array $a, array $b): int => strcmp((string) $b['start'], (string) $a['start']));
        $current = collect($entries)->first(static fn (array $p): bool => $p['end'] === null);

        return [
            'key' => 'biography',
            'source' => 'cms',
            'name' => $person['name'],
            'title' => $current['title'] ?? null,
            'portrait' => $person['portrait'],
            'website' => $person['website'],
            'bio' => $person['bio'],
            'entries' => array_map(static fn (array $p): array => [
                ...$p,
                'startYear' => $p['start'] !== null ? (int) substr($p['start'], 0, 4) : null,
                'endYear' => $p['end'] !== null ? (int) substr($p['end'], 0, 4) : null,
            ], $entries),
        ];
    }

    /** @return list<array> active categories only (a sub-category also needs an active parent) */
    public function categories(): array
    {
        $db = V::db();
        $rows = $db->table('categories')->where('active', true)->orderByRaw('parent_id is not null')->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'parent_id', 'sort_order', 'active']);
        $active = $rows->pluck('id')->flip();
        $rows = $rows->filter(static fn ($r): bool => $r->parent_id === null || $active->has($r->parent_id));
        if ($rows->isEmpty()) {
            return [];
        }
        $texts = [];
        foreach ($db->table('category_translations')->whereIn('category_id', $rows->pluck('id')->all())->get(['category_id', 'lang', 'name', 'slug']) as $row) {
            $texts[$row->category_id]['name'][$row->lang] = $row->name;
            $texts[$row->category_id]['slug'][$row->lang] = $row->slug;
        }

        return $rows
            ->map(static fn ($r) => [
                'id' => $r->id,
                'parentId' => $r->parent_id,
                'order' => (int) $r->sort_order,
                'active' => (bool) $r->active,
                'name' => Text::l($texts[$r->id]['name'] ?? []),
                'slug' => Text::l(Safe::taxonomySlugs($texts[$r->id]['slug'] ?? [])),
            ])->values()->all();
    }

    /** @return list<array> only tags on at least one item that is public right now */
    public function tags(CarbonInterface $now): array
    {
        $db = V::db();
        $used = $db->table('content_tags')->whereIn('content_id', V::contentItems($now)->select('id'))->distinct()->pluck('tag_id')->all();
        if ($used === []) {
            return [];
        }
        $byTag = [];
        foreach ($db->table('tag_translations')->whereIn('tag_id', $used)->orderBy('tag_id')->get(['tag_id', 'lang', 'name', 'slug']) as $row) {
            $byTag[$row->tag_id]['name'][$row->lang] = $row->name;
            $byTag[$row->tag_id]['slug'][$row->lang] = $row->slug;
        }

        $out = [];
        foreach ($byTag as $id => $t) {
            $out[] = ['id' => (string) $id, 'name' => Text::l($t['name'] ?? []), 'slug' => Text::l(Safe::taxonomySlugs($t['slug'] ?? []))];
        }

        return $out;
    }

    /** People, from their approved snapshot only. The snapshot's email is left out on purpose. */
    public function people(): array
    {
        $out = [];
        foreach (V::people()->orderBy('code')->get(['id', 'code', 'approved_snapshot_json']) as $row) {
            $s = (array) Text::json($row->approved_snapshot_json, []);
            $out[] = [
                'id' => $row->id,
                'code' => $row->code,
                'kind' => Text::str($s['kind'] ?? ''),
                'active' => (bool) ($s['active'] ?? true),
                'name' => Text::l((array) ($s['name'] ?? [])),
                'bio' => Text::l((array) ($s['bio'] ?? [])),
                'positions' => array_values(array_map(static fn ($p) => [
                    'title' => Text::l((array) ($p['title'] ?? [])),
                    'body' => Text::l((array) ($p['body'] ?? [])),
                    'start' => Text::date($p['start'] ?? null),
                    'end' => Text::date($p['end'] ?? null),
                ], array_filter((array) ($s['positions'] ?? []), 'is_array'))),
                'website' => Safe::httpsUrl($s['website'] ?? null),
                // https:// image, or null (placeholder names and media ids give no picture).
                'portrait' => Media::ref($s['portrait'] ?? null)['image'],
            ];
        }

        return $out;
    }

    /**
     * Live committees; linked news keeps only items that are still visible (with $lang: available in
     * that language). `news` = their slugs, `newsLinks` = { slug, languages } for each.
     */
    public function committees(CarbonInterface $now, ?string $lang = null): array
    {
        $db = V::db();
        $versions = V::liveCommittees()->get(['id', 'committee_id', 'slug', 'status', 'formed_date', 'art'])->keyBy('id');
        if ($versions->isEmpty()) {
            return [];
        }
        $ids = $versions->keys()->all();

        $texts = [];
        foreach ($db->table('committee_translations')->whereIn('version_id', $ids)->get(['version_id', 'lang', 'name', 'task']) as $r) {
            $texts[$r->version_id]['name'][$r->lang] = $r->name;
            $texts[$r->version_id]['task'][$r->lang] = $r->task;
        }
        $lists = [];
        foreach (['committee_duties' => 'text', 'committee_members' => 'title'] as $table => $prefix) {
            $cols = ['version_id', 'sort_order', "{$prefix}_ar", "{$prefix}_en", "{$prefix}_ku", "{$prefix}_syr"];
            foreach ($db->table($table)->whereIn('version_id', $ids)->orderBy('sort_order')->get($cols) as $r) {
                $lists[$table][$r->version_id][] = Text::fromColumns($r, $prefix);
            }
        }
        $news = [];
        foreach ($db->table('committee_news')->whereIn('version_id', $ids)->orderBy('sort_order')->get(['version_id', 'content_id']) as $r) {
            if (($link = $this->content->link((string) $r->content_id, $now, $lang)) !== null) {
                $news[$r->version_id][] = $link;
            }
        }

        // A committee's page is /committees/{slug}: one without a valid slug can't have a page, so it is left out.
        return $versions->filter(static fn ($v): bool => Safe::slug($v->slug) !== null)
            ->sortBy(fn ($v) => [$v->status === 'active' ? 0 : 1, (string) $v->formed_date])
            ->map(static fn ($v) => [
                'id' => $v->committee_id,
                'slug' => $v->slug,
                'status' => $v->status,
                'formed' => Text::date($v->formed_date),
                ...Media::ref($v->art),
                'name' => Text::l($texts[$v->id]['name'] ?? []),
                'task' => Text::l($texts[$v->id]['task'] ?? []),
                'duties' => $lists['committee_duties'][$v->id] ?? [],
                'members' => $lists['committee_members'][$v->id] ?? [],
                'news' => array_column($news[$v->id] ?? [], 'slug'),
                'newsLinks' => $news[$v->id] ?? [],
            ])->values()->all();
    }
}
