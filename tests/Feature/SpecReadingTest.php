<?php

declare(strict_types=1);

/*
| Section 2 and 4 of the public-site spec (2026-12-02): videos (Rumble, the office's Facebook page),
| YouTube refused everywhere, library videos, social links, biography page, programme icons.
*/

use App\Modules\PublicApi\FacebookPages;
use App\Modules\PublicApi\Support\Safe;
use App\Modules\PublicApi\Support\VideoLink;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    config(['site.media_base_url' => 'https://media.example.gov.iq']); // pictures: the public media host only
    config(['site.build_token' => TEST_BUILD_TOKEN]);
    $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN]);
    $this->now = Carbon::parse('2026-12-01 09:00:00', 'UTC');
    Carbon::setTestNow($this->now);
});

afterEach(function () {
    Carbon::setTestNow();
    File::deleteDirectories(storage_path('framework/testing'));
});

function libraryVideo(string $id, string $sourceUrl, ?string $embedUrl = null, string $status = 'pending', string $visibility = 'public', string $art = 'podium'): void
{
    cms()->table('media_assets')->insert(['id' => $id, 'uuid' => "u-{$id}", 'kind' => 'video', 'disk' => 'rumble', 'original_filename' => 'x',
        'size_label' => 'x', 'art' => $art, 'visibility' => $visibility, 'uploaded_at' => ts(Carbon::now()), 'updated_at' => ts(Carbon::now())]);
    cms()->table('media_videos')->insert(['media_id' => $id, 'source_url' => $sourceUrl, 'embed_url' => $embedUrl, 'oembed_status' => $status,
        'transcript_ar' => '', 'transcript_en' => '', 'transcript_ku' => '', 'transcript_syr' => '']);
}

// ---------------------------------------------------------------- Facebook videos: the office's page only

it('accepts Facebook videos only from the office page, strictly', function (string $url, bool $reels, ?string $expected) {
    config(['site.facebook_pages' => 'alkhazaliofc,123456789', 'site.facebook_reels' => $reels]);

    expect(VideoLink::facebook($url)['url'] ?? null)->toBe($expected);
})->with([
    'office page video' => ['https://www.facebook.com/alkhazaliofc/videos/4753562891531917', false, 'https://www.facebook.com/alkhazaliofc/videos/4753562891531917'],
    'office page video, trailing slash, any case' => ['https://www.facebook.com/AlKhazaliOfc/videos/42/', false, 'https://www.facebook.com/AlKhazaliOfc/videos/42'],
    'office page id' => ['https://www.facebook.com/123456789/videos/42', false, 'https://www.facebook.com/123456789/videos/42'],
    'another page' => ['https://www.facebook.com/somebodyelse/videos/42', false, null],
    'reel, reels off (default)' => ['https://www.facebook.com/reel/4753562891531917', false, null],
    'reel, reels on' => ['https://www.facebook.com/reel/4753562891531917', true, 'https://www.facebook.com/reel/4753562891531917'],
    'http' => ['http://www.facebook.com/alkhazaliofc/videos/42', true, null],
    'no www' => ['https://facebook.com/alkhazaliofc/videos/42', true, null],
    'm. host, served as www' => ['https://m.facebook.com/alkhazaliofc/videos/42', true, 'https://www.facebook.com/alkhazaliofc/videos/42'],
    'web. host, served as www' => ['https://web.facebook.com/alkhazaliofc/videos/42', true, 'https://www.facebook.com/alkhazaliofc/videos/42'],
    'title segment (CMS form)' => ['https://www.facebook.com/alkhazaliofc/videos/press-conference/42/', false, 'https://www.facebook.com/alkhazaliofc/videos/42'],
    'title segment, another page' => ['https://www.facebook.com/evil/videos/alkhazaliofc/42', false, null],
    'tracking query dropped' => ['https://www.facebook.com/alkhazaliofc/videos/42?mibextid=abc&rdid=x', false, 'https://www.facebook.com/alkhazaliofc/videos/42'],
    'fb.watch' => ['https://fb.watch/AbC123/', true, null],
    'share reel link' => ['https://www.facebook.com/share/r/AbC123/', true, null],
    'fragment' => ['https://www.facebook.com/alkhazaliofc/videos/42#x', true, null],
    'fb.watch' => ['https://fb.watch/abc123/', true, null],
    'watch?v=' => ['https://www.facebook.com/watch/?v=42', true, null],
    'share link' => ['https://www.facebook.com/share/v/AbC123/', true, null],
    'look-alike host' => ['https://www.facebook.com.evil.example/alkhazaliofc/videos/42', true, null],
    'userinfo' => ['https://www.facebook.com@evil.example/alkhazaliofc/videos/42', true, null],
    'query string with markup: dropped' => ['https://www.facebook.com/alkhazaliofc/videos/42?x=<script>', true, 'https://www.facebook.com/alkhazaliofc/videos/42'],
    'markup in the path' => ['https://www.facebook.com/alkhazaliofc/videos/<b>/42', true, null],
    'non-digit id' => ['https://www.facebook.com/alkhazaliofc/videos/42abc', true, null],
    'youtube' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ', true, null],
]);

