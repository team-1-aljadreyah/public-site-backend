<?php

declare(strict_types=1);

/*
| The live CMS (2026-12-03, schema "v3", the test default): C100 albums (content_items.photos_json),
| C101 video length/platform, real image sizes (media_assets.w/h) and the public_site_media view.
| Media library ids resolve to public URLs only through that view and SITE_MEDIA_BASE_URL.
*/

use App\Modules\Cms\CmsTables;
use App\Modules\Deploy\ChangeFingerprint;
use App\Modules\PublicApi\Support\VideoLink;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    config(['site.build_token' => TEST_BUILD_TOKEN, 'site.media_base_url' => 'https://media.example.test']);
    $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN]);
    $this->now = Carbon::parse('2026-12-03 09:00:00', 'UTC');
    Carbon::setTestNow($this->now);
});

afterEach(fn () => Carbon::setTestNow());

function v3Only($test): void
{
    if (cmsBelowV3()) {
        $test->markTestSkipped('Live CMS (v3) feature.');
    }
}

function libraryFile(string $id, string $kind = 'image', string $visibility = 'public', ?string $key = null, ?int $w = 1600, ?int $h = 900): void
{
    cms()->table('media_assets')->insert(['id' => $id, 'uuid' => "u-{$id}", 'kind' => $kind, 'disk' => 'r2', 'object_key' => $key ?? "public/2026/{$id}.jpg",
        'original_filename' => "{$id}.jpg", 'size_label' => '1.2 MB', 'w' => $w, 'h' => $h, 'visibility' => $visibility,
        'uploaded_at' => ts(Carbon::now()), 'updated_at' => ts(Carbon::now())]);
}

it('serves the cover and the album as public URLs with their real size, never private files', function () {
    v3Only($this);
    libraryFile('m_cover');
    libraryFile('m_a1', w: 800, h: 600);
    libraryFile('m_priv', visibility: 'private', key: 'private/2026/secret.jpg');
    libraryFile('m_vid', kind: 'video');
    cmsContent('c_1', $this->now, ['art' => 'm_cover', 'photos_json' => json_encode(['m_a1', 'm_priv', 'm_vid', 'm_missing', 'javascript:x', 42])]);
    cmsTranslation('c_1', 'ar', $this->now, ['seo_slug' => 'album']);

    $item = $this->getJson('/api/v1/public/content/album')->assertOk()->json();

    expect($item['cover'])->toBe(['src' => 'https://media.example.test/public/2026/m_cover.jpg', 'width' => 1600, 'height' => 900])
        ->and($item['art'])->toBeNull()
        ->and($item['photos'])->toBe([['src' => 'https://media.example.test/public/2026/m_a1.jpg', 'width' => 800, 'height' => 600]])
        ->and(json_encode($item))->not->toContain('secret')->not->toContain('private/');
    expect($this->getJson('/api/v1/public/content')->json('items.0.photos'))->toHaveCount(1);
});

it('returns no media URLs without the public media address, or with an unsafe one', function (?string $base) {
    v3Only($this);
    config(['site.media_base_url' => $base]);
    libraryFile('m_cover');
    cmsContent('c_1', $this->now, ['art' => 'm_cover', 'photos_json' => json_encode(['m_cover'])]);
    cmsTranslation('c_1', 'ar', $this->now, ['seo_slug' => 'x']);

    expect($this->getJson('/api/v1/public/content/x')->json())->toMatchArray(['cover' => null, 'photos' => []]);
})->with([
    'unset' => null,
    'http' => 'http://media.example.test',
    'with a query' => 'https://media.example.test/?a=1',
    'javascript' => 'javascript:alert(1)',
]);

it('refuses storage keys that could point elsewhere', function (string $key) {
    v3Only($this);
    libraryFile('m_odd', key: $key);
    cmsContent('c_1', $this->now, ['art' => 'm_odd']);
    cmsTranslation('c_1', 'ar', $this->now, ['seo_slug' => 'x']);

    expect($this->getJson('/api/v1/public/content/x')->json('cover'))->toBeNull();
})->with([
    'parent dir' => 'public/../private/a.jpg',
    'double slash' => 'public//evil.example/a.jpg',
    'backslash' => 'public\\a.jpg',
    'space' => 'public/a b.jpg',
    'newline' => "public/a.jpg\nx",
]);

