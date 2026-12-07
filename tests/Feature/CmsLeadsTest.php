<?php

declare(strict_types=1);

use App\Modules\PublicApi\CmsExtrasRepository;
use App\Modules\PublicApi\Support\VideoLink;
use App\Modules\PublicApi\Support\Vtt;
use Illuminate\Support\Carbon;

/**
 * Leads from the cms-backend audit (run 3) that our read path decides: N7 (homepage and menus never
 * reach unpublished content), N4 (Rumble page links rebuilt, never passed through), N5 (caption cues
 * as plain text), and the redirect rules we write for the site.
 */
beforeEach(function () {
    config(['site.build_token' => TEST_BUILD_TOKEN, 'site.public_url' => 'https://mp.ama8.uk']);
    $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN]);
    $this->now = Carbon::parse('2026-12-07 09:00:00', 'UTC');
    Carbon::setTestNow($this->now);
});

afterEach(fn () => Carbon::setTestNow());

/** One published item, and one item for each way content can be not public (now). */
function leadsContent(Carbon $now): void
{
    cmsContent('c_ok', $now, ['type' => 'news']);
    cmsContent('c_draft', $now, ['type' => 'news', 'status' => 'draft']);
    cmsContent('c_review', $now, ['type' => 'news', 'status' => 'review']);
    cmsContent('c_withdrawn', $now, ['type' => 'news', 'status' => 'withdrawn']);
    cmsContent('c_future', $now, ['type' => 'news', 'publish_at' => ts($now->copy()->addDay())]);
    cmsContent('c_expired', $now, ['type' => 'news', 'expire_at' => ts($now->copy()->subMinute())]);
    foreach (['c_ok', 'c_draft', 'c_review', 'c_withdrawn', 'c_future', 'c_expired'] as $id) {
        cms()->table('content_translations')->where('content_id', $id)->where('lang', 'ar')
            ->update(['title' => "TITLE-{$id}"]);
    }
}

const LEADS_HIDDEN = ['c_draft', 'c_review', 'c_withdrawn', 'c_future', 'c_expired'];

it('N7: homepage picks, slides and content links resolve only to published content inside its window', function () {
    leadsContent($this->now);
    $live = cms()->table('homepage_versions')->insertGetId(['version_type' => 'live', 'published_at' => ts($this->now)]);
    $block = fn (array $b) => cms()->table('homepage_blocks')->insertGetId([...['version_id' => $live, 'enabled' => true, 'title_ar' => 'x'], ...$b]);
    $hero = $block(['block_uid' => 'b1', 'kind' => 'hero', 'sort_order' => 0]);
    // item_count 0: no fill, only the editor's picks.
    $latest = $block(['block_uid' => 'b4', 'kind' => 'latestNews', 'sort_order' => 1, 'item_count' => 10, 'source_types_json' => '[]']);
    $links = $block(['block_uid' => 'b2', 'kind' => 'quickCards', 'sort_order' => 2]);

    $rows = [];
    foreach (['c_ok', ...LEADS_HIDDEN] as $i => $id) {
        $rows[] = ['block_id' => $hero, 'item_kind' => 'slide', 'sort_order' => $i, 'content_id' => $id, 'art' => 'river', 'payload_json' => null];
        $rows[] = ['block_id' => $latest, 'item_kind' => 'picked', 'sort_order' => $i, 'content_id' => $id, 'art' => null, 'payload_json' => null];
        $rows[] = ['block_id' => $links, 'item_kind' => 'link', 'sort_order' => $i, 'content_id' => null, 'art' => null,
            'payload_json' => json_encode(['id' => "l{$i}", 'label' => ['ar' => 'x'], 'target' => ['kind' => 'content', 'id' => $id]])];
    }
    cms()->table('homepage_block_items')->insert($rows);

    $blocks = collect($this->getJson('/api/v1/public/homepage')->assertOk()->json('blocks'))->keyBy('id');

    expect(array_column($blocks['b1']['slides'], 'slug'))->toBe(['c-ok'])
        ->and($blocks['b4']['items']['ar'])->toBe(['c-ok'])
        ->and(array_column($blocks['b2']['links'], 'contentSlug'))->toBe(['c-ok']);
    $json = json_encode($blocks->all(), JSON_UNESCAPED_UNICODE);
    foreach (LEADS_HIDDEN as $id) {
        expect($json)->not->toContain('"'.str_replace('_', '-', $id).'"')->not->toContain("TITLE-{$id}");
    }
});

