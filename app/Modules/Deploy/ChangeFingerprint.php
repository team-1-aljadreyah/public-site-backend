<?php

declare(strict_types=1);

namespace App\Modules\Deploy;

use App\Modules\Cms\CmsFeatures;
use App\Modules\Cms\CmsTables;
use App\Modules\Cms\PublicVisibility as V;
use App\Modules\ContentFiles\ContentFiles;
use App\Modules\PublicApi\VideoRepository;
use Carbon\CarbonInterface;

/**
 * One hash of everything the public site shows, as of "now".
 * When it changes, the site needs a rebuild.
 *
 * It covers the cases the CMS doesn't send a deploy hook for (cms-backend 2026-12-01):
 * edits to already-published items (Arabic original included), approved translations dropping back to draft,
 * people approvals, category/tag changes and tag merges, media alt text / video / captions,
 * homepage block date windows opening or closing, and edits to our own content/ files.
 * Time-based visibility (publish_at, expire_at, block dates) is evaluated against $now,
 * so crossing a boundary changes the hash even if no row changed.
 */
final class ChangeFingerprint
{
    public function __construct(private readonly ContentFiles $files) {}

    public function compute(CarbonInterface $now): string
    {
        return hash('sha256', (string) json_encode($this->parts($now)));
    }

    /** @return array<string, mixed> */
    public function parts(CarbonInterface $now): array
    {
        $db = V::db();

        $f = app(CmsFeatures::class);
        $items = V::contentItems($now)->orderBy('id')->get($f->noindex() ? ['id', 'updated_at', 'noindex'] : ['id', 'updated_at'])
            ->map(static fn ($r) => [$r->id, $r->updated_at, (bool) ($r->noindex ?? false)])->all();
        $visibleIds = V::contentItems($now)->select('id');

        return [
            'content' => $items,
            // With v2 snapshots, what is public is the snapshot while a translation is re-edited:
            // hash it, so draft edits don't cause rebuilds but approval/withdrawal does.
            'translations' => V::translations($now)
                ->orderBy('content_id')->orderBy('lang')
                ->get($f->translationSnapshots() ? ['content_id', 'lang', 'updated_at', 'status', 'live', 'live_snapshot_json'] : ['content_id', 'lang', 'updated_at'])
                ->map(static fn ($r) => V::usesSnapshot($r)
                    ? [$r->content_id, $r->lang, 'snapshot', sha1((string) $r->live_snapshot_json)]
                    : [$r->content_id, $r->lang, $r->updated_at])->all(),
            // The Arabic original is served whatever its status (ContentRepository), and an edit to it
            // need not touch content_items.updated_at: hash its text and its own updated_at, so an
            // Arabic-only correction (a redaction, say) still rebuilds the site.
            'original' => $db->table('content_translations')->where('lang', V::ORIGINAL_LANG)
                ->whereIn('content_id', $visibleIds)->orderBy('content_id')
                ->get(['content_id', 'updated_at', 'title', 'summary', 'seo_slug', 'seo_title', 'seo_description', 'body_json'])
                ->map(static fn ($r) => [$r->content_id, $r->updated_at, sha1((string) json_encode(
                    [$r->title, $r->summary, $r->seo_slug, $r->seo_title, $r->seo_description, $r->body_json], JSON_UNESCAPED_UNICODE,
                ))])->all(),
            // A tag merge rewrites content_tags without touching the items.
            'contentTags' => $db->table('content_tags')->whereIn('content_id', $visibleIds)
                ->orderBy('content_id')->orderBy('tag_id')->get(['content_id', 'tag_id'])
                ->map(static fn ($r) => [$r->content_id, $r->tag_id])->all(),
            'contentPeople' => $db->table('content_people')->whereIn('content_id', $visibleIds)
                ->orderBy('content_id')->orderBy('person_id')->get(['content_id', 'person_id', 'role', 'sort_order'])
                ->map(static fn ($r) => [$r->content_id, $r->person_id, $r->role, (int) $r->sort_order])->all(),
            // Only the approved snapshot is public, so draft edits don't cause rebuilds.
            'people' => V::people()->orderBy('id')->get(['id', 'approved_snapshot_json'])
                ->map(static fn ($r) => [$r->id, sha1((string) $r->approved_snapshot_json)])->all(),
            'categories' => $db->table('categories')->orderBy('id')->get(['id', 'parent_id', 'sort_order', 'active'])
                ->map(static fn ($r) => [$r->id, $r->parent_id, (int) $r->sort_order, (bool) $r->active])->all(),
            'categoryTexts' => $db->table('category_translations')->orderBy('category_id')->orderBy('lang')
                ->get(['category_id', 'lang', 'name', 'slug'])
                ->map(static fn ($r) => [$r->category_id, $r->lang, $r->name, $r->slug])->all(),
            'tagTexts' => $db->table('tag_translations')->orderBy('tag_id')->orderBy('lang')
                ->get(['tag_id', 'lang', 'name', 'slug'])
                ->map(static fn ($r) => [$r->tag_id, $r->lang, $r->name, $r->slug])->all(),
            'menus' => V::liveMenus()->orderBy('menu_key')->get(['menu_key', 'snapshot_json'])
                ->map(static fn ($r) => [$r->menu_key, sha1((string) $r->snapshot_json)])->all(),
            'homepage' => V::liveHomepageBlocks()
                ->orderBy('homepage_blocks.sort_order')
                ->get(['homepage_versions.published_at', 'homepage_blocks.block_uid', 'homepage_blocks.enabled', 'homepage_blocks.start_date', 'homepage_blocks.end_date', 'homepage_blocks.config_json'])
                ->map(static fn ($r) => [
                    $r->published_at,
                    $r->block_uid,
                    (bool) $r->enabled && V::blockWindowOpen($r->start_date, $r->end_date, $now),
                    sha1((string) $r->config_json),
                ])->all(),
            'committees' => V::liveCommittees()->orderBy('committee_id')->get(['committee_id', 'updated_at'])
                ->map(static fn ($r) => [$r->committee_id, $r->updated_at])->all(),
            // Republishing with only duty/member text changes doesn't touch committee_versions.updated_at.
            'committeesPublished' => $db->table('committees')->orderBy('id')->get(['id', 'published_at'])
                ->map(static fn ($r) => [$r->id, $r->published_at])->all(),
            'media' => V::publicMedia()->orderBy('id')->get(['id', 'updated_at'])
                ->map(static fn ($r) => [$r->id, $r->updated_at])->all(),
            // Alt text is saved without touching media_assets.updated_at.
            'mediaAlt' => $db->table('media_translations')->whereIn('media_id', V::publicMedia()->select('id'))
                ->orderBy('media_id')->orderBy('lang')->get(['media_id', 'lang', 'alt'])
                ->map(static fn ($r) => [$r->media_id, $r->lang, $r->alt])->all(),
            // Public media only: edits to private media never cause a rebuild.
            'videos' => $db->table('media_videos')->whereIn('media_id', V::publicMedia()->select('id'))
                ->orderBy('media_id')->get(['media_id', 'updated_at'])
                ->map(static fn ($r) => [$r->media_id, $r->updated_at])->all(),
            'captions' => $db->table('media_captions')->whereIn('media_id', V::publicMedia()->select('id'))
                ->orderBy('media_id')->orderBy('lang')->get(['media_id', 'lang', 'updated_at'])
                ->map(static fn ($r) => [$r->media_id, $r->lang, $r->updated_at])->all(),
            ...$this->v2Parts($f),
            'files' => $this->files->fingerprint(),
        ];
    }