it('serves Facebook videos from the library with platform, url and cover; never other pages or YouTube', function () {
    config(['site.facebook_pages' => 'alkhazaliofc']);
    libraryVideo('m_fb', 'https://www.facebook.com/alkhazaliofc/videos/42', art: 'https://media.example.gov.iq/public/cover.jpg');
    libraryVideo('m_other', 'https://www.facebook.com/otherpage/videos/43');
    libraryVideo('m_yt', 'https://www.youtube.com/watch?v=abc', 'https://www.youtube.com/embed/abc', 'ready');
    libraryVideo('m_priv', 'https://www.facebook.com/alkhazaliofc/videos/44', visibility: 'private');
    cmsContent('c_1', $this->now, ['type' => 'statement', 'video_id' => 'm_fb']);

    $item = $this->getJson('/api/v1/public/content/c-1')->assertOk()->json('video');
    expect($item)->toMatchArray([
        'id' => 'm_fb', 'platform' => 'facebook', 'url' => 'https://www.facebook.com/alkhazaliofc/videos/42',
        'embedUrl' => null, 'rumbleId' => null, 'length' => null,
        'cover' => ['src' => 'https://media.example.gov.iq/public/cover.jpg', 'width' => null, 'height' => null],
    ]);

    // Attached to c_1, so not in the library list; the others are refused or private.
    $videos = $this->getJson('/api/v1/public/videos')->assertOk()->json('videos');
    expect($videos)->toBe([]);
});

it('lists library videos that are not attached to any item', function () {
    libraryVideo('m_rumble', 'https://rumble.com/vab1-office.html', 'https://rumble.com/embed/vab1/', 'ready');
    libraryVideo('m_pending', 'https://rumble.com/vab2-x.html'); // not resolved yet: not playable

    $videos = $this->getJson('/api/v1/public/videos')->assertOk()->json();

    expect($videos['total'])->toBe(1)
        ->and($videos['videos'][0])->toMatchArray(['id' => 'm_rumble', 'platform' => 'rumble', 'url' => 'https://rumble.com/vab1-office.html',
            'embedUrl' => 'https://rumble.com/embed/vab1/'])
        ->and($videos['videos'][0])->not->toHaveKey('contentSlug');
});

// ---------------------------------------------------------------- YouTube refused everywhere

it('refuses YouTube in every URL check', function (string $url) {
    expect(Safe::href($url))->toBeNull()
        ->and(Safe::src($url))->toBeNull()
        ->and(Safe::httpsUrl($url))->toBeNull();
})->with([
    'https://www.youtube.com/watch?v=abc',
    'https://youtube.com/@office',
    'https://m.youtube.com/watch?v=abc',
    'https://youtu.be/abc',
    'https://www.youtube-nocookie.com/embed/abc',
    'https://i.ytimg.com/vi/abc/hq.jpg',
    'https://WWW.YOUTUBE.COM/watch?v=abc',
]);