it('reads each page of results with one media query, not one per item', function () {
    v3Only($this);
    foreach (range(1, 20) as $i) {
        libraryFile("m_{$i}");
        cmsContent("c_{$i}", $this->now, ['art' => "m_{$i}", 'photos_json' => json_encode(["m_{$i}"])]);
        cmsTranslation("c_{$i}", 'ar', $this->now, ['seo_slug' => "item-{$i}"]);
    }
    $queries = 0;
    cms()->listen(function ($q) use (&$queries) {
        $queries += str_contains($q->sql, 'from "'.CmsTables::MEDIA_VIEW.'"') ? 1 : 0;
    });

    expect($this->getJson('/api/v1/public/content')->json('items'))->toHaveCount(20)
        ->and($queries)->toBe(1);
});

it('serves the share image and media-kit files from the library', function () {
    v3Only($this);
    libraryFile('m_share', w: 1200, h: 630);
    cms()->table('media_assets')->insert(['id' => 'm_logo', 'uuid' => 'u-logo', 'kind' => 'document', 'disk' => 'r2', 'object_key' => 'public/kit/logo-pack.zip',
        'original_filename' => 'logo pack.zip', 'size_label' => '3 MB', 'visibility' => 'public', 'uploaded_at' => ts($this->now)]);
    libraryFile('m_priv', visibility: 'private');
    cms()->table('seo_settings')->insert(['id' => 'default', 'title_template_json' => '{}', 'description_json' => '{}', 'share_image_id' => 'm_share', 'sitemap_excluded_json' => '[]']);
    cms()->table('info_documents')->insert(['doc_key' => 'mediaKit', 'draft_json' => '{}', 'published_at' => ts($this->now),
        'live_json' => json_encode(['blocks' => [['id' => 'logo', 'title' => ['ar' => 'الشعار'], 'text' => [], 'mediaIds' => ['m_logo', 'm_priv']]]])]);

    expect($this->getJson('/api/v1/public/settings')->json('seo.shareImage'))->toBe(['src' => 'https://media.example.test/public/2026/m_share.jpg', 'width' => 1200, 'height' => 630])
        ->and($this->getJson('/api/v1/public/info-pages/media-kit')->json('blocks.0.files'))
        ->toBe([['name' => 'logo pack.zip', 'kind' => 'document', 'size' => '3 MB', 'url' => 'https://media.example.test/public/kit/logo-pack.zip']]);
});

it('serves the video length; the CMS platform label never hides a valid link or lets a bad one through', function () {
    v3Only($this);
    config(['site.facebook_pages' => 'officepage']);
    $video = function (string $id, string $platform, string $source, ?string $embed, ?string $length) {
        cms()->table('media_assets')->insert(['id' => $id, 'uuid' => "u-{$id}", 'kind' => 'video', 'disk' => $platform, 'original_filename' => 'v',
            'size_label' => 'x', 'art' => 'podium', 'visibility' => 'public', 'uploaded_at' => ts(Carbon::now()), 'updated_at' => ts(Carbon::now())]);
        cms()->table('media_videos')->insert(['media_id' => $id, 'source_url' => $source, 'embed_url' => $embed, 'oembed_status' => 'ready', 'platform' => $platform,
            'length' => $length, 'transcript_ar' => '', 'transcript_en' => '', 'transcript_ku' => '', 'transcript_syr' => '']);
    };
    $video('m_r', 'rumble', 'https://rumble.com/vab1-x.html', 'https://rumble.com/embed/vab1/', '12:05');
    $video('m_f', 'facebook', 'https://www.facebook.com/officepage/videos/123', null, '1:02:03');
    $video('m_old', 'rumble', 'https://www.facebook.com/officepage/videos/9', null, '<b>5</b>'); // saved before C101: default label
    $video('m_yt', 'facebook', 'https://www.youtube.com/watch?v=abc', null, '1:00');

    $videos = collect($this->getJson('/api/v1/public/videos')->json('videos'))->keyBy('id');

    expect($videos->keys()->sort()->values()->all())->toBe(['m_f', 'm_old', 'm_r'])
        ->and($videos['m_old'])->toMatchArray(['platform' => 'facebook', 'length' => null])
        ->and($videos['m_r']['length'])->toBe('12:05')
        ->and($videos['m_f'])->toMatchArray(['platform' => 'facebook', 'length' => '1:02:03', 'url' => 'https://www.facebook.com/officepage/videos/123']);
});

