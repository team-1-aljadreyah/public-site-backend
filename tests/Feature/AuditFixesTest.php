<?php

declare(strict_types=1);

/*
| Fixes from the 2026-12-06 security audit (docs/security-review.md, "Audit 2026-12-06").
| The form fixes are tested in FormsTest.php.
*/

use App\Modules\Cms\CmsFeatures;
use App\Modules\Cms\CmsServer;
use App\Modules\Deploy\DeployState;
use App\Modules\Deploy\RebuildWatcher as W;
use App\Modules\PublicApi\CmsExtrasRepository;
use App\Modules\PublicApi\SeoFilesBuilder;
use App\Modules\PublicApi\Support\Html;
use App\Modules\PublicApi\Support\Safe;
use App\Modules\PublicApi\Support\Text;
use App\Support\Exceptions\ApiException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CmsSchema;

const AUDIT_HOOK = 'https://api.cloudflare.com/client/v4/pages/webhooks/deploy_hooks/audit-test-token';

beforeEach(function () {
    config(['site.media_base_url' => 'https://media.example.gov.iq']); // pictures: the public media host only
    $this->now = Carbon::parse('2026-12-06 09:00:00', 'UTC');
    Carbon::setTestNow($this->now);
});

afterEach(fn () => Carbon::setTestNow());

function build($test)
{
    config(['site.build_token' => TEST_BUILD_TOKEN]);

    return $test->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN]);
}

/** Runs a config file with some environment variables set (null = unset), then restores them. */
function configWithEnv(string $file, array $env): array
{
    $old = [];
    foreach ($env as $name => $value) {
        $old[$name] = getenv($name);
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        } else {
            putenv("{$name}={$value}");
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
    }
    try {
        return require base_path("config/{$file}.php");
    } finally {
        foreach ($old as $name => $value) {
            if ($value === false) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            } else {
                putenv("{$name}={$value}");
                $_ENV[$name] = $_SERVER[$name] = $value;
            }
        }
    }
}

// ---------------------------------------------------------------- 1. announcement dates

it('never fails on a bad date: Text::iso and Text::date return null', function (?string $value) {
    expect(Text::iso($value))->toBeNull()
        ->and(Text::date($value))->toBeNull();
})->with([
    'free text' => ['soon'],
    'trailing garbage' => ['2026-01-01 garbage'],
    'no such day' => ['2026-02-30'],
    'no such month' => ['2026-13-01 10:00:00'],
    'bad hour' => ['2026-01-01 25:00:00'],
    'relative words' => ['next monday'],
    'empty' => [''],
    'null' => [null],
]);

it('still reads good CMS dates', function () {
    expect(Text::iso('2026-12-08 09:00:00'))->toBe('2026-12-08T09:00:00Z')
        ->and(Text::iso('2026-12-08T09:00:00Z'))->toBe('2026-12-08T09:00:00Z')
        ->and(Text::iso('2026-12-08'))->toBe('2026-12-08T00:00:00Z')
        ->and(Text::date('2026-12-08'))->toBe('2026-12-08');
});

it('serves announcements, the content list and the sitemap when an editor typed a bad "until" date', function (string $until) {
    cmsContent('c_bad_until', $this->now, ['type' => 'announcement', 'fields_json' => json_encode(['level' => 'urgent', 'until' => $until])]);

    $fields = build($this)->getJson('/api/v1/public/announcements')->assertOk()->json('items.0.fields')
        ?? build($this)->getJson('/api/v1/public/announcements')->json('announcements.0.fields');
    expect($fields['until'] ?? null)->toBeNull();
    build($this)->getJson('/api/v1/public/content')->assertOk();
    build($this)->get('/api/v1/public/sitemap.xml')->assertOk();
})->with(['2026-01-01 garbage', '2026-02-30', 'tomorrow-ish', '2026-02-30T10:00:00Z']);

// ---------------------------------------------------------------- deferred: CmsFeatures fails closed

it('fails closed when the CMS schema can\'t be checked: 503, never "feature off"', function () {
    config(['database.connections.cms.database' => '/nonexistent/dir/cms.sqlite']);
    DB::purge('cms');

    expect(fn () => (new CmsFeatures)->noindex())->toThrow(ApiException::class);
    try {
        (new CmsFeatures)->noindex();
    } catch (ApiException $e) {
        expect($e->status)->toBe(503)->and($e->errorCode)->toBe('CMS_UNAVAILABLE');
    }
});