    /**
     * CMS v2 tables (each only when readable). Only published data is hashed: drafts never
     * cause rebuilds.
     *
     * @return array<string, mixed>
     */
    private function v2Parts(CmsFeatures $f): array
    {
        $db = V::db();
        $parts = [];
        if ($f->programme()) {
            $parts['programme'] = $db->table('programme_file_versions')
                ->join('programme_files', 'programme_files.id', '=', 'programme_file_versions.programme_id')
                ->where('programme_file_versions.version_type', 'live')->orderBy('programme_files.id')
                ->get(['programme_files.id', 'programme_files.sort_order', 'programme_files.published_at', 'programme_file_versions.updated_at'])
                ->map(static fn ($r) => [$r->id, (int) $r->sort_order, $r->published_at, $r->updated_at])->all();
        }
        if ($f->infoPages()) {
            $parts['infoPages'] = $db->table('info_documents')->orderBy('doc_key')->get(['doc_key', 'live_json'])
                ->map(static fn ($r) => [$r->doc_key, sha1((string) $r->live_json)])->all();
        }
        if ($f->seo()) {
            $parts['seo'] = $db->table('seo_settings')->orderBy('id')
                ->get(['id', 'title_template_json', 'description_json', 'share_image_id', 'sitemap_excluded_json'])
                ->map(static fn ($r) => sha1((string) json_encode((array) $r)))->all();
            $parts['redirects'] = sha1((string) json_encode($db->table('seo_redirects')->orderBy('from_path')->get(['from_path', 'to_path', 'code'])->all()));
        }
        if ($f->mediaLibrary()) {
            // A replaced picture or file keeps its id: its key, size or name change.
            $parts['mediaLibrary'] = sha1((string) json_encode($db->table(CmsTables::MEDIA_VIEW)->orderBy('id')
                ->get(['id', 'storage_key', 'width', 'height', 'name', 'size', 'updated_at'])->all()));
        }
        // Which videos are attached to an item (any status) decides what /public/videos lists.
        $attached = app(VideoRepository::class)->attachedIds();
        $parts['videoLinks'] = $attached === null ? null : sha1(implode("\n", array_keys($attached)));
        if ($f->videoTitles()) {
            $parts['videoTitles'] = sha1((string) json_encode($db->table(CmsTables::VIDEO_VIEW)->orderBy('id')->get(['id', 'title'])->all()));
        }
        if ($f->videoTexts()) {
            // Approved per-language video titles only (the view has no drafts): approval or withdrawal rebuilds.
            $parts['videoTexts'] = sha1((string) json_encode($db->table(CmsTables::VIDEO_TEXTS_VIEW)->orderBy('media_id')->orderBy('lang')
                ->get(['media_id', 'lang', 'title', 'description'])->all(), JSON_UNESCAPED_UNICODE));
        }
        if ($f->settings()) {
            $parts['settings'] = $db->table(CmsTables::SETTINGS_VIEW)->orderBy('group_key')->get(['group_key', 'value_json'])
                ->map(static fn ($r) => [$r->group_key, sha1((string) $r->value_json)])->all();
        }

        return $parts;
    }
}