it('N7: menu items (also nested) resolve only to published content inside its window', function () {
    leadsContent($this->now);
    $children = array_map(fn (string $id) => ['id' => "m-{$id}", 'label' => ['ar' => 'x'], 'target' => ['kind' => 'content', 'id' => $id]], LEADS_HIDDEN);
    cms()->table('menus')->insert(['key' => 'main']);
    cms()->table('menu_versions')->insert(['menu_key' => 'main', 'version_type' => 'live', 'snapshot_json' => json_encode([
        ['id' => 'm-ok', 'label' => ['ar' => 'x'], 'target' => ['kind' => 'content', 'id' => 'c_ok'], 'children' => $children],
        ...$children,
    ])]);

    $menus = $this->getJson('/api/v1/public/menus')->assertOk()->json('menus');

    expect($menus['main'])->toHaveCount(1)
        ->and($menus['main'][0]['contentSlug'])->toBe('c-ok')
        ->and($menus['main'][0]['children'] ?? [])->toBe([]);
    foreach (LEADS_HIDDEN as $id) {
        expect(json_encode($menus))->not->toContain('"'.str_replace('_', '-', $id).'"');
    }
});

it('N4: rebuilds the Rumble page link from its checked parts, never passing the stored one through', function (?string $stored, string $expected) {
    $link = VideoLink::rumble('https://rumble.com/embed/v1abc/', $stored);

    expect($link['url'])->toBe($expected)
        ->and($link['embedUrl'])->toBe('https://rumble.com/embed/v1abc/');
})->with([
    'plain page' => ['https://rumble.com/v1abc-press-conference.html', 'https://rumble.com/v1abc-press-conference.html'],
    'www, host in capitals' => ['https://WWW.Rumble.com/v1abc-x.html', 'https://rumble.com/v1abc-x.html'],
    'userinfo with a backslash' => ['https://evil.example\@rumble.com/v1abc-x.html', 'https://rumble.com/embed/v1abc/'],
    'userinfo' => ['https://evil.example@rumble.com/v1abc-x.html', 'https://rumble.com/embed/v1abc/'],
    'backslash in the path' => ['https://rumble.com\evil.example/v1abc-x.html', 'https://rumble.com/embed/v1abc/'],
    'query' => ['https://rumble.com/v1abc-x.html?ref=evil', 'https://rumble.com/embed/v1abc/'],
    'fragment with markup' => ['https://rumble.com/v1abc-x.html#"><img src=x onerror=alert(1)>', 'https://rumble.com/embed/v1abc/'],
    'trailing newline' => ["https://rumble.com/v1abc-x.html\n", 'https://rumble.com/embed/v1abc/'],
    'http' => ['http://rumble.com/v1abc-x.html', 'https://rumble.com/embed/v1abc/'],
    'none' => [null, 'https://rumble.com/embed/v1abc/'],
]);

it('N4: the API serves the rebuilt link for a video stored with an attacker host in userinfo', function () {
    cms()->table('media_assets')->insert(['id' => 'm_evil', 'uuid' => 'u-evil', 'kind' => 'video', 'disk' => 'rumble', 'original_filename' => 'v',
        'size_label' => 'x', 'art' => 'podium', 'visibility' => 'public', 'uploaded_at' => ts($this->now), 'updated_at' => ts($this->now)]);
    cms()->table('media_videos')->insert(['media_id' => 'm_evil', 'source_url' => 'https://evil.example\@rumble.com/v1abc-x.html',
        'embed_url' => 'https://rumble.com/embed/v1abc/', 'oembed_status' => 'ready',
        'transcript_ar' => '', 'transcript_en' => '', 'transcript_ku' => '', 'transcript_syr' => '']);

    $videos = $this->getJson('/api/v1/public/videos')->assertOk()->json('videos');

    expect($videos[0]['url'])->toBe('https://rumble.com/embed/v1abc/')
        ->and(json_encode($videos))->not->toContain('evil.example');
});

