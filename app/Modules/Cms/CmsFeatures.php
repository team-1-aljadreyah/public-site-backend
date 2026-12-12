<?php

declare(strict_types=1);

namespace App\Modules\Cms;

use App\Modules\PublicApi\MediaLibrary;
use App\Support\Exceptions\ApiException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Which CMS schema we are reading. The app works with the original CMS schema ("v1") and the
 * 2026-12-01 upgrade ("v2"); each v2 feature switches on when its columns/tables are readable
 * by our user. Checked once per request (a few information_schema lookups).
 *
 * A feature also stays off when its grant is missing, so an incomplete grant degrades to v1
 * behaviour instead of failing; `site:check-cms-schema` reports which v2 features are off.
 *
 * But when the check itself fails (the database is unreachable, information_schema errors), we
 * don't know which schema this is, so nothing is guessed: the request fails with 503 and the build
 * keeps the last good site. Guessing "off" could put noindex items in the sitemap or show a
 * translation's draft instead of its approved snapshot: never publish more than before.
 */
final class CmsFeatures
{
    /** @var array<string, bool> */
    private array $memo = [];

    /** content_translations.live / live_snapshot_json: a re-edited translation keeps its last approved text public. */
    public function translationSnapshots(): bool
    {
        return $this->columns('content_translations', ['live', 'live_snapshot_json']);
    }

    /** content_items.noindex */
    public function noindex(): bool
    {
        return $this->columns('content_items', ['noindex']);
    }

    public function programme(): bool
    {
        return $this->table('programme_files') && $this->table('programme_file_versions');
    }

    /** info_documents: citizen page, FAQ, media kit, accessibility. */
    public function infoPages(): bool
    {
        return $this->table('info_documents');
    }

    public function seo(): bool
    {
        return $this->table('seo_settings') && $this->table('seo_redirects');
    }

    /** The public_site_settings view (created by `site:grants-sql`; only the groups we may read). */
    public function settings(): bool
    {
        return $this->table(CmsTables::SETTINGS_VIEW);
    }

    /** v3, CMS C100: content_items.photos_json (the album's media ids, in order). */
    public function albums(): bool
    {
        return $this->columns('content_items', ['photos_json']);
    }

    /** v3, CMS C101: media_videos.length and .platform. */
    public function videoDetails(): bool
    {
        return $this->columns('media_videos', ['length', 'platform']);
    }

    /** cPanel views mode: content_items is a view that holds published rows only. */
    public function viewsMode(): bool
    {
        return $this->memo['viewsMode'] ??= $this->safely(static fn (): bool => in_array('content_items', self::views(), true));
    }

    /** The public_site_video_links view (views mode): the video ids of all content items. */
    public function videoLinks(): bool
    {
        return $this->table(CmsTables::VIDEO_LINKS_VIEW);
    }

    /** The public_site_videos view (created by `site:grants-sql`): library videos get their title. */
    public function videoTitles(): bool
    {
        return $this->table(CmsTables::VIDEO_VIEW);
    }

    /** Per-language video titles (the public_site_video_texts view, site:grants-sql --schema=v4). */
    public function videoTexts(): bool
    {
        return $this->table(CmsTables::VIDEO_TEXTS_VIEW);
    }

    /**
     * The public_site_media view (created by `site:grants-sql`) AND the public media address
     * (SITE_MEDIA_BASE_URL, the CMS's AWS_URL): media library ids become real image URLs.
     */
    public function mediaLibrary(): bool
    {
        return $this->table(CmsTables::MEDIA_VIEW) && MediaLibrary::baseUrl() !== null;
    }

    /** @return array<string, bool> feature => on */
    public function all(): array
    {
        return [
            'translation snapshots' => $this->translationSnapshots(),
            'noindex' => $this->noindex(),
            'programme' => $this->programme(),
            'info pages' => $this->infoPages(),
            'seo' => $this->seo(),
            'settings' => $this->settings(),
            'albums' => $this->albums(),
            'video length/platform' => $this->videoDetails(),
            'media library' => $this->mediaLibrary(),
            'per-language video titles' => $this->videoTexts(),
        ];
    }

    private function table(string $table): bool
    {
        return $this->memo["t:{$table}"] ??= $this->safely(static fn (): bool => Schema::connection('cms')->hasTable($table)
            || in_array($table, self::views(), true));
    }

    private function columns(string $table, array $columns): bool
    {
        return $this->memo['c:'.$table.':'.implode(',', $columns)] ??= $this->safely(static fn (): bool => Schema::connection('cms')->hasColumns($table, $columns));
    }

    /** @return list<string> */
    private static function views(): array
    {
        return array_column(Schema::connection('cms')->getViews(), 'name');
    }

    /** Runs a schema check; a failing check is 503 (fail closed), never "feature off". */
    private function safely(callable $check): bool
    {
        try {
            return (bool) $check();
        } catch (Throwable $e) {
            throw self::unknown($e);
        }
    }

    public static function unknown(?Throwable $previous = null): ApiException
    {
        // The reason stays in the log (class only: no SQL, no connection details); the client sees 503.
        Log::warning('CMS schema check failed.', ['error' => $previous !== null ? class_basename($previous) : null]);

        return new ApiException(503, 'The content is not available right now. Please try again later.', 'CMS_UNAVAILABLE', headers: ['Retry-After' => '60']);
    }
}