it('drops YouTube from rich text, menus, social links and redirects', function () {
    cmsContent('c_1', $this->now);
    cms()->table('content_translations')->where('content_id', 'c_1')->update(['body_json' => json_encode(['type' => 'doc', 'content' => [
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'watch', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://youtu.be/abc']]]]]],
        ['type' => 'image', 'attrs' => ['src' => 'https://i.ytimg.com/vi/abc/hq.jpg']],
    ]])]);
    cms()->table('menu_versions')->insert([
        ['menu_key' => 'main', 'version_type' => 'live', 'snapshot_json' => json_encode([['id' => 'yt', 'label' => ['ar' => 'يوتيوب'], 'target' => ['kind' => 'url', 'url' => 'https://www.youtube.com/@office']]])],
        ['menu_key' => 'social', 'version_type' => 'live', 'snapshot_json' => json_encode([
            ['id' => 's1', 'label' => ['ar' => '@office'], 'platform' => 'youtube', 'target' => ['kind' => 'url', 'url' => 'https://www.youtube.com/@office']],
            ['id' => 's2', 'label' => ['ar' => '@office'], 'platform' => 'x', 'target' => ['kind' => 'url', 'url' => 'https://youtu.be/abc']],
        ])],
    ]);

    $body = json_encode($this->getJson('/api/v1/public/content/c-1')->json('texts.ar.body'));
    $site = json_encode($this->getJson('/api/v1/public/settings')->json());

    expect($body)->not->toContain('youtu')->toContain('watch')
        ->and($site)->not->toContain('youtu');
});

// ---------------------------------------------------------------- social links (C102)

it('lists the official accounts with platform, handle and URL, including TikTok and Threads', function () {
    cms()->table('menu_versions')->insert(['menu_key' => 'social', 'version_type' => 'live', 'snapshot_json' => json_encode([
        ['id' => 's1', 'label' => ['ar' => '@alkhazaliofc', 'en' => '@alkhazaliofc'], 'platform' => 'facebook', 'target' => ['kind' => 'url', 'url' => 'https://www.facebook.com/alkhazaliofc']],
        ['id' => 's2', 'label' => ['ar' => '@alkhazaliofc'], 'platform' => 'tiktok', 'target' => ['kind' => 'url', 'url' => 'https://www.tiktok.com/@alkhazaliofc']],
        ['id' => 's3', 'label' => ['ar' => '@alkhazaliofc'], 'platform' => 'threads', 'target' => ['kind' => 'url', 'url' => 'https://www.threads.net/@alkhazaliofc']],
        ['id' => 's4', 'label' => ['ar' => 'x'], 'platform' => 'myspace', 'target' => ['kind' => 'url', 'url' => 'https://myspace.example/x']],
        ['id' => 's5', 'label' => ['ar' => 'x'], 'platform' => 'x', 'target' => ['kind' => 'url', 'url' => 'javascript:alert(1)']],
    ])]);

    $social = $this->getJson('/api/v1/public/settings')->json('social');

    expect(array_column($social, 'platform'))->toBe(['facebook', 'tiktok', 'threads'])
        ->and($social[0])->toBe(['platform' => 'facebook', 'handle' => ['ar' => '@alkhazaliofc', 'en' => '@alkhazaliofc', 'ku' => null, 'syr' => null], 'url' => 'https://www.facebook.com/alkhazaliofc']);
});

// ---------------------------------------------------------------- biography page

it('builds the biography page from the approved record of the configured person, never the email', function () {
    $dir = storage_path('framework/testing/content-'.uniqid());
    File::copyDirectory(base_path('content'), $dir);
    config(['site.content_path' => $dir]);
    File::put("{$dir}/settings.json", json_encode(['staffEmailUrl' => null, 'biographyPersonCode' => 'P-HEAD1']));
    cms()->table('people')->insert(['id' => 'p_1', 'code' => 'P-HEAD1', 'kind' => 'government', 'approved_snapshot_json' => json_encode([
        'kind' => 'government', 'active' => true, 'email' => 'private@example.gov.iq',
        'name' => ['ar' => 'الاسم', 'en' => 'Name'], 'bio' => ['ar' => 'سيرة'], 'portrait' => 'https://media.example.gov.iq/public/portrait.webp',
        'positions' => [
            ['title' => ['ar' => 'منصب سابق'], 'body' => ['ar' => ''], 'start' => '2018-01-01', 'end' => '2022-06-30'],
            ['title' => ['ar' => 'نائب رئيس مجلس الوزراء'], 'body' => ['ar' => ''], 'start' => '2024-05-01'],
        ],
    ])]);

    expect($this->getJson('/api/v1/public/info-pages')->json('pages'))->toContain('biography');
    $bio = $this->getJson('/api/v1/public/info-pages/biography')->assertOk()->json();

    expect($bio['name']['en'])->toBe('Name')
        ->and($bio['title']['ar'])->toBe('نائب رئيس مجلس الوزراء')
        ->and($bio['portrait'])->toBe(['src' => 'https://media.example.gov.iq/public/portrait.webp', 'width' => null, 'height' => null])
        ->and(array_map(fn ($e) => [$e['startYear'], $e['endYear']], $bio['entries']))->toBe([[2024, null], [2018, 2022]])
        ->and(json_encode($bio))->not->toContain('private@');

    File::put("{$dir}/settings.json", json_encode(['staffEmailUrl' => null, 'biographyPersonCode' => 'P-NOBODY']));
    $this->getJson('/api/v1/public/info-pages/biography')->assertNotFound();
});

