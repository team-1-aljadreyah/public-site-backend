<?php

declare(strict_types=1);

/*
| One test (or more) per finding of the 2026-12-01 security review (docs/security-review.md).
*/

use App\Http\Middleware\GuardRequests;
use App\Modules\ContentFiles\ContentFiles;
use App\Modules\Deploy\ChangeFingerprint;
use App\Modules\PublicApi\Support\Safe;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

function asBuild($test)
{
    config(['site.build_token' => TEST_BUILD_TOKEN]);

    return $test->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN]);
}

function hostileDoc(): string
{
    return json_encode(['type' => 'doc', 'content' => [
        ['type' => 'paragraph', 'attrs' => ['onclick' => 'alert(1)', 'textAlign' => 'center'], 'content' => [
            ['type' => 'text', 'text' => 'safe', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]]],
            ['type' => 'text', 'text' => 'proto', 'marks' => [['type' => 'link', 'attrs' => ['href' => '//evil.example']]]],
            ['type' => 'text', 'text' => 'back', 'marks' => [['type' => 'link', 'attrs' => ['href' => '/\\evil.example']]]],
            ['type' => 'text', 'text' => 'ok', 'marks' => [['type' => 'link', 'attrs' => ['href' => '/news/x']], ['type' => 'style', 'attrs' => ['css' => 'x']]]],
            ['type' => 'text', 'text' => 'mail', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'mailto:press@example.gov.iq']]]],
            ['type' => 'text', 'text' => 'userinfo', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://good.example@evil.example/']]]],
        ]],
        ['type' => 'iframe', 'attrs' => ['src' => 'https://evil.example']],
        ['type' => 'html', 'content' => '<script>alert(1)</script>'],
        ['type' => 'image', 'attrs' => ['src' => 'data:text/html,<script>alert(1)</script>', 'onerror' => 'alert(1)']],
        ['type' => 'image', 'attrs' => ['src' => 'https://media.example.gov.iq/a.webp', 'alt' => 'صورة', 'onerror' => 'alert(1)']],
        ['type' => 'heading', 'attrs' => ['level' => 1], 'content' => [['type' => 'text', 'text' => 'h']]],
    ]]);
}

// ---------------------------------------------------------------- F1: CMS data re-checked on the way out

it('F1: strips every unsafe node, mark, attribute and link from rich text', function () {
    $now = Carbon::parse('2026-12-01 09:00:00', 'UTC');
    Carbon::setTestNow($now);
    cmsContent('c_evil', $now);
    cms()->table('content_translations')->where('content_id', 'c_evil')->update(['seo_slug' => 'evil', 'body_json' => hostileDoc()]);

    $body = asBuild($this)->getJson('/api/v1/content/evil')->assertOk()->json('texts.ar.body');
    $json = json_encode($body);

    expect($json)->not->toContain('javascript:')->not->toContain('//evil')->not->toContain('evil.example')
        ->not->toContain('iframe')->not->toContain('script')->not->toContain('onclick')->not->toContain('onerror')
        ->not->toContain('data:')->not->toContain('"style"')->not->toContain('"html"');

    $paragraph = $body['content'][0];
    expect($paragraph['attrs'])->toBe(['textAlign' => 'center'])
        ->and(array_column($paragraph['content'], 'text'))->toBe(['safe', 'proto', 'back', 'ok', 'mail', 'userinfo']) // text kept
        ->and($paragraph['content'][3]['marks'])->toBe([['type' => 'link', 'attrs' => ['href' => '/news/x']]])
        ->and($paragraph['content'][4]['marks'])->toBe([['type' => 'link', 'attrs' => ['href' => 'mailto:press@example.gov.iq']]])
        ->and(array_column($body['content'], 'type'))->toBe(['paragraph', 'image', 'heading'])
        ->and($body['content'][1]['attrs'])->toBe(['src' => 'https://media.example.gov.iq/a.webp', 'alt' => 'صورة'])
        ->and($body['content'][2]['attrs'])->toBe(['level' => 2]);
    Carbon::setTestNow();
});