it('does not publish a sitemap when the schema check fails (the last good one stays)', function () {
    // The schema check is the first thing the sitemap asks the CMS; it fails (the database is gone).
    config(['database.connections.cms.database' => '/nonexistent/dir/cms.sqlite']);
    DB::purge('cms');
    app()->forgetScopedInstances();

    $res = build($this)->get('/api/v1/public/sitemap.xml');

    $res->assertStatus(503)->assertJson(['code' => 'CMS_UNAVAILABLE']);
    expect($res->getContent())->not->toContain('<urlset')->not->toContain('nonexistent');
});

// ---------------------------------------------------------------- hardening: deploy state

it('saves the deploy state atomically: no temp files left, valid JSON every time', function () {
    Storage::fake('local');
    $state = new DeployState;
    $state->built = 'abc';
    $state->save();
    $state->built = 'def';
    $state->save();

    $dir = dirname(Storage::disk('local')->path('deploy-state.json'));
    expect(json_decode((string) file_get_contents(Storage::disk('local')->path('deploy-state.json')), true)['built'])->toBe('def')
        ->and(glob($dir.'/.deploy-state.json.*.tmp'))->toBe([]);
});

it('rebuilds when the deploy state file is corrupt, instead of treating it as a first run', function () {
    Storage::fake('local');
    config(['site.deploy.hook_url' => AUDIT_HOOK]);
    Http::fake([AUDIT_HOOK => Http::response(['success' => true])]);
    cmsContent('c_one', $this->now);
    Storage::disk('local')->put('deploy-state.json', '{"built": 42}');

    expect(app(W::class)->tick($this->now))->toBe(W::SENT)
        ->and(DeployState::load()->corrupt)->toBeFalse();
    Http::assertSentCount(1);
});

it('caps deploy-hook calls per day; the change waits, and an operator\'s --force still works', function () {
    Storage::fake('local');
    config(['site.deploy.hook_url' => AUDIT_HOOK, 'site.deploy.max_per_day' => 2]);
    Http::fake([AUDIT_HOOK => Http::response(['success' => true])]);
    cmsContent('c_one', $this->now);
    $watcher = app(W::class);
    $watcher->tick($this->now); // initialised

    $statuses = [];
    foreach (range(1, 3) as $i) {
        cms()->table('content_items')->where('id', 'c_one')->update(['updated_at' => "2026-12-06 0{$i}:00:00"]);
        $statuses[] = $watcher->tick($this->now->copy()->addMinutes($i * 10));
        $statuses[] = $watcher->tick($this->now->copy()->addMinutes($i * 10 + 2));
    }

    expect($statuses)->toBe([W::WAITING, W::SENT, W::WAITING, W::SENT, W::WAITING, W::CAPPED])
        ->and($watcher->tick($this->now->copy()->addMinutes(40), true))->toBe(W::SENT)
        // Next UTC day: the waiting change goes out by itself.
        ->and($watcher->tick($this->now->copy()->addDay()))->toBe(W::IDLE);
    Http::assertSentCount(3);
});

// ---------------------------------------------------------------- hardening: safe defaults

it('uses safe defaults when .env leaves them out', function () {
    $missing = ['CACHE_STORE' => null, 'LOG_LEVEL' => null, 'APP_DEBUG' => 'true'];

    expect(configWithEnv('cache', $missing)['default'])->toBe('file')
        ->and(configWithEnv('logging', $missing)['channels']['daily']['level'])->toBe('warning')
        ->and(configWithEnv('logging', $missing)['channels']['single']['level'])->toBe('warning');
    foreach (['production', 'staging', 'testing', 'Production', ''] as $env) {
        expect(configWithEnv('app', [...$missing, 'APP_ENV' => $env])['debug'])->toBeFalse();
    }
    expect(configWithEnv('app', [...$missing, 'APP_ENV' => null])['debug'])->toBeFalse()
        ->and(configWithEnv('app', ['APP_ENV' => 'local', 'APP_DEBUG' => 'true'])['debug'])->toBeTrue()
        ->and(configWithEnv('app', ['APP_ENV' => 'local', 'APP_DEBUG' => null])['debug'])->toBeFalse();
});