it('accepts facebook.com/watch/?v= only when reels are switched on, and never fb.watch or share links', function (string $url, bool $reels, ?string $expected) {
    config(['site.facebook_pages' => 'officepage', 'site.facebook_reels' => $reels]);

    expect(VideoLink::facebookAny($url)['url'] ?? null)->toBe($expected);
})->with([
    'watch, off' => ['https://www.facebook.com/watch/?v=123', false, null],
    'watch, on' => ['https://www.facebook.com/watch/?v=123', true, 'https://www.facebook.com/watch/?v=123'],
    'watch, tracking params dropped' => ['https://www.facebook.com/watch/?v=123&mibextid=x', true, 'https://www.facebook.com/watch/?v=123'],
    'watch, v not first' => ['https://www.facebook.com/watch/?ref=share&v=123', true, 'https://www.facebook.com/watch/?v=123'],
    'watch, non-digit v' => ['https://www.facebook.com/watch/?v=12a', true, null],
    'watch, other host' => ['https://m.facebook.com.evil.example/watch/?v=123', true, null],
    'fb.watch' => ['https://fb.watch/abc/', true, null],
    'share v' => ['https://www.facebook.com/share/v/abc/', true, null],
    'share r' => ['https://www.facebook.com/share/r/abc/', true, null],
    'office page' => ['https://www.facebook.com/officepage/videos/5', false, 'https://www.facebook.com/officepage/videos/5'],
]);

it('reports the schema level and which features are off', function () {
    $code = Artisan::call('site:check-cms-schema', ['--require-v3' => true]);
    $out = Artisan::output();

    if (cmsBelowV3()) {
        expect($code)->toBe(1)->and($out)->toContain('v3 features are off');
    } else {
        expect($code)->toBe(0)->and($out)->toContain('CMS schema v3');
    }
});

it('prints cPanel views that hold only public rows and granted columns', function () {
    Artisan::call('site:grants-sql', ['--mode' => 'views', '--database' => 'acct_cms', '--views-database' => 'acct_publicsite']);
    $sql = Artisan::output();

    expect($sql)->toContain('VIEW `acct_publicsite`.`content_items` AS SELECT')
        ->toContain("WHERE `status` = 'published'")
        ->toContain('VIEW `acct_publicsite`.`public_site_settings`')
        ->toContain('VIEW `acct_publicsite`.`public_site_media`')
        ->toContain("WHERE `visibility` = 'public'")
        ->not->toContain('secret_encrypted')
        ->not->toContain('`email`')
        ->not->toContain('GRANT')
        ->not->toContain('CREATE USER');
    // The storage key is only ever selected by the public media view (rows filtered to public files).
    expect(substr_count($sql, '`object_key` AS `storage_key`'))->toBe(1)
        ->and($sql)->not->toContain('`object_key`,')->not->toContain('`object_key` FROM');

    expect(Artisan::call('site:grants-sql', ['--mode' => 'views', '--database' => 'acct_cms']))->toBe(1)
        ->and(Artisan::call('site:grants-sql', ['--mode' => 'views', '--database' => 'acct_cms', '--views-database' => 'acct_cms']))->toBe(1)
        ->and(Artisan::call('site:grants-sql', ['--mode' => 'views', '--database' => 'acct_cms', '--views-database' => 'x`; DROP']))->toBe(1);
});

it('uses w/h with the dims fallback in the media view SQL, and dims only before v3', function () {
    expect(CmsTables::mediaViewSql('cms', 'cms', 'v3'))->toContain('COALESCE(`w`')->toContain('COALESCE(`h`')
        ->and(CmsTables::mediaViewSql('cms', 'cms', 'v2'))->not->toContain('`w`')->toContain('`dims`');
});

