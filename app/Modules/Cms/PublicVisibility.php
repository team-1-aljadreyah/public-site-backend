<?php

declare(strict_types=1);

namespace App\Modules\Cms;

use Carbon\CarbonInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The single definition of "visible on the public site" for CMS rows.
 * Every endpoint and the rebuild watcher must go through these queries,
 * so nothing that is a draft, scheduled, expired or unapproved ever leaks.
 *
 * CMS facts these rules rely on (cms-backend, read 2026-12-01):
 * - content_items.status is the Arabic editorial status; only 'published' is public.
 *   The CMS cron flips scheduled→published and published→expired once a minute,
 *   so publish_at / expire_at are checked here as well, to the second.
 * - A translation (en/ku/syr) is public when status = 'approved' AND published_at is set; in CMS v2
 *   also while it is re-edited after approval (live = 1, live_snapshot_json = last approved text).
 *   Never the row's own columns in that case: they hold the unapproved draft.
 * - People are shown only through approved_snapshot_json (null = never approved).
 * - Menus, homepage and committees have a 'live' version; the draft is never public.
 * - media_assets.visibility = 'public' is the only media that may be linked.
 */
final class PublicVisibility
{
    public const ORIGINAL_LANG = 'ar';

    /**
     * Translation statuses that may show the last approved snapshot: an approved translation being
     * re-edited goes back to draft (or missing, if emptied) and then review, keeping its live
     * snapshot (cms-backend ContentService, C90). Any other status (withdrawn, expired, rejected,
     * or one the CMS adds later) shows nothing: allowlisted, not deny-listed.
     */
    public const SNAPSHOT_STATUSES = ['draft', 'review', 'missing'];

    public static function db(): ConnectionInterface
    {
        return DB::connection('cms');
    }

    /** Content items visible right now. */
    public static function contentItems(CarbonInterface $now): Builder
    {
        $at = self::ts($now);

        return self::db()->table('content_items')
            ->where('status', 'published')
            ->where(static fn (Builder $q) => $q->whereNull('publish_at')->orWhere('publish_at', '<=', $at))
            ->where(static fn (Builder $q) => $q->whereNull('expire_at')->orWhere('expire_at', '>', $at));
    }

    /**
     * Public translations (en/ku/syr) of items visible right now:
     * - approved and published, or
     * - (CMS v2) being re-edited after approval: status is back to draft/review, but `live` = 1 and
     *   `live_snapshot_json` holds the last approved text, which stays on the site until the new
     *   text is approved. Use self::usesSnapshot() to know which text to show.
     */
    public static function translations(CarbonInterface $now): Builder
    {
        $snapshots = app(CmsFeatures::class)->translationSnapshots();

        return self::db()->table('content_translations')
            ->where('lang', '!=', self::ORIGINAL_LANG)
            ->where(static function (Builder $q) use ($snapshots): void {
                $q->where(static fn (Builder $a) => $a->where('status', 'approved')->whereNotNull('published_at'));
                if ($snapshots) {
                    $q->orWhere(static fn (Builder $b) => $b->whereIn('status', self::SNAPSHOT_STATUSES)->where('live', true)->whereNotNull('live_snapshot_json'));
                }
            })
            ->whereIn('content_id', self::contentItems($now)->select('id'));
    }

    /** For a row from translations(): show the snapshot instead of the row's (draft) columns? */
    public static function usesSnapshot(object $row): bool
    {
        return in_array($row->status ?? 'approved', self::SNAPSHOT_STATUSES, true) && (bool) ($row->live ?? false) && ! empty($row->live_snapshot_json);
    }

    /** People who have an approved public snapshot. */
    public static function people(): Builder
    {
        return self::db()->table('people')->whereNotNull('approved_snapshot_json');
    }

    public static function liveMenus(): Builder
    {
        return self::db()->table('menu_versions')->where('version_type', 'live');
    }

    public static function liveHomepageBlocks(): Builder
    {
        return self::db()->table('homepage_blocks')
            ->join('homepage_versions', 'homepage_versions.id', '=', 'homepage_blocks.version_id')
            ->where('homepage_versions.version_type', 'live');
    }

    public static function liveCommittees(): Builder
    {
        return self::db()->table('committee_versions')->where('version_type', 'live');
    }

    public static function publicMedia(): Builder
    {
        return self::db()->table('media_assets')->where('visibility', 'public');
    }

    /**
     * Is a homepage block's date window open today (office calendar)?
     * Dates are inclusive on both ends; empty means open-ended.
     */
    public static function blockWindowOpen(?string $start, ?string $end, CarbonInterface $now): bool
    {
        $today = $now->copy()->setTimezone((string) config('site.office_timezone', 'Asia/Baghdad'))->format('Y-m-d');
        $start = $start !== null ? substr($start, 0, 10) : null;
        $end = $end !== null ? substr($end, 0, 10) : null;

        return ($start === null || $start <= $today) && ($end === null || $end >= $today);
    }

    /** CMS timestamps are stored in UTC as 'Y-m-d H:i:s'. */
    public static function ts(CarbonInterface $now): string
    {
        return $now->copy()->utc()->format('Y-m-d H:i:s');
    }
}