it('pins every CI action to a full commit SHA', function () {
    preg_match_all('/^\s*-?\s*uses:\s*(\S+)/m', (string) file_get_contents(base_path('.github/workflows/ci.yml')), $m);

    expect($m[1])->not->toBeEmpty();
    foreach ($m[1] as $action) {
        expect($action)->toMatch('/^[\w.-]+\/[\w.-]+@[0-9a-f]{40}$/');
    }
});

// ---------------------------------------------------------------- hardening: sitemap input

it('leaves committees without a valid slug out of the list and the sitemap', function (string $slug) {
    cms()->table('committees')->insert(['id' => 'com_bad', 'published_at' => ts($this->now), 'updated_at' => ts($this->now)]);
    $vid = cms()->table('committee_versions')->insertGetId(['committee_id' => 'com_bad', 'version_type' => 'live', 'slug' => $slug,
        'status' => 'active', 'formed_date' => '2025-05-01', 'art' => 'meeting', 'created_at' => ts($this->now), 'updated_at' => ts($this->now)]);
    cms()->table('committee_translations')->insert(['version_id' => $vid, 'lang' => 'ar', 'name' => 'لجنة', 'task' => 'مهمة']);

    expect(build($this)->getJson('/api/v1/public/committees')->assertOk()->json('committees'))->toBe([]);
    $xml = build($this)->get('/api/v1/public/sitemap.xml')->assertOk()->getContent();
    expect($xml)->not->toContain('/committees/');
})->with(['spaces' => ['bad slug'], 'markup' => ['x"><script>'], 'path' => ['../admin'], 'too long' => [str_repeat('a', 101)], 'upper case' => ['Committee']]);

it('strips XML-invalid control characters from sitemap text', function () {
    $text = "Title\x01with\x0Bcontrol\x1Fchars\u{FFFE}";
    expect(SeoFilesBuilder::xmlText($text))->toBe('Titlewithcontrolchars')
        ->and(SeoFilesBuilder::xmlText("ok\ttab\nnewline"))->toBe("ok\ttab\nnewline")
        ->and(SeoFilesBuilder::xmlText("bad utf8 \xC3("))->toBe('bad utf8 ?(');

    cmsContent('c_ctrl', $this->now);
    cms()->table('content_translations')->where('content_id', 'c_ctrl')->update(['title' => "عنوان\x01\x0B", 'seo_slug' => 'ctrl-item']);
    $xml = build($this)->get('/api/v1/public/sitemap.xml')->assertOk()->getContent();

    expect((new DOMDocument)->loadXML($xml))->toBeTrue()
        ->and($xml)->not->toMatch('/[\x00-\x08\x0B\x0C\x0E-\x1F]/');
});

// ---------------------------------------------------------------- hardening: settings

it('lists only active categories (and their active children) and only tags on public items', function () {
    cms()->table('categories')->insert([
        ['id' => 'cat_off', 'parent_id' => null, 'sort_order' => 1, 'active' => false],
        ['id' => 'cat_on', 'parent_id' => null, 'sort_order' => 2, 'active' => true],
        ['id' => 'cat_child_of_off', 'parent_id' => 'cat_off', 'sort_order' => 3, 'active' => true],
        ['id' => 'cat_child_on', 'parent_id' => 'cat_on', 'sort_order' => 4, 'active' => true],
    ]);
    cmsContent('c_pub', $this->now);
    cmsContent('c_expired', $this->now, ['expire_at' => ts($this->now->copy()->subHour())]);
    foreach (['t_used' => 'c_pub', 't_expired_only' => 'c_expired', 't_unused' => null] as $tag => $item) {
        cms()->table('tag_translations')->insert(['tag_id' => $tag, 'lang' => 'ar', 'name' => $tag, 'slug' => $tag]);
        if ($item !== null) {
            cms()->table('content_tags')->insert(['content_id' => $item, 'tag_id' => $tag]);
        }
    }

    $settings = build($this)->getJson('/api/v1/public/settings')->assertOk()->json();

    expect(array_column($settings['categories'], 'id'))->toBe(['cat_news', 'cat_on', 'cat_child_on'])
        ->and(array_unique(array_column($settings['categories'], 'active')))->toBe([true])
        ->and(array_column($settings['tags'], 'id'))->toBe(['t_used']);
});

