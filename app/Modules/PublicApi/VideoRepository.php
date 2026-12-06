<?php

declare(strict_types=1);

namespace App\Modules\PublicApi;

use App\Modules\Cms\CmsFeatures;
use App\Modules\Cms\CmsTables;
use App\Modules\Cms\PublicVisibility as V;
use App\Modules\PublicApi\Support\Media;
use App\Modules\PublicApi\Support\Text;
use App\Modules\PublicApi\Support\VideoLink;
use App\Modules\PublicApi\Support\Vtt;
use Illuminate\Database\Query\Builder;

/**
 * Videos of the CMS media library (Rumble, or the office's Facebook page: Support\VideoLink).
 * A video is returned only when it is a public media asset with a link that passes VideoLink;
 * otherwise the item simply has no video. YouTube never.
 *
 * Shape (docs/backend.md §3.3):
 *   { id, title, platform: "rumble"|"facebook", url, embedUrl, rumbleId, art, cover, length, captions, transcript }
 */
final class VideoRepository
{
    private const COLUMNS = ['media_videos.media_id', 'media_videos.source_url', 'media_videos.embed_url', 'media_videos.oembed_status',
        'media_assets.art', 'media_videos.transcript_ar', 'media_videos.transcript_en', 'media_videos.transcript_ku', 'media_videos.transcript_syr'];

    /**
     * @param  list<string>  $mediaIds
     * @return array<string, array<string, mixed>> media id => video
     */
    public function byIds(array $mediaIds): array
    {
        $mediaIds = array_values(array_unique(array_filter($mediaIds)));

        return $mediaIds === [] ? [] : $this->load(fn (Builder $q) => $q->whereIn('media_videos.media_id', $mediaIds));
    }

    /**
     * Every public, playable video of the library, newest first (also those not attached to any item).
     *
     * @return array<string, array<string, mixed>>
     */
    public function library(): array
    {
        return $this->load(fn (Builder $q) => $q->orderByDesc('media_assets.updated_at')->orderBy('media_videos.media_id')->limit(2000));
    }

    /**
     * Video ids attached to ANY content item, whatever its status (draft, scheduled, expired, …), or
     * null when that can't be known: views mode without the public_site_video_links view, where the
     * content_items view only has published rows. Callers must then show no unattached videos.
     *
     * @return array<string, true>|null
     */
    public function attachedIds(): ?array
    {
        $features = app(CmsFeatures::class);
        $query = match (true) {
            $features->videoLinks() => V::db()->table(CmsTables::VIDEO_LINKS_VIEW),
            $features->viewsMode() => null,
            default => V::db()->table('content_items')->whereNotNull('video_id'),
        };
        if ($query === null) {
            return null;
        }

        return array_fill_keys(array_map('strval', $query->distinct()->pluck('video_id')->all()), true);
    }

    /** @return array<string, array<string, mixed>> */
    private function load(callable $scope): array
    {
        $query = V::db()->table('media_videos')
            ->join('media_assets', 'media_assets.id', '=', 'media_videos.media_id')
            ->where('media_assets.kind', 'video')
            ->where('media_assets.visibility', 'public');
        $details = app(CmsFeatures::class)->videoDetails();
        $rows = $scope($query)->get([...self::COLUMNS, ...($details ? ['media_videos.length', 'media_videos.platform'] : [])]);
        if ($rows->isEmpty()) {
            return [];
        }
        app(MediaLibrary::class)->prefetch($rows->pluck('art')->all());

        // The video's name in the CMS media library (one text, not translated): served as Arabic.
        $titles = [];
        if (app(CmsFeatures::class)->videoTitles()) {
            foreach ($rows->pluck('media_id')->chunk(500) as $chunk) {
                foreach (V::db()->table(CmsTables::VIDEO_VIEW)->whereIn('id', $chunk->all())->get(['id', 'title']) as $t) {
                    $titles[$t->id] = self::title($t->title);
                }
            }
        }

        $captions = [];
        foreach (V::db()->table('media_captions')->whereIn('media_id', $rows->pluck('media_id'))->get(['media_id', 'lang', 'vtt_content']) as $row) {
            $cues = Vtt::cues((string) $row->vtt_content);
            if ($cues !== []) {
                $captions[$row->media_id][$row->lang] = $cues;
            }
        }

        $out = [];
        foreach ($rows as $row) {
            // Every link is checked by its own rules. The CMS's `platform` (default 'rumble', so videos
            // saved before C101 may be mislabelled) only decides which check runs first.
            $rumble = fn (): ?array => $row->oembed_status === 'ready' ? VideoLink::rumble($row->embed_url, $row->source_url) : null;
            $facebook = fn (): ?array => VideoLink::facebookAny($row->source_url);
            $link = ($row->platform ?? null) === 'facebook' ? ($facebook() ?? $rumble()) : ($rumble() ?? $facebook());
            if ($link === null) {
                continue; // not ready, or a link we don't serve (other host, YouTube, someone else's page…)
            }
            $tracks = [];
            foreach (Text::LANGS as $lang) {
                $tracks[$lang] = $captions[$row->media_id][$lang] ?? null;
            }
            $ref = Media::ref($row->art);
            $out[$row->media_id] = [
                'id' => $row->media_id,
                'title' => ['ar' => $titles[$row->media_id] ?? null, 'en' => null, 'ku' => null, 'syr' => null],
                'platform' => $link['platform'],
                'url' => $link['url'],
                'embedUrl' => $link['embedUrl'] ?? null,
                'rumbleId' => $link['rumbleId'] ?? null,
                'art' => $ref['art'],
                'cover' => $ref['image'],
                // CMS C101 (v3): "m:ss" or "h:mm:ss"; anything else null.
                'length' => is_string($row->length ?? null) && preg_match('/^(\d{1,2}:)?[0-5]?\d:[0-5]\d$/', $row->length) ? $row->length : null,
                'captions' => $tracks,
                'transcript' => Text::fromColumns($row, 'transcript'),
            ];
        }

        return $out;
    }

    /** Plain text, one line, at most 200 characters; empty → null. */
    private static function title(mixed $v): ?string
    {
        if (! is_string($v) || ! mb_check_encoding($v, 'UTF-8')) {
            return null;
        }
        $v = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/\p{C}/u', '', $v)));

        return $v !== '' ? mb_substr($v, 0, 200) : null;
    }
}