it('F1: caps nesting depth so a hostile body cannot blow up the build', function () {
    $node = ['type' => 'text', 'text' => 'deep'];
    for ($i = 0; $i < 200; $i++) {
        $node = ['type' => 'blockquote', 'content' => [$node]];
    }
    $doc = Safe::doc(['type' => 'doc', 'content' => [$node]]);

    $depth = 0;
    $walk = $doc;
    while (isset($walk['content'][0])) {
        $walk = $walk['content'][0];
        $depth++;
    }
    expect($depth)->toBeLessThanOrEqual(25);
});

it('F1: menus keep only known sections, https links and real platforms', function () {
    $now = Carbon::parse('2026-12-01 09:00:00', 'UTC');
    Carbon::setTestNow($now);
    cms()->table('menu_versions')->insert(['menu_key' => 'main', 'version_type' => 'live', 'snapshot_json' => json_encode([
        ['id' => 'a', 'label' => ['ar' => 'ok'], 'target' => ['kind' => 'section', 'section' => 'news']],
        ['id' => 'b', 'label' => ['ar' => 'x'], 'target' => ['kind' => 'section', 'section' => '/evil.example']],
        ['id' => 'c', 'label' => ['ar' => 'x'], 'target' => ['kind' => 'section', 'section' => 'javascript:alert(1)']],
        ['id' => 'd', 'label' => ['ar' => 'x'], 'target' => ['kind' => 'url', 'url' => 'http://plain.example']],
        ['id' => 'e', 'label' => ['ar' => 'x'], 'target' => ['kind' => 'url', 'url' => 'https://good.example@evil.example']],
        ['id' => 'f', 'label' => ['ar' => 'ok'], 'target' => ['kind' => 'url', 'url' => 'https://www.example.gov.iq/a?b=c'], 'platform' => '"><x'],
        ['id' => 'g', 'label' => ['ar' => 'x'], 'target' => ['kind' => 'category', 'id' => 'javascript:alert(1)']],
    ])]);

    $main = asBuild($this)->getJson('/api/v1/site')->assertOk()->json('menus.main');

    expect(array_column($main, 'id'))->toBe(['a', 'f'])
        ->and($main[1])->not->toHaveKey('platform');
    Carbon::setTestNow();
});

it('F1: people get only a placeholder-name portrait and an https website', function () {
    cms()->table('people')->insert(['id' => 'p_x', 'code' => 'P-X', 'kind' => 'minister', 'approved_snapshot_json' => json_encode([
        'name' => ['ar' => 'اسم'], 'portrait' => 'javascript:alert(1)', 'website' => 'javascript:alert(1)//https://',
    ])]);

    $person = asBuild($this)->getJson('/api/v1/people')->assertOk()->json('people.0');

    expect($person['portrait'])->toBeNull()->and($person['website'])->toBeNull();
});

it('F1: placeholder names (art) are names, never URLs or markup', function () {
    expect(Safe::name('podium'))->toBe('podium')
        ->and(Safe::name('javascript:alert(1)'))->toBeNull()
        ->and(Safe::name('"><img>'))->toBeNull()
        ->and(Safe::name('https://evil.example/x.png'))->toBeNull();
});

// ---------------------------------------------------------------- F2: content files

function contentCopy(): string
{
    $dir = storage_path('framework/testing/content-'.uniqid());
    File::copyDirectory(base_path('content'), $dir);
    config(['site.content_path' => $dir]);

    return $dir;
}

afterEach(function () {
    File::deleteDirectories(storage_path('framework/testing'));
});

it('F2: CMS redirects can never point off-site, whatever the CMS accepted', function (string $from, string $to, int $code) {
    if (cmsV1()) {
        $this->markTestSkipped('Redirects come from the CMS since v2.');
    }
    cms()->table('seo_redirects')->insert([
        ['id' => 'r_ok', 'from_path' => '/media', 'to_path' => '/photos', 'code' => 301],
        ['id' => 'r_bad', 'from_path' => $from, 'to_path' => $to, 'code' => $code],
    ]);

    $redirects = asBuild($this)->getJson('/api/v1/site')->assertOk()->json('redirects');

    expect($redirects)->toBe([['from' => '/media', 'to' => '/photos', 'status' => 301]]);
})->with([
    'protocol-relative target' => ['/a', '//evil.example', 301],
    'backslash target' => ['/a', '/\\evil.example', 301],
    'javascript target' => ['/a', 'javascript:alert(1)', 301],
    'http target' => ['/a', 'http://evil.example', 301],
    'userinfo target' => ['/a', 'https://good@evil.example', 301],
    'mailto target' => ['/a', 'mailto:x@example.gov.iq', 301],
    'protocol-relative source' => ['//a', '/b', 301],
    'odd status' => ['/a', '/b', 307],
]);