it('N5: caption cues are plain text only: no tags (also encoded ones), no STYLE, NOTE or REGION blocks', function () {
    $vtt = "WEBVTT - header text <script>x</script>\n\n"
        ."STYLE\n::cue { background: url(https://evil.example/track.png) }\n\n"
        ."NOTE <img src=x onerror=alert(1)>\n\n"
        ."REGION\nid:fred\n\n"
        ."00:00.000 --> 00:01.000\n<v Minister><b>Hello</b> <c.red>world</c></v>\n\n"
        ."00:01.000 --> 00:02.000\n&lt;img src=x onerror=alert(1)&gt;Safe &amp; sound\n\n"
        ."00:02.000 --> 00:03.000\n<script>alert(1)</script>\n\n"
        ."00:03.000 --> 00:04.000\nمرحبا &lrm;بكم\x07\n";

    $cues = Vtt::cues($vtt);

    expect(array_column($cues, 'text'))->toBe(['Hello world', 'Safe & sound', 'alert(1)', 'مرحبا بكم']);
    $all = json_encode($cues, JSON_UNESCAPED_UNICODE);
    expect($all)->not->toMatch('/<\s*[a-z!\/?]/i')
        ->not->toContain('evil.example')
        ->not->toContain('::cue')
        ->not->toContain('onerror');
});

it('writes only safe redirect rules: one plain line each, never off-site except to allowed hosts', function () {
    if (! cms()->getSchemaBuilder()->hasTable('seo_redirects')) {
        $this->markTestSkipped('CMS v1 has no SEO tables (no redirects).');
    }
    cms()->table('seo_settings')->insert(['id' => 1, 'title_template_json' => '{}', 'description_json' => '{}', 'share_image_id' => null,
        'sitemap_excluded_json' => '[]', 'updated_at' => ts($this->now)]);
    $rules = [
        ['/old-page', '/ar/news', 301],                       // kept
        ['/old-2', 'https://mp.ama8.uk/ar/about', 302],       // kept: our own host
        ["/x\n/* https://evil.example 200", '/ar', 301],      // a second rule smuggled in a line break
        ['/x', "/ar?a=1\n/* https://evil.example 200", 301],
        ['/x2', '/ar?a=1 /*', 301],
        ['/y', 'https://evil.example/', 301],                 // another host
        ['/y2', '//evil.example/x', 301],
        ['/y3', '/\evil.example', 301],
        ['/y4', 'https://mp.ama8.uk@evil.example/', 301],
        ['/y5', 'http://mp.ama8.uk/', 301],
        ['/y6', 'javascript:alert(1)', 301],
        ['/*', '/ar', 301],                                   // wildcard
        ['/:splat', '/ar', 301],                              // placeholder
        ['/petitions', '/ar', 301],                           // a real page
        ['/ar/%2e%2e/contact', '/ar', 301],                   // encoded dot segment
        ['/z', '/ar', 200],                                   // a rewrite, not a redirect
    ];
    foreach ($rules as $i => [$from, $to, $code]) {
        cms()->table('seo_redirects')->insert(['id' => "r{$i}", 'from_path' => $from, 'to_path' => $to, 'code' => $code]);
    }

    $redirects = $this->getJson('/api/v1/public/settings')->assertOk()->json('redirects');

    expect($redirects)->toBe([
        ['from' => '/old-2', 'to' => 'https://mp.ama8.uk/ar/about', 'status' => 302],
        ['from' => '/old-page', 'to' => '/ar/news', 'status' => 301],
    ]);
    foreach ($redirects as $r) {
        expect($r['from'].$r['to'])->not->toMatch('/[\s*\\\\]/');
    }
    expect(CmsExtrasRepository::redirectTo("/ar?a=1\n"))->toBe('/ar?a=1'); // trimmed: still one line
});