it('keeps the extended programme icon set', function () {
    if (cmsV1()) {
        $this->markTestSkipped('Programme exists since CMS v2.');
    }
    cms()->table('programme_files')->insert(['id' => 'pf_1', 'sort_order' => 0, 'published_at' => ts($this->now)]);
    cms()->table('programme_file_versions')->insert(['programme_id' => 'pf_1', 'version_type' => 'live', 'slug' => 'health', 'icon' => 'health', 'stage' => 'planning']);

    expect($this->getJson('/api/v1/public/programme')->json('files.0.icon'))->toBe('health');
});

// ---------------------------------------------------------------- the office's Facebook page from the CMS

it('takes the office Facebook page only from SITE_FACEBOOK_PAGES: the CMS social menu never widens it', function () {
    config(['site.facebook_pages' => 'officepage']);
    cms()->table('menu_versions')->insert([
        ['menu_key' => 'social', 'version_type' => 'live', 'snapshot_json' => json_encode([
            ['id' => 's1', 'label' => ['ar' => '@office'], 'platform' => 'facebook', 'target' => ['kind' => 'url', 'url' => 'https://www.facebook.com/OfficePage/']],
            ['id' => 's2', 'label' => ['ar' => 'x'], 'platform' => 'x', 'target' => ['kind' => 'url', 'url' => 'https://www.facebook.com/notfacebookitem']],
        ])],
        // A draft menu never counts.
        ['menu_key' => 'social', 'version_type' => 'draft', 'snapshot_json' => json_encode([
            ['id' => 's9', 'label' => ['ar' => 'x'], 'platform' => 'facebook', 'target' => ['kind' => 'url', 'url' => 'https://www.facebook.com/draftpage']],
        ])],
    ]);
    libraryVideo('m_ok', 'https://www.facebook.com/officepage/videos/42');
    libraryVideo('m_x', 'https://www.facebook.com/notfacebookitem/videos/43');
    libraryVideo('m_draft', 'https://www.facebook.com/draftpage/videos/44');
    libraryVideo('m_other', 'https://www.facebook.com/otherpage/videos/45');

    $ids = collect($this->getJson('/api/v1/public/videos')->assertOk()->json('videos'))->pluck('id')->all();

    expect($ids)->toBe(['m_ok']);

    // The same live social link without the config: no Facebook page at all.
    config(['site.facebook_pages' => '']);
    app()->forgetScopedInstances();
    expect(app(FacebookPages::class)->all())->toBe([])
        ->and(collect($this->getJson('/api/v1/public/videos')->assertOk()->json('videos'))->pluck('id')->all())->toBe([]);
});

it('reads SITE_FACEBOOK_PAGES only, and reads only real page names from a Facebook link', function () {
    config(['site.facebook_pages' => '123456789']);
    cms()->table('menu_versions')->insert(['menu_key' => 'social', 'version_type' => 'live', 'snapshot_json' => json_encode([
        ['id' => 's1', 'label' => ['ar' => 'x'], 'platform' => 'facebook', 'target' => ['kind' => 'url', 'url' => 'https://www.facebook.com/watch']],
    ])]);

    expect(app(FacebookPages::class)->all())->toBe(['123456789'])
        ->and(FacebookPages::fromUrl('https://www.facebook.com/profile.php?id=987'))->toBe('987')
        ->and(FacebookPages::fromUrl('https://facebook.com/Office.Page?ref=x'))->toBe('office.page')
        ->and(FacebookPages::fromUrl('https://www.facebook.com/share/v/abc'))->toBeNull()
        ->and(FacebookPages::fromUrl('https://www.facebook.com.evil.example/office'))->toBeNull()
        ->and(FacebookPages::fromUrl('https://www.facebook.com/groups'))->toBeNull();
});