// ---------------------------------------------------------------- body HTML (frontend audit)

/** A strict reading of the HTML, like the site's own check: every tag must parse as tag + name="value" pairs. */
function strictTags(string $html): array
{
    $tags = [];
    $rest = preg_replace_callback('#<(/?)([a-z0-9]+)((?:\s[a-z]+="[^"<>]*")*)\s*/?>#', function (array $m) use (&$tags) {
        preg_match_all('#\s([a-z]+)="([^"]*)"#', $m[3], $attrs, PREG_SET_ORDER);
        $tags[] = ['tag' => $m[2], 'attrs' => array_column($attrs, 2, 1), 'raw' => $m[0]];

        return '';
    }, $html);
    expect($rest)->not->toContain('<')->not->toContain('>'); // nothing tag-like left over

    return $tags;
}

it('writes body HTML that a strict check always agrees with: quoted, escaped, no invisible characters inside tags', function (string $alt, string $text) {
    $doc = ['type' => 'doc', 'content' => [
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text, 'marks' => [['type' => 'link', 'attrs' => ['href' => "https://example.gov.iq/a\u{00A0}b"]]]]]],
        ['type' => 'image', 'attrs' => ['src' => 'https://media.example.gov.iq/public/a.png', 'alt' => $alt]],
    ]];

    $html = Html::fromDoc($doc);
    $tags = strictTags($html);

    foreach ($tags as $t) {
        expect(array_keys($t['attrs']))->each->toBeIn(Html::ATTRIBUTES[$t['tag']] ?? [])
            ->and(in_array($t['tag'], Html::TAGS, true))->toBeTrue();
        foreach (Safe::INVISIBLE as $ch) {
            expect($t['raw'])->not->toContain($ch);
        }
    }
    // A real HTML parser finds no event handler (or any attribute outside the allowlist) either.
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="UTF-8"><body>'.$html.'</body>');
    foreach ((new DOMXPath($dom))->query('//body//*') as $el) {
        foreach ($el->attributes as $a) {
            expect($a->name)->toBeIn(Html::ATTRIBUTES[$el->nodeName] ?? [])->not->toStartWith('on');
        }
    }
})->with([
    'the audit\'s example' => ['x onerror=alert(1) ', '<img src="https://media.example.gov.iq/public/a.png" alt= "x onerror=alert(1) ">'],
    'quote breakout' => ['x" onerror="alert(1)', 'a" onclick="x'],
    'tag breakout' => ['">"<img src=x onerror=alert(1)>', '</p><script>alert(1)</script>'],
    'no-break space' => ["x\u{00A0}onerror=alert(1)", "<img\u{00A0}src=x\u{00A0}onerror=alert(1)>"],
    'vertical tab' => ["x\u{000B}onerror=alert(1)", "<img\u{000B}onerror=alert(1)>"],
    'byte-order mark' => ["x\u{FEFF}onerror=alert(1)", "<img\u{FEFF}onerror=alert(1)>"],
    'line separator' => ["x\u{2028}onerror=alert(1)", "<img\u{2028}onerror=alert(1)>"],
    'single quotes' => ["x' onerror='alert(1)", "' onmouseover='x"],
]);

it('also agrees with the site\'s own checkedBody regex (src/shared/api/map.ts)', function () {
    $doc = ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['src' => 'https://media.example.gov.iq/public/a.png', 'alt' => '">" src=x onerror=alert(1) x="']]]];
    $html = Html::fromDoc($doc);

    // The site's tag regex stops at the first ">": with every ">" in values escaped, it sees whole tags.
    preg_match_all('/<\/?([a-zA-Z0-9]+)([^>]*)>/', $html, $m);
    expect(implode('', $m[0]))->toBe($html)
        ->and($html)->toBe('<img src="https://media.example.gov.iq/public/a.png" alt="&quot;&gt;&quot; src=x onerror=alert(1) x=&quot;" loading="lazy" decoding="async">');
});

