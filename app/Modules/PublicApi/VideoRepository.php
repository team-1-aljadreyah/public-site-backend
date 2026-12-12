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
use Illuminate\Support\Facades\Log;

/**
 * Videos of the CMS media library (Rumble, or the office's Facebook page: Support\VideoLink).
 * A video is returned only when it is a public media asset with a link that passes VideoLink;
 * otherwise the item simply has no video. YouTube never.
 *
 * Shape (docs/backend.md §3.3):
 *   { id, title, description, languages, platform: "rumble"|"facebook", url, embedUrl, rumbleId, art, cover, length, captions, transcript }
 *
 * Titles: per language from the CMS's approved video translations once it has them (the
 * public_site_video_texts view, schema v4); until then (and for Arabic without an approved Arabic
 * translation) the CMS's single name, as Arabic only. A video is available in the languages it has a
 * title in (`languages`).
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
     * The ids of every public, playable video of the library, newest first (also those not attached
     * to any item). Only the light link columns are read: callers page these ids, then load just
     * that page with byIds() (captions and transcripts are heavy).
     *
     * @return list<string>
     */
    public function libraryIds(): array
    {
        $rows = $this->base()->orderByDesc('media_assets.updated_at')->orderBy('media_videos.media_id')->limit(2000)
            ->get(['media_videos.media_id', 'media_videos.source_url', 'media_videos.embed_url', 'media_videos.oembed_status',
                ...(app(CmsFeatures::class)->videoDetails() ? ['media_videos.platform'] : [])]);

        return array_values(array_map(static fn ($row): string => (string) $row->media_id,
            array_filter($rows->all(), static fn ($row): bool => self::link($row) !== null)));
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

    /**
     * Captions loaded by one request, at most: one request (one page) must never load an unbounded
     * amount of caption text, whatever the CMS holds. Past this, the remaining tracks are null.
     */
    public const MAX_CAPTION_BYTES_PER_REQUEST = 4 * 1024 * 1024;

    public const MAX_CUES_PER_REQUEST = 30000;

    private function base(): Builder
    {
        return V::db()->table('media_videos')
            ->join('media_assets', 'media_assets.id', '=', 'media_videos.media_id')
            ->where('media_assets.kind', 'video')
            ->where('media_assets.visibility', 'public');
    }

    /**
     * Every link is checked by its own rules. The CMS's `platform` (default 'rumble', so videos saved
     * before C101 may be mislabelled) only decides which check runs first. Null: not ready, or a link
     * we don't serve (other host, YouTube, someone else's page…).
     *
     * @return array<string, mixed>|null
     */
    private static function link(object $row): ?array
    {
        $rumble = fn (): ?array => $row->oembed_status === 'ready' ? VideoLink::rumble($row->embed_url, $row->source_url) : null;
        $facebook = fn (): ?array => VideoLink::facebookAny($row->source_url);

        return ($row->platform ?? null) === 'facebook' ? ($facebook() ?? $rumble()) : ($rumble() ?? $facebook());
    }

    /** @return array<string, array<string, mixed>> */
    private function load(callable $scope): array
    {
        $details = app(CmsFeatures::class)->videoDetails();
        $rows = $scope($this->base())->get([...self::COLUMNS, ...($details ? ['media_videos.length', 'media_videos.platform'] : [])]);
        if ($rows->isEmpty()) {
            return [];
        }
        app(MediaLibrary::class)->prefetch($rows->pluck('art')->all());

        $texts = $this->texts($rows->pluck('media_id')->map(static fn ($id): string => (string) $id)->all());

        $captions = $this->captions($rows->pluck('media_id')->all());

        $out = [];
        foreach ($rows as $row) {
            $link = self::link($row);
            if ($link === null) {
                continue;
            }
            $tracks = [];
            foreach (Text::LANGS as $lang) {
                $tracks[$lang] = $captions[$row->media_id][$lang] ?? null;
            }
            $ref = Media::ref($row->art);
            $out[$row->media_id] = [
                'id' => $row->media_id,
                ...$texts[(string) $row->media_id],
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

    /**
     * Caption cues for these videos, within the per-request budget. The text is cut in SQL (never more
     * than Vtt::MAX_BYTES characters leaves the database per file) and fetched in small chunks, so
     * memory stays bounded by the budget, not by what the CMS holds.
     *
     * @param  list<string>  $mediaIds
     * @return array<string, array<string, list<array{from: float, to: float, text: string}>>>
     */
    private function captions(array $mediaIds): array
    {
        $captions = [];
        $bytes = 0;
        $cues = 0;
        foreach (array_chunk($mediaIds, 50) as $chunk) {
            $rows = V::db()->table('media_captions')->whereIn('media_id', $chunk)
                ->orderBy('media_id')->orderBy('lang')
                ->get(['media_id', 'lang', V::db()->raw('substr(vtt_content, 1, '.Vtt::MAX_BYTES.') as vtt_content')]);
            foreach ($rows as $row) {
                $raw = (string) $row->vtt_content;
                $parsed = Vtt::cues($raw);
                if ($parsed === []) {
                    continue;
                }
                $bytes += strlen($raw);
                $cues += count($parsed);
                if ($bytes > self::MAX_CAPTION_BYTES_PER_REQUEST || $cues > self::MAX_CUES_PER_REQUEST) {
                    Log::warning('Caption budget reached: later captions in this response are left out.', ['media_id' => (string) $row->media_id]);

                    return $captions;
                }
                $captions[(string) $row->media_id][(string) $row->lang] = $parsed;
            }
        }

        return $captions;
    }

    /**
     * Each video's public texts and the languages it is available in (has a title in):
     * - from the approved per-language translations (public_site_video_texts), when the CMS has them;
     * - Arabic without an approved Arabic title: the CMS's single name (public_site_videos).
     * Drafts and translations in review are never in the view, so they never count.
     *
     * @param  list<string>  $ids
     * @return array<string, array{title: array<string, ?string>, description: array<string, ?string>, languages: list<string>}>
     */
    public function texts(array $ids): array
    {
        $features = app(CmsFeatures::class);
        $single = [];
        $byLang = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            if ($features->videoTitles()) {
                foreach (V::db()->table(CmsTables::VIDEO_VIEW)->whereIn('id', $chunk)->get(['id', 'title']) as $t) {
                    $single[(string) $t->id] = self::title($t->title);
                }
            }
            if ($features->videoTexts()) {
                foreach (V::db()->table(CmsTables::VIDEO_TEXTS_VIEW)->whereIn('media_id', $chunk)->whereIn('lang', Text::LANGS)
                    ->get(['media_id', 'lang', 'title', 'description']) as $t) {
                    $byLang[(string) $t->media_id][(string) $t->lang] = [self::title($t->title), self::description($t->description)];
                }
            }
        }

        $out = [];
        foreach ($ids as $id) {
            $title = $description = [];
            foreach (Text::LANGS as $lang) {
                [$t, $d] = $byLang[$id][$lang] ?? [null, null];
                if ($t === null && $lang === V::ORIGINAL_LANG) {
                    [$t, $d] = [$single[$id] ?? null, null];
                }
                $title[$lang] = $t;
                $description[$lang] = $t !== null ? $d : null; // no title in a language: nothing in it
            }
            $out[$id] = [
                'title' => $title,
                'description' => $description,
                'languages' => array_keys(array_filter($title, static fn (?string $t): bool => $t !== null)),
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

    /** Plain text (line breaks kept), at most 2000 characters; empty → null. */
    private static function description(mixed $v): ?string
    {
        if (! is_string($v) || ! mb_check_encoding($v, 'UTF-8')) {
            return null;
        }
        $v = str_replace(["\r\n", "\r"], "\n", $v);
        $v = (string) preg_replace('/[^\P{C}\n]/u', '', $v);
        $v = trim((string) preg_replace(['/[^\S\n]+/u', '/\n{3,}/'], [' ', "\n\n"], $v));

        return $v !== '' ? mb_substr($v, 0, 2000) : null;
    }
}
