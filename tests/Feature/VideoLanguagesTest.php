<?php

declare(strict_types=1);

use App\Modules\Cms\CmsTables;
use App\Modules\Deploy\ChangeFingerprint;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

/*
| Library video titles per language. Today the CMS has one name per video (served as Arabic only);
| once it has approved per-language translations (proposed: media_video_translations, read through the
| public_site_video_texts view), each language counts only with an approved title. Sample content only.
*/

beforeEach(function () {
    if (cmsBelowV3()) {
        $this->markTestSkipped('Library videos with titles: live CMS (v3).');
    }
    config(['site.build_token' => TEST_BUILD_TOKEN, 'site.facebook_pages' => 'officepage']);
    $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN]);
    $this->now = Carbon::parse('2026-12-12 09:00:00', 'UTC');
    Carbon::setTestNow($this->now);
});

afterEach(fn () => Carbon::setTestNow());

/** A public (or private) library video with a playable office-page Facebook link. */
function libVideo(string $id, string $name, string $visibility = 'public', int $minutesAgo = 0): void
{
    $at = ts(Carbon::now()->subMinutes($minutesAgo));
    cms()->table('media_assets')->insert(['id' => $id, 'uuid' => "u-{$id}", 'kind' => 'video', 'disk' => 'facebook', 'original_filename' => $name,
        'size_label' => 'Facebook', 'art' => 'podium', 'visibility' => $visibility, 'uploaded_at' => $at, 'updated_at' => $at]);
    cms()->table('media_videos')->insert(['media_id' => $id, 'source_url' => 'https://www.facebook.com/officepage/videos/'.abs(crc32($id)),
        'oembed_status' => 'ready', 'platform' => 'facebook', 'transcript_ar' => '', 'transcript_en' => '', 'transcript_ku' => '', 'transcript_syr' => '']);
}

/** The CMS table proposed for per-language video texts, and the view site:grants-sql --schema=v4 creates. */
function withVideoTranslations(): void
{
    Schema::connection('cms')->create(CmsTables::VIDEO_TEXTS_TABLE, function (Blueprint $t) {
        $t->id();
        $t->string('media_id', 64);
        $t->string('lang', 8);
        $t->string('title', 500)->default('');
        $t->text('description')->nullable();
        $t->string('status', 16)->default('draft');
        $t->unique(['media_id', 'lang']);
    });
    // SQLite form of CmsTables::videoTextsViewSql() (same rows and columns).
    cms()->statement('CREATE VIEW '.CmsTables::VIDEO_TEXTS_VIEW.' AS SELECT t.media_id, t.lang, t.title, t.description FROM '
        .CmsTables::VIDEO_TEXTS_TABLE." t JOIN media_assets a ON a.id = t.media_id WHERE t.status = 'approved' "
        ."AND t.lang IN ('ar', 'en', 'ku', 'syr') AND a.visibility = 'public' AND a.kind = 'video'");
    app()->forgetScopedInstances(); // features are read once per request
}

function videoText(string $id, string $lang, string $title, string $status = 'approved', ?string $description = null): void
{
    cms()->table(CmsTables::VIDEO_TEXTS_TABLE)->insert(['media_id' => $id, 'lang' => $lang, 'title' => $title, 'description' => $description, 'status' => $status]);
}

function videoIds(array $videos): array
{
    return array_column($videos, 'id');
}

// ---------------------------------------------------------------- today: one name per video

it('today: serves the single name as the Arabic title, so a titled video is available in Arabic only', function () {
    libVideo('m_named', 'مؤتمر صحفي', minutesAgo: 1);
    libVideo('m_unnamed', '   ', minutesAgo: 2);

    $videos = collect($this->getJson('/api/v1/public/videos')->assertOk()->json('videos'))->keyBy('id');

    expect($videos->keys()->all())->toBe(['m_named', 'm_unnamed']) // without lang: every video, as before
        ->and($videos['m_named']['title'])->toBe(['ar' => 'مؤتمر صحفي', 'en' => null, 'ku' => null, 'syr' => null])
        ->and($videos['m_named']['description'])->toBe(['ar' => null, 'en' => null, 'ku' => null, 'syr' => null])
        ->and($videos['m_named']['languages'])->toBe(['ar'])
        ->and($videos['m_unnamed']['languages'])->toBe([]);
});

it('today: with lang, lists only videos titled in that language (Arabic only), counting only those', function () {
    libVideo('m_named', 'مؤتمر صحفي', minutesAgo: 1);
    libVideo('m_unnamed', '', minutesAgo: 2);

    expect(videoIds($this->getJson('/api/v1/public/videos?lang=ar')->assertOk()->json('videos')))->toBe(['m_named'])
        ->and($this->getJson('/api/v1/public/videos?lang=ar')->json('total'))->toBe(1)
        ->and($this->getJson('/api/v1/public/videos?lang=en')->assertOk()->json())->toMatchArray(['videos' => [], 'total' => 0, 'pages' => 1])
        ->and($this->getJson('/api/v1/public/videos?lang=ku')->json('videos'))->toBe([]);
    $this->getJson('/api/v1/public/videos?lang=fr')->assertStatus(422);
});

it('today: site:check-cms-schema says per-language video titles are not there yet', function () {
    Artisan::call('site:check-cms-schema');

    expect(Artisan::output())->toContain('Per-language video titles: not yet')->toContain('--schema=v4');
});

// ---------------------------------------------------------------- per-language titles (proposed CMS schema)