// ---------------------------------------------------------------- redirects (frontend audit)

it('keeps only plain, safe redirects', function (string $from, string $to, bool $kept) {
    expect(CmsExtrasRepository::redirectFrom($from) !== null && CmsExtrasRepository::redirectTo($to) !== null)->toBe($kept);
})->with([
    'old path to a page' => ['/old-page', '/ar/news/some-item', true],
    'with language' => ['/en/old-page', '/en/about', true],
    'to the site itself (https)' => ['/old', 'https://mp.ama8.uk/ar/about', true],
    'target with query' => ['/old', '/ar/search?q=water', true],
    'protocol-relative target' => ['/old', '//evil.example', false],
    'backslash target' => ['/old', '/\\evil.example', false],
    'encoded backslash target' => ['/old', '/%5Cevil.example', false],
    'encoded slashes target' => ['/old', '/%2F%2Fevil.example', false],
    'http target' => ['/old', 'http://mp.ama8.uk/ar', false],
    'off-site target' => ['/old', 'https://evil.example/x', false],
    'look-alike host' => ['/old', 'https://mp.ama8.uk.evil.example/x', false],
    'userinfo' => ['/old', 'https://mp.ama8.uk@evil.example/x', false],
    'wildcard from' => ['/old/*', '/ar/news', false],
    'wildcard to' => ['/old', '/ar/:splat', false],
    'placeholder from' => ['/news/:slug', '/ar/news/x', false],
    'placeholder in https target' => ['/old', 'https://mp.ama8.uk/:name', false],
    'from with query' => ['/old?x=1', '/ar', false],
    'shadows petitions' => ['/ar/petitions', '/ar/news', false],
    'shadows contact' => ['/contact', '/ar', false],
    'shadows contact (case)' => ['/AR/Contact', '/ar', false],
    'shadows a section' => ['/en/news/x', '/ar', false],
    'shadows an info page' => ['/faq', '/ar', false],
    'home page' => ['/', '/ar/news', false],
    'language root' => ['/ar', '/en', false],
    'api' => ['/api/v1/public/settings', '/ar', false],
    'dot-dot' => ['/a/../ar/petitions', '/ar', false],
    'encoded dot-dot' => ['/a/%2e%2e/contact', '/ar', false],
]);

it('drops unsafe redirects from /public/settings, and a redirect to itself', function () {
    if (cmsV1()) {
        $this->markTestSkipped('Redirects come from the CMS since v2.');
    }
    cms()->table('seo_redirects')->insert([
        ['id' => 'r1', 'from_path' => '/old-page', 'to_path' => '/ar/about', 'code' => 301],
        ['id' => 'r2', 'from_path' => '/ar/petitions', 'to_path' => '/ar/news', 'code' => 301],
        ['id' => 'r3', 'from_path' => '/x/*', 'to_path' => '/ar', 'code' => 302],
        ['id' => 'r4', 'from_path' => '/loop', 'to_path' => '/loop', 'code' => 301],
        ['id' => 'r5', 'from_path' => '/away', 'to_path' => 'https://evil.example', 'code' => 302],
    ]);

    expect(build($this)->getJson('/api/v1/public/settings')->assertOk()->json('redirects'))
        ->toBe([['from' => '/old-page', 'to' => '/ar/about', 'status' => 301]]);
});

it('allows off-site redirect hosts only from SITE_REDIRECT_HOSTS', function () {
    expect(CmsExtrasRepository::redirectTo('https://www.example.gov.iq/x'))->toBeNull();
    config(['site.redirect_hosts' => 'www.example.gov.iq']);
    expect(CmsExtrasRepository::redirectTo('https://www.example.gov.iq/x'))->toBe('https://www.example.gov.iq/x');
});

// ---------------------------------------------------------------- slugs

it('accepts only slugs matching ^[a-z0-9-]{1,100}$ (no leading, trailing or double hyphens)', function (string $slug, bool $ok) {
    expect(Safe::slug($slug) !== null)->toBe($ok)
        ->and($ok ? preg_match('/^[a-z0-9-]{1,100}$/', $slug) : 1)->toBe(1);
})->with([
    ['news-item-1', true], [str_repeat('a', 100), true], [str_repeat('a', 101), false], ['', false],
    ['News', false], ['-x', false], ['x-', false], ['a--b', false], ['a_b', false], ['a/b', false], ['خبر', false],
]);