it('F2: an invalid content file is refused when served, so the build fails instead', function () {
    $dir = contentCopy();
    File::put("{$dir}/settings.json", json_encode(['staffEmailUrl' => '//evil.example']));

    $response = asBuild($this)->getJson('/api/v1/site');

    $response->assertStatus(500)->assertExactJson(['message' => 'Server error.', 'code' => 'SERVER_ERROR']);
    expect($response->getContent())->not->toContain('evil');
});

it('F2: page bodies must be Tiptap documents and are sanitised when served', function () {
    $dir = contentCopy();
    File::put("{$dir}/pages/bad.json", json_encode(['title' => ['ar' => 'x'], 'body' => ['ar' => '<img src=x onerror=alert(1)>']]));
    expect(implode("\n", app(ContentFiles::class)->problems()))->toContain('content/pages/bad.json: The body.ar must be a Tiptap document');

    File::delete("{$dir}/pages/bad.json");
    File::put("{$dir}/pages/about.json", json_encode(['title' => ['ar' => 'عن المكتب'], 'body' => ['ar' => json_decode(hostileDoc(), true)]]));
    $page = asBuild($this)->getJson('/api/v1/pages/about')->assertOk()->json();

    expect(json_encode($page))->not->toContain('javascript:')->not->toContain('iframe')->not->toContain('onerror')
        ->and($page['body']['en'])->toBeNull();
});

it('F2: oversized content files are refused', function () {
    $dir = contentCopy();
    File::put("{$dir}/albums.json", '{"albums":[], "pad":"'.str_repeat('x', ContentFiles::MAX_BYTES).'"}');

    expect(implode("\n", app(ContentFiles::class)->problems()))->toContain('content/albums.json: larger than 2 MB.');
});

// ---------------------------------------------------------------- F3: rate limiting and /health

it('F3: one IPv6 /64 is one client', function () {
    expect(GuardRequests::clientKey('2001:db8:aa:bb::1'))->toBe(GuardRequests::clientKey('2001:db8:aa:bb:ffff:1:2:3'))
        ->and(GuardRequests::clientKey('2001:db8:aa:bb::1'))->not->toBe(GuardRequests::clientKey('2001:db8:aa:cc::1'))
        ->and(GuardRequests::clientKey('203.0.113.7'))->toBe('203.0.113.7');

    config(['site.untrusted_per_minute' => 2]);
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:aa:bb::1'])->getJson('/api/v1/health')->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:aa:bb::2'])->getJson('/api/v1/health')->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:aa:bb::3'])->getJson('/api/v1/health')->assertStatus(429);
});

it('F3: /health checks the CMS database at most once every 30 seconds', function () {
    config(['cache.default' => 'array']);
    $queries = 0;
    DB::connection('cms')->listen(function () use (&$queries) {
        $queries++;
    });

    foreach (range(1, 5) as $i) {
        $this->getJson('/api/v1/health')->assertOk();
    }

    expect($queries)->toBe(1);
});

it('F3: expired rate-limit files are pruned', function () {
    $dir = storage_path('framework/testing/cache-'.uniqid());
    config(['cache.stores.file.path' => $dir]);
    File::ensureDirectoryExists("{$dir}/ab/cd");
    File::put("{$dir}/ab/cd/expired", (string) (time() - 10).'i:1;');
    File::put("{$dir}/ab/cd/live", (string) (time() + 600).'i:1;');

    $this->artisan('site:prune-cache')->expectsOutput('Pruned 1 expired cache files.')->assertSuccessful();

    expect(File::exists("{$dir}/ab/cd/expired"))->toBeFalse()->and(File::exists("{$dir}/ab/cd/live"))->toBeTrue();
});