it('with per-language titles: counts only approved titles, never drafts, reviews, empty titles or private videos', function () {
    withVideoTranslations();
    libVideo('m_v', 'الاسم القديم', minutesAgo: 1);
    libVideo('m_priv', 'سري', 'private');
    videoText('m_v', 'ar', 'مؤتمر صحفي', description: "سطر أول\r\nسطر ثانٍ\u{202E}");
    videoText('m_v', 'en', 'Press conference', description: 'English description');
    videoText('m_v', 'ku', 'DRAFT-KU', 'draft');
    videoText('m_v', 'syr', 'REVIEW-SYR', 'review');
    videoText('m_priv', 'en', 'PRIVATE-EN');

    $video = $this->getJson('/api/v1/public/videos')->assertOk()->json('videos.0');

    expect($video['id'])->toBe('m_v')
        // The approved Arabic title wins over the single name.
        ->and($video['title'])->toBe(['ar' => 'مؤتمر صحفي', 'en' => 'Press conference', 'ku' => null, 'syr' => null])
        ->and($video['description'])->toBe(['ar' => "سطر أول\nسطر ثانٍ", 'en' => 'English description', 'ku' => null, 'syr' => null])
        ->and($video['languages'])->toBe(['ar', 'en'])
        ->and(json_encode($this->getJson('/api/v1/public/videos')->json()))->not->toContain('DRAFT-KU')->not->toContain('REVIEW-SYR')->not->toContain('PRIVATE-EN')
        // Our user never even sees them: the view has approved rows of public videos only.
        ->and(cms()->table(CmsTables::VIDEO_TEXTS_VIEW)->orderBy('lang')->pluck('lang')->all())->toBe(['ar', 'en']);
});

it('with per-language titles: falls back to the single name for Arabic only, and filters lists per language', function () {
    withVideoTranslations();
    libVideo('m_both', 'اسم', minutesAgo: 1);   // no approved Arabic translation: the single name is its Arabic title
    libVideo('m_ku', 'ناو', minutesAgo: 2);
    libVideo('m_none', '', minutesAgo: 3);      // no name, English only
    videoText('m_both', 'en', 'Name');
    videoText('m_ku', 'ku', 'Nav');
    videoText('m_ku', 'en', '   ');             // approved but empty: not English
    videoText('m_none', 'en', 'English only');

    $all = collect($this->getJson('/api/v1/public/videos')->json('videos'))->keyBy('id');
    $list = fn (string $lang): array => videoIds($this->getJson("/api/v1/public/videos?lang={$lang}")->assertOk()->json('videos'));

    expect($all['m_both']['title'])->toBe(['ar' => 'اسم', 'en' => 'Name', 'ku' => null, 'syr' => null])
        ->and($all['m_both']['languages'])->toBe(['ar', 'en'])
        ->and($all['m_ku']['languages'])->toBe(['ar', 'ku'])
        ->and($all['m_none']['languages'])->toBe(['en'])
        ->and($all['m_none']['title']['ar'])->toBeNull()
        ->and($list('ar'))->toBe(['m_both', 'm_ku'])
        ->and($list('en'))->toBe(['m_both', 'm_none'])
        ->and($list('ku'))->toBe(['m_ku'])
        ->and($list('syr'))->toBe([])
        ->and($this->getJson('/api/v1/public/videos?lang=en')->json('total'))->toBe(2);
});

it('with per-language titles: a video attached to an item carries the same titles and languages', function () {
    withVideoTranslations();
    libVideo('m_att', 'اسم');
    videoText('m_att', 'en', 'Attached');
    cmsContent('c_1', $this->now, ['video_id' => 'm_att']);

    $video = $this->getJson('/api/v1/public/content/c-1')->assertOk()->json('video');

    expect($video['title']['en'])->toBe('Attached')->and($video['languages'])->toBe(['ar', 'en']);
});

it('with per-language titles: site:check-cms-schema reports them, and approval or withdrawal rebuilds the site', function () {
    withVideoTranslations();
    libVideo('m_v', 'اسم');
    Artisan::call('site:check-cms-schema');
    expect(Artisan::output())->toContain('Per-language video titles: on');

    $fingerprint = fn (): string => app(ChangeFingerprint::class)->compute($this->now);
    videoText('m_v', 'ku', 'Nav', 'review');
    $before = $fingerprint();
    cms()->table(CmsTables::VIDEO_TEXTS_TABLE)->where(['media_id' => 'm_v', 'lang' => 'ku'])->update(['status' => 'approved']);
    $approved = $fingerprint();
    cms()->table(CmsTables::VIDEO_TEXTS_TABLE)->where(['media_id' => 'm_v', 'lang' => 'ku'])->update(['status' => 'withdrawn']);

    expect($approved)->not->toBe($before)->and($fingerprint())->toBe($before);
});

it('creates the per-language view only with --schema=v4, approved rows of public videos only', function () {
    Artisan::call('site:grants-sql', ['--database' => 'cms', '--password' => str_repeat('x', 20)]);
    $v3 = Artisan::output();
    Artisan::call('site:grants-sql', ['--database' => 'cms', '--password' => str_repeat('x', 20), '--schema' => 'v4']);
    $v4 = Artisan::output();
    Artisan::call('site:grants-sql', ['--mode' => 'views', '--database' => 'cms', '--views-database' => 'cms_views', '--schema' => 'v4']);
    $views = Artisan::output();

    expect($v3)->not->toContain(CmsTables::VIDEO_TEXTS_VIEW)
        ->and($v4)->toContain('VIEW `cms`.`public_site_video_texts`')
        ->toContain("`t`.`status` = 'approved'")->toContain("`a`.`visibility` = 'public'")
        ->toContain('GRANT SELECT (`media_id`, `lang`, `title`, `description`) ON `cms`.`public_site_video_texts`')
        // The CMS table itself is never granted (its drafts stay out of reach).
        ->not->toContain('ON `cms`.`media_video_translations`')
        ->and($views)->toContain('VIEW `cms_views`.`public_site_video_texts`');
});