it('never serves a content slug longer than 100 characters', function () {
    cmsContent(str_repeat('c', 140), $this->now);
    cms()->table('content_translations')->where('content_id', str_repeat('c', 140))->update(['seo_slug' => str_repeat('long-', 30).'x']);

    foreach (build($this)->getJson('/api/v1/public/content')->assertOk()->json('items') as $item) {
        expect($item['slug'])->toMatch('/^[a-z0-9-]{1,100}$/');
    }
});

// ---------------------------------------------------------------- no 3xx

it('never answers with a redirect', function (string $path) {
    $res = $this->get($path);
    expect($res->status())->not->toBeBetween(300, 399);
    $res = build($this)->get($path);
    expect($res->status())->not->toBeBetween(300, 399);
})->with(['/api/v1/public/content/', '/api/v1//public/settings', '//evil.example/', '/api/v1/public/content/x/', '/api', '/api/v1/', '/']);

it('turns any redirect the app would make into 404 (no Location header)', function () {
    Route::get('/api/v1/test-redirect', fn () => redirect()->away('https://evil.example'));

    $res = $this->get('/api/v1/test-redirect');

    $res->assertStatus(404)->assertJson(['code' => 'NOT_FOUND'])->assertHeaderMissing('Location');
});

// ---------------------------------------------------------------- MySQL 8.0+ only (decision 2026-12-06)

function fakeServer(?string $version, bool $throws = false): void
{
    app()->instance(CmsServer::class, new class($version, $throws) extends CmsServer
    {
        public function __construct(private readonly ?string $v, private readonly bool $throws) {}

        public function version(): ?string
        {
            if ($this->throws) {
                throw new RuntimeException('no version');
            }

            return $this->v;
        }
    });
}

it('knows which servers are supported: MySQL 8.0 or newer only', function (string $version, bool $ok) {
    expect(CmsServer::supported($version))->toBe($ok);
})->with([
    ['8.0.46', true], ['8.4.3', true], ['9.1.0', true], ['8.0.36-0ubuntu0.22.04.1', true],
    ['10.11.20-MariaDB', false], ['10.11.20-MariaDB-ubu2204', false], ['11.4.2-MariaDB-log', false],
    ['5.7.44', false], ['5.5.5-10.11.6-MariaDB', false], ['', false],
]);

it('fails site:check-cms-schema with a clear message naming the server when it isn\'t MySQL 8.0+', function (string $version) {
    fakeServer($version);

    $this->artisan('site:check-cms-schema')
        ->expectsOutputToContain("The CMS database server is \"{$version}\", but this app needs MySQL 8.0 or newer")
        ->assertFailed();
})->with(['10.11.20-MariaDB', '5.7.44']);

it('names MariaDB in the message', function () {
    fakeServer('10.11.20-MariaDB');

    expect(app(CmsServer::class)->problem())->toContain('(MariaDB is not supported)');
});

it('passes the engine check on MySQL 8 and says which version it found', function () {
    fakeServer('8.0.46');

    $this->artisan('site:check-cms-schema')->expectsOutputToContain('CMS database server: MySQL 8.0.46.')->assertSuccessful();
});

it('keeps the running API working on another server, and logs one warning naming it', function () {
    fakeServer('10.11.20-MariaDB');
    Cache::forget(CmsServer::CACHE_KEY);
    Log::spy();
    // A fresh connection (as on every real request): ConnectionEstablished fires and the check runs.
    DB::purge('cms');
    CmsSchema::create();

    build($this)->getJson('/api/v1/public/content')->assertOk();
    build($this)->getJson('/api/v1/public/menus')->assertOk();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => str_contains($message, '"10.11.20-MariaDB"') && str_contains($message, 'MySQL 8.0 or newer'))
        ->once();
});

it('never takes the API down when the engine check itself fails', function () {
    fakeServer(null, throws: true);
    Cache::forget(CmsServer::CACHE_KEY);

    app(CmsServer::class)->warnIfUnsupported();
    build($this)->getJson('/api/v1/public/content')->assertOk();
});