it('F3: write methods, OPTIONS and paths outside the API all count against the limit', function () {
    config(['site.untrusted_per_minute' => 3]);

    $this->json('POST', '/api/v1/health')->assertStatus(405)->assertHeader('Allow', 'GET, HEAD');
    $this->call('OPTIONS', '/api/v1/health')->assertStatus(405);
    $this->getJson('/')->assertNotFound();
    $limited = $this->getJson('/api/v1/health');

    $limited->assertStatus(429)->assertJson(['code' => 'RATE_LIMITED']);
    expect((int) $limited->headers->get('Retry-After'))->toBeGreaterThan(0);
});

// ---------------------------------------------------------------- F4: debug never on in production

it('F4: APP_DEBUG=true is ignored when APP_ENV=production', function () {
    $config = static function (string $env, string $debug): bool {
        putenv("APP_ENV={$env}");
        putenv("APP_DEBUG={$debug}");
        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = $env;
        $_ENV['APP_DEBUG'] = $_SERVER['APP_DEBUG'] = $debug;
        $value = (require base_path('config/app.php'))['debug'];
        putenv('APP_ENV=testing');
        putenv('APP_DEBUG');
        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
        unset($_ENV['APP_DEBUG'], $_SERVER['APP_DEBUG']);

        return $value;
    };

    expect($config('production', 'true'))->toBeFalse()
        ->and($config('local', 'true'))->toBeTrue();
});

it('F4: errors never show traces, paths, SQL or versions', function () {
    config(['app.debug' => false]);
    config(['database.connections.cms.database' => '/nonexistent/dir/db.sqlite']);
    DB::purge('cms');

    $response = asBuild($this)->getJson('/api/v1/content');

    $response->assertStatus(500)->assertExactJson(['message' => 'Server error.', 'code' => 'SERVER_ERROR']);
    expect($response->getContent())->not->toContain('nonexistent')->not->toContain('SQLSTATE')->not->toContain('.php');
});

it('F4: the Apache config files that protect a misdeployed project are present', function () {
    expect(File::get(base_path('.htaccess')))->toContain('Require all denied')->toContain('"public/$1"')
        ->and(File::get(base_path('public/.htaccess')))->toContain('Require all denied')->not->toContain('R=301')
        ->and(File::get(base_path('storage/.htaccess')))->toContain('Require all denied')
        ->and(File::get(base_path('content/.htaccess')))->toContain('Require all denied');
    // Behaviour on real Apache: tests/apache/check.sh (both layouts).
});

// ---------------------------------------------------------------- F6: bounded work per request

it('F6: lists are paged (200 per page) and a page loads only its own items', function () {
    $now = Carbon::parse('2026-12-01 09:00:00', 'UTC');
    Carbon::setTestNow($now);
    foreach (range(1, 205) as $i) {
        cmsContent(sprintf('c_%03d', $i), $now, ['publish_at' => ts($now->copy()->subMinutes($i))]);
    }

    $first = asBuild($this)->getJson('/api/v1/content')->assertOk();
    expect($first->json('items'))->toHaveCount(200)
        ->and($first->json())->toMatchArray(['page' => 1, 'perPage' => 200, 'total' => 205, 'pages' => 2]);

    $bodies = 0;
    DB::connection('cms')->listen(function ($q) use (&$bodies) {
        $bodies += (int) str_contains($q->sql, 'body_json');
    });
    $second = $this->getJson('/api/v1/content?page=2')->assertOk();
    expect($second->json('items'))->toHaveCount(5)->and($bodies)->toBe(0); // lists never load bodies

    $this->getJson('/api/v1/content?page=3')->assertStatus(422)->assertJson(['errors' => ['page' => 'range']]);
    Carbon::setTestNow();
});

it('F6: a detail page loads one body, not the whole archive', function () {
    $now = Carbon::parse('2026-12-01 09:00:00', 'UTC');
    Carbon::setTestNow($now);
    foreach (range(1, 30) as $i) {
        cmsContent(sprintf('c_%03d', $i), $now);
    }

    DB::connection('cms')->enableQueryLog();
    asBuild($this)->getJson('/api/v1/content/c-015')->assertOk();
    $withBody = collect(DB::connection('cms')->getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'body_json'));

    // Two body queries (Arabic + approved translations), each for this one item only.
    expect($withBody)->toHaveCount(2)
        ->and($withBody->every(fn ($q) => in_array('c_015', $q['bindings'], true) && ! in_array('c_014', $q['bindings'], true)))->toBeTrue();
    Carbon::setTestNow();
});