it('rebuilds the site when a public picture is replaced under the same id', function () {
    v3Only($this);
    libraryFile('m_cover');
    $fingerprint = app(ChangeFingerprint::class);
    $before = $fingerprint->compute($this->now);
    app()->forgetScopedInstances();
    cms()->table('media_assets')->where('id', 'm_cover')->update(['object_key' => 'public/2026/new.jpg']);

    expect(app(ChangeFingerprint::class)->compute($this->now))->not->toBe($before);
});

it('serves attachments with a public https URL only: private ones are left out, never the logged-in download path', function () {
    cmsContent('c_dec', $this->now, ['type' => 'decision', 'files_json' => json_encode([
        ['name' => 'قرار.pdf', 'kind' => 'pdf', 'size' => '240 KB', 'url' => 'https://media.example.test/public/2026/12/a.pdf'],
        ['name' => 'private.pdf', 'kind' => 'pdf', 'size' => '1 MB', 'url' => '/api/v1/media/m_priv/download'],
        ['name' => 'old.pdf', 'kind' => 'pdf', 'size' => '1 MB'],
        ['name' => 'js.pdf', 'kind' => 'pdf', 'size' => '1 MB', 'url' => 'javascript:alert(1)'],
        ['name' => 'http.pdf', 'kind' => 'pdf', 'size' => '1 MB', 'url' => 'http://storage.ama8.uk/public/x.pdf'],
        ['name' => 'proto.pdf', 'kind' => 'pdf', 'size' => '1 MB', 'url' => '//evil.example/x.pdf'],
    ])]);
    cmsTranslation('c_dec', 'ar', $this->now, ['seo_slug' => 'decision']);

    $files = $this->getJson('/api/v1/public/content/decision')->assertOk()->json('files');

    // Only the public file; the others (private, no link, bad links) are left out, names and sizes included.
    expect(array_column($files, 'url'))->toBe(['https://media.example.test/public/2026/12/a.pdf'])
        ->and(json_encode($files, JSON_UNESCAPED_UNICODE))->not->toContain('private.pdf')->not->toContain('old.pdf')->not->toContain('1 MB')
        ->and($files[0])->toBe(['name' => 'قرار.pdf', 'kind' => 'pdf', 'size' => '240 KB', 'url' => 'https://media.example.test/public/2026/12/a.pdf'])
        ->and(json_encode($files))->not->toContain('/api/v1/media')->not->toContain('javascript')->not->toContain('evil');
});

it('serves a library video its title from the public videos view, never a private file name', function () {
    v3Only($this);
    config(['site.facebook_pages' => 'officepage']);
    $add = function (string $id, string $name, string $visibility = 'public', string $kind = 'video') {
        cms()->table('media_assets')->insert(['id' => $id, 'uuid' => "u-{$id}", 'kind' => $kind, 'disk' => 'facebook', 'original_filename' => $name,
            'size_label' => 'Facebook', 'art' => 'podium', 'visibility' => $visibility, 'uploaded_at' => ts($this->now), 'updated_at' => ts($this->now)]);
        if ($kind === 'video') {
            cms()->table('media_videos')->insert(['media_id' => $id, 'source_url' => 'https://www.facebook.com/officepage/videos/'.crc32($id), 'oembed_status' => 'ready',
                'platform' => 'facebook', 'transcript_ar' => '', 'transcript_en' => '', 'transcript_ku' => '', 'transcript_syr' => '']);
        }
    };
    $add('m_v1', "  مؤتمر\u{202E} صحفي \n ");
    $add('m_v2', '');
    $add('m_priv', 'سري', 'private');
    $add('m_doc', 'عريضة-أحمد.pdf', 'public', 'pdf');

    $videos = collect($this->getJson('/api/v1/public/videos')->assertOk()->json('videos'))->keyBy('id');

    expect($videos->keys()->sort()->values()->all())->toBe(['m_v1', 'm_v2'])
        ->and($videos['m_v1']['title'])->toBe(['ar' => 'مؤتمر صحفي', 'en' => null, 'ku' => null, 'syr' => null])
        ->and($videos['m_v2']['title']['ar'])->toBeNull()
        ->and(cms()->table(CmsTables::VIDEO_VIEW)->pluck('id')->sort()->values()->all())->toBe(['m_v1', 'm_v2']);
});
