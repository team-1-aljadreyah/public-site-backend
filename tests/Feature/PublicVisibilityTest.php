<?php

declare(strict_types=1);

use App\Modules\Cms\PublicVisibility;
use Illuminate\Support\Carbon;

beforeEach(function () {
    $this->now = Carbon::parse('2026-12-01 09:00:00', 'UTC');
});

it('shows only published content inside its publish/expire window', function () {
    $now = $this->now;
    cmsContent('c_live', $now);
    cmsContent('c_draft', $now, ['status' => 'draft']);
    cmsContent('c_scheduled', $now, ['status' => 'scheduled', 'publish_at' => ts($now->copy()->addHour())]);
    // CMS cron hasn't run yet: still 'published' but the time has not come / has passed.
    cmsContent('c_early', $now, ['publish_at' => ts($now->copy()->addMinute())]);
    cmsContent('c_late', $now, ['expire_at' => ts($now->copy()->subSecond())]);
    cmsContent('c_expiring', $now, ['expire_at' => ts($now->copy()->addMinute())]);
    cmsContent('c_withdrawn', $now, ['status' => 'withdrawn']);
    cmsContent('c_expired', $now, ['status' => 'expired']);

    $ids = PublicVisibility::contentItems($now)->orderBy('id')->pluck('id')->all();

    expect($ids)->toBe(['c_expiring', 'c_live']);
});

it('shows a translation only when approved and published, and only for visible items', function () {
    $now = $this->now;
    cmsContent('c_live', $now);
    cmsContent('c_draft', $now, ['status' => 'draft']);
    cmsTranslation('c_live', 'en', $now);
    cmsTranslation('c_live', 'ku', $now, ['status' => 'review']);
    // Edited after approval: back to draft, published_at stays set in the CMS.
    cmsTranslation('c_live', 'syr', $now, ['status' => 'draft']);
    cmsTranslation('c_draft', 'en', $now);

    $rows = PublicVisibility::translations($now)->get(['content_id', 'lang'])
        ->map(fn ($r) => "{$r->content_id}:{$r->lang}")->all();

    expect($rows)->toBe(['c_live:en']);
});

it('shows people only through an approved snapshot', function () {
    cms()->table('people')->insert([
        ['id' => 'p_ok', 'code' => 'P-1', 'kind' => 'minister', 'status' => 'draft', 'approved_snapshot_json' => '{"name":{"ar":"اسم"}}'],
        ['id' => 'p_new', 'code' => 'P-2', 'kind' => 'minister', 'status' => 'review', 'approved_snapshot_json' => null],
    ]);

    expect(PublicVisibility::people()->pluck('id')->all())->toBe(['p_ok']);
});

it('opens homepage block windows by office date, inclusive', function (?string $start, ?string $end, bool $open) {
    // 2026-11-30 22:00 UTC is already 2026-12-01 in Baghdad (UTC+3).
    $now = Carbon::parse('2026-11-30 22:00:00', 'UTC');

    expect(PublicVisibility::blockWindowOpen($start, $end, $now))->toBe($open);
})->with([
    'no dates' => [null, null, true],
    'starts today' => ['2026-12-01', null, true],
    'starts tomorrow' => ['2026-12-02', null, false],
    'ends today' => [null, '2026-12-01', true],
    'ended yesterday' => [null, '2026-11-30', false],
]);