// ---------------------------------------------------------------- F7: parameters

it('F7: array, junk and unknown query parameters are a 422, never a 500', function (string $query, string $field) {
    asBuild($this)->getJson("/api/v1/content?{$query}")->assertStatus(422)
        ->assertJson(['code' => 'VALIDATION'])->assertJsonStructure(['errors' => [$field]]);
})->with([
    'array type' => ['type[]=news', 'type'],
    'array page' => ['page[]=1', 'page'],
    'text page' => ['page=abc', 'page'],
    'zero page' => ['page=0', 'page'],
    'huge page' => ['page=99999999999', 'page'],
    'unknown param' => ['limit=100000', 'limit'],
]);

it('F7: slugs and page keys only match their pattern (no traversal, no injection)', function (string $path) {
    asBuild($this)->getJson("/api/v1/{$path}")->assertNotFound();
})->with([
    "content/x'%20or%201=1",
    'content/..%2F..%2F.env',
    'content/UPPER',
    'pages/..%2Fsettings',
    'pages/%2e%2e',
]);

// ---------------------------------------------------------------- F8: rebuild watcher

it('F8: the watcher lock expires after 10 minutes, not 24 hours', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($e) => str_contains($e->command, 'site:watch-changes'));

    expect($event->withoutOverlapping)->toBeTrue()->and($event->expiresAt)->toBe(10);
});

it('F8: edits to private media never trigger a rebuild', function () {
    $now = Carbon::parse('2026-12-01 09:00:00', 'UTC');
    cms()->table('media_assets')->insert(['id' => 'm_priv', 'uuid' => 'u', 'kind' => 'video', 'disk' => 'x', 'original_filename' => 'x',
        'size_label' => 'x', 'visibility' => 'private', 'uploaded_at' => ts($now)]);
    cms()->table('media_videos')->insert(['media_id' => 'm_priv', 'source_url' => 'x', 'transcript_ar' => '', 'transcript_en' => '',
        'transcript_ku' => '', 'transcript_syr' => '', 'updated_at' => ts($now)]);
    $before = app(ChangeFingerprint::class)->compute($now);

    cms()->table('media_videos')->where('media_id', 'm_priv')->update(['updated_at' => ts($now->copy()->addMinute())]);
    cms()->table('media_captions')->insert(['media_id' => 'm_priv', 'lang' => 'ar', 'vtt_content' => 'WEBVTT', 'updated_at' => ts($now)]);

    expect(app(ChangeFingerprint::class)->compute($now))->toBe($before);
});

// ---------------------------------------------------------------- F9: HTTP headers

it('F9: security headers on every answer, errors included, and no version headers', function (string $method, string $path, int $status) {
    config(['site.untrusted_per_minute' => 100]);
    $response = $this->call($method, $path);

    expect($response->status())->toBe($status);
    foreach ([
        'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
        'Strict-Transport-Security' => 'max-age=31536000',
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Cache-Control' => 'no-store, private',
    ] as $header => $value) {
        expect($response->headers->get($header))->toBe($value);
    }
    expect($response->headers->has('X-Powered-By'))->toBeFalse()
        ->and($response->headers->has('Access-Control-Allow-Origin'))->toBeFalse();
})->with([
    'health' => ['GET', '/api/v1/health', 200],
    '401' => ['GET', '/api/v1/site', 401],
    '405' => ['DELETE', '/api/v1/site', 405],
    'outside the API' => ['GET', '/', 404],
]);

// ---------------------------------------------------------------- F10: token strength

it('F10: a long but low-variety token is ignored (fails closed)', function (string $weak) {
    config(['site.build_token' => $weak]);

    $this->withHeaders(['X-Build-Token' => $weak])->getJson('/api/v1/site')->assertStatus(401);
})->with([
    'one character' => [str_repeat('a', 64)],
    'two characters' => [str_repeat('ab', 32)],
    'seven characters' => [str_repeat('abcdefg', 8)],
]);
