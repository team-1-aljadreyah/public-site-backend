<?php

declare(strict_types=1);

namespace App\Modules\PublicApi;

use App\Modules\Cms\PublicVisibility as V;
use App\Modules\PublicApi\Support\Media;
use App\Modules\PublicApi\Support\Text;
use Carbon\CarbonInterface;

/**
 * The live homepage (CMS: 8 fixed blocks), resolved into what to show now. Both CMS schemas:
 *   v2: hero (welcome text), quickCards, ticker, announcements, latestNews, documents, citizenBand, newsletter
 *   v1: hero (slides), quickCards, highlights, latestNews, announcements, documents, quickLinks, newsletter
 *
 * - A block that is disabled or outside its start/end dates (office calendar) is left out.
 * - Item blocks (ticker, highlights, latestNews, announcements, documents), per language: the
 *   picked items public in that language, in order, then the newest items public in that language
 *   of the block's source types (and category, with its sub-categories); at most the block's count.
 *   No duplicates. A block with an empty title in a language isn't shown in it (title[lang] null).
 * - hero: its welcome text (v2, config_json) and its slides whose content is visible (v1), each with
 *   the languages its item is available in.
 * - quickCards/quickLinks: links with resolved targets. citizenBand: title only.
 * - With $lang (one language's view): slides and content links not available in it are left out.
 *   Item blocks are already per language.
 * - newsletter: never shown (the site has no newsletter sign-up any more).
 */
final class HomepageResolver
{
    private const ITEM_BLOCKS = ['ticker', 'highlights', 'latestNews', 'announcements', 'documents'];

    public function __construct(
        private readonly ContentRepository $content,
        private readonly SiteRepository $site,
    ) {}

    /** @return list<array<string, mixed>> */
    public function blocks(CarbonInterface $now, ?string $lang = null): array
    {
        $db = V::db();
        $blocks = V::liveHomepageBlocks()->orderBy('homepage_blocks.sort_order')->get([
            'homepage_blocks.id', 'homepage_blocks.block_uid', 'homepage_blocks.kind', 'homepage_blocks.enabled',
            'homepage_blocks.title_ar', 'homepage_blocks.title_en', 'homepage_blocks.title_ku', 'homepage_blocks.title_syr',
            'homepage_blocks.start_date', 'homepage_blocks.end_date', 'homepage_blocks.source_types_json',
            'homepage_blocks.source_category_id', 'homepage_blocks.item_count', 'homepage_blocks.config_json',
        ]);
        if ($blocks->isEmpty()) {
            return [];
        }

        $items = [];
        foreach ($db->table('homepage_block_items')->whereIn('block_id', $blocks->pluck('id'))->orderBy('sort_order')
            ->get(['block_id', 'item_kind', 'content_id', 'art', 'payload_json']) as $row) {
            $items[$row->block_id][$row->item_kind][] = $row;
        }

        $records = $this->content->index($now); // newest first; type and category are all we need
        $slugs = $this->content->slugs($now);
        $children = $db->table('categories')->whereNotNull('parent_id')->get(['id', 'parent_id'])
            ->groupBy('parent_id')->map(static fn ($g) => $g->pluck('id')->all())->all();

        $out = [];
        foreach ($blocks as $b) {
            if ($b->kind === 'newsletter' || ! (bool) $b->enabled || ! V::blockWindowOpen($b->start_date, $b->end_date, $now)) {
                continue;
            }
            $block = ['id' => $b->block_uid, 'kind' => $b->kind, 'title' => Text::fromColumns($b, 'title')];

            if (in_array($b->kind, self::ITEM_BLOCKS, true)) {
                // Filled per language (CMS contract C32/C33): only items public in that language.
                $count = max(0, (int) $b->item_count);
                $types = (array) Text::json($b->source_types_json, []);
                $cats = $b->source_category_id ? [$b->source_category_id, ...($children[$b->source_category_id] ?? [])] : null;
                $block['items'] = [];
                foreach (Text::LANGS as $l) {
                    $picked = [];
                    foreach ($items[$b->id]['picked'] ?? [] as $row) {
                        if (isset($slugs[$row->content_id]) && in_array($l, $records[$row->content_id]['langs'], true)) {
                            $picked[$row->content_id] = $slugs[$row->content_id];
                        }
                    }
                    foreach ($records as $id => $r) { // newest first
                        if (count($picked) >= $count) {
                            break;
                        }
                        if (! isset($picked[$id]) && in_array($l, $r['langs'], true) && in_array($r['type'], $types, true)
                            && ($cats === null || in_array($r['categoryId'], $cats, true))) {
                            $picked[$id] = $r['slug'];
                        }
                    }
                    $block['items'][$l] = array_values(array_slice($picked, 0, $count));
                }
            } elseif ($b->kind === 'hero') {
                $config = (array) Text::json($b->config_json, []);
                $welcome = is_array($config['welcome'] ?? null) ? Text::l($config['welcome']) : null;
                $block['welcome'] = ($welcome !== null && $welcome['ar'] !== '') ? $welcome : null;
                $block['slides'] = [];
                foreach ($items[$b->id]['slide'] ?? [] as $row) {
                    if (($link = $this->content->link((string) $row->content_id, $now, $lang)) !== null) {
                        $block['slides'][] = [...$link, ...Media::ref($row->art)];
                    }
                }
            } elseif (in_array($b->kind, ['quickCards', 'quickLinks'], true)) {
                $block['links'] = [];
                foreach ($items[$b->id]['link'] ?? [] as $row) {
                    $link = (array) Text::json($row->payload_json, []);
                    $target = $this->site->resolveTarget((array) ($link['target'] ?? []), $now, $lang);
                    if ($target !== null) {
                        $block['links'][] = [
                            'id' => Text::str($link['id'] ?? ''),
                            'label' => Text::l((array) ($link['label'] ?? [])),
                            'text' => Text::l((array) ($link['text'] ?? [])),
                            ...$target,
                        ];
                    }
                }
            }

            $out[] = $block;
        }

        return $out;
    }
}
