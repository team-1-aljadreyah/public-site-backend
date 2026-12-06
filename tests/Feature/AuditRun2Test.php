<?php

declare(strict_types=1);

/*
| Fixes from the second security audit (run 2, 2026-12-06): docs/security-review.md, "Audit run 2".
*/

use App\Console\Commands\WatchChangesCommand;
use App\Http\Middleware\GuardRequests;
use App\Modules\Cms\CmsTables;
use App\Modules\Deploy\ChangeFingerprint;
use App\Modules\Deploy\DeployHook;
use App\Modules\Deploy\DeployState;
use App\Modules\Deploy\RebuildWatcher as W;
use App\Modules\Forms\FormRules;
use App\Modules\PublicApi\CmsExtrasRepository;
use App\Modules\PublicApi\Support\Html;
use App\Modules\PublicApi\Support\Safe;
use App\Modules\PublicApi\Support\Text;
use App\Modules\PublicApi\Support\VideoLink;
use App\Modules\PublicApi\Support\Vtt;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

const RUN2_HOOK = 'https://api.cloudflare.com/client/v4/pages/webhooks/deploy_hooks/run2-test-token';

beforeEach(function () {
    $this->now = Carbon::parse('2026-12-06 09:00:00', 'UTC');
    Carbon::setTestNow($this->now);
});

afterEach(fn () => Carbon::setTestNow());

function run2Token($test)
{
    config(['site.build_token' => TEST_BUILD_TOKEN]);

    return $test->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN]);
}

/** Starts a watcher with one settled, pending change (the next tick would call the hook). */
function run2Pending($test): W
{
    Storage::fake('local');
    config(['site.deploy.hook_url' => RUN2_HOOK, 'site.seo_build_path' => Storage::disk('local')->path('seo')]);
    cmsContent('c_one', $test->now);
    $watcher = app(W::class);
    $watcher->tick($test->now); // initialised
    cms()->table('content_items')->where('id', 'c_one')->update(['updated_at' => '2026-12-06 08:59:00']);
    expect($watcher->tick($test->now->copy()->addSeconds(1)))->toBe(W::WAITING);

    return $watcher;
}

// ---------------------------------------------------------------- NV-1: the cap is saved before the hook call

it('does not call the deploy hook when the state (cap and backoff) cannot be saved first', function () {
    Http::fake([RUN2_HOOK => Http::response(['success' => true])]);
    $watcher = run2Pending($this);
    $dir = dirname(Storage::disk('local')->path('deploy-state.json'));
    chmod($dir, 0555);

    try {
        $statuses = [];
        foreach ([62, 122, 182, 242] as $second) { // every cron tick for 4 minutes
            $statuses[] = $watcher->tick($this->now->copy()->addSeconds($second));
        }
    } finally {
        chmod($dir, 0755);
    }

    expect($statuses)->toBe([W::FAILED, W::FAILED, W::FAILED, W::FAILED]);
    Http::assertNothingSent();
})->skip(fn () => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root ignores directory permissions');

it('counts the call and sets the backoff on disk before the hook answers', function () {
    $watcher = run2Pending($this);
    Http::fake(function () {
        $saved = DeployState::load();
        expect($saved->sentToday)->toBe(1)
            ->and($saved->sentDay)->toBe('2026-12-06')
            ->and($saved->nextAttemptAt)->toBeGreaterThan(Carbon::now()->getTimestamp());

        return Http::response(['success' => true]);
    });

    expect($watcher->tick($this->now->copy()->addSeconds(62)))->toBe(W::SENT)
        ->and(DeployState::load()->nextAttemptAt)->toBeNull();
    Http::assertSentCount(1);
});

// ---------------------------------------------------------------- deploy state hardening

it('treats the daily cap as reached when a corrupt state file has no readable count', function (string $junk) {
    Storage::fake('local');
    config(['site.deploy.hook_url' => RUN2_HOOK, 'site.seo_build_path' => Storage::disk('local')->path('seo')]);
    Http::fake([RUN2_HOOK => Http::response(['success' => true])]);
    cmsContent('c_one', $this->now);
    Storage::disk('local')->put('deploy-state.json', $junk);
    $watcher = app(W::class);

    expect($watcher->tick($this->now))->toBe(W::CAPPED)
        ->and($watcher->tick($this->now->copy()->addMinutes(5)))->toBe(W::CAPPED);
    Http::assertNothingSent();

    // Next UTC day: the change that waited is built.
    $tomorrow = $this->now->copy()->addDay();
    expect($watcher->tick($tomorrow))->toBe(W::SENT)
        ->and($watcher->tick($tomorrow->copy()->addMinute()))->toBe(W::IDLE);
    Http::assertSentCount(1);
})->with([
    'half a file' => ['{"built": "abc", "pend'],
    'not an object' => ['"x"'],
    'bad count' => ['{"built": "abc", "sentDay": "2026-12-06", "sentToday": "many"}'],
    'negative count' => ['{"built": "abc", "sentDay": "2026-12-06", "sentToday": -5}'],
]);

it('keeps today\'s count when the rest of the file is corrupt or the pending change has the wrong shape', function (array $pending) {
    Storage::fake('local');
    config(['site.deploy.hook_url' => RUN2_HOOK, 'site.deploy.max_per_day' => 5, 'site.seo_build_path' => Storage::disk('local')->path('seo')]);
    Http::fake([RUN2_HOOK => Http::response(['success' => true])]);
    cmsContent('c_one', $this->now);
    Storage::disk('local')->put('deploy-state.json', json_encode(['built' => 'abc', 'pending' => $pending, 'sentDay' => '2026-12-06', 'sentToday' => 3]));

    // No undefined-key error on every tick: rebuilt once, counted on top of the 3 already sent.
    expect(app(W::class)->tick($this->now))->toBe(W::SENT)
        ->and(DeployState::load()->sentToday)->toBe(4);
})->with([
    'no fields' => [[]],
    'missing hash' => [['firstSeen' => 1, 'lastChange' => 2]],
    'string times' => [['hash' => 'h', 'firstSeen' => 'x', 'lastChange' => 2]],
]);

it('does not lose the change when a forced rebuild on a new server fails', function () {
    Storage::fake('local');
    config(['site.deploy.hook_url' => RUN2_HOOK, 'site.seo_build_path' => Storage::disk('local')->path('seo')]);
    cmsContent('c_one', $this->now);
    Http::fakeSequence(RUN2_HOOK)->push([], 500)->push(['success' => true]);
    $watcher = app(W::class);

    $statuses = [$watcher->tick($this->now, true)];
    foreach (range(1, 6) as $minute) {
        $statuses[] = $watcher->tick($this->now->copy()->addMinutes($minute));
    }

    expect($statuses[0])->toBe(W::FAILED)
        ->and($statuses)->toContain(W::SENT)
        ->and($statuses)->not->toContain(W::INITIALIZED);
    Http::assertSentCount(2);
});

it('clamps DEPLOY_TIMEOUT to 1-30 seconds', function (int $configured, int $used) {
    config(['site.deploy.timeout_seconds' => $configured]);

    expect(DeployHook::timeout())->toBe($used);
})->with([[0, 1], [-5, 1], [10, 10], [30, 30], [3600, 30]]);

it('runs one watcher at a time: a manual site:watch-changes waits for the cron one', function () {
    run2Pending($this);
    Http::fake([RUN2_HOOK => Http::response(['success' => true])]);
    Carbon::setTestNow($this->now->copy()->addSeconds(62));
    $lock = Cache::lock(WatchChangesCommand::LOCK, 600);
    expect($lock->get())->toBeTrue();

    $this->artisan('site:watch-changes')->expectsOutput('Rebuild watcher: already running')->assertSuccessful();
    Http::assertNothingSent();

    $lock->release();
    $this->artisan('site:watch-changes')->expectsOutput('Rebuild watcher: sent')->assertSuccessful();
    Http::assertSentCount(1);
})->skip(fn () => cmsBelowV3(), 'the SEO files need CMS schema v3');

it('writes the SEO files before calling the hook, and calls nothing if they fail', function () {
    run2Pending($this);
    $seo = Storage::disk('local')->path('seo/sitemap.xml');
    Http::fake(function () use ($seo) {
        expect(is_file($seo))->toBeTrue(); // already there when the build is asked for

        return Http::response(['success' => true]);
    });
    Carbon::setTestNow($this->now->copy()->addSeconds(62));
    $this->artisan('site:watch-changes')->expectsOutput('Rebuild watcher: sent');
    Http::assertSentCount(1);

    // Next change; the SEO files can't be written this time: no build, retried later.
    cms()->table('content_items')->where('id', 'c_one')->update(['updated_at' => '2026-12-06 09:05:00']);
    app(W::class)->tick($this->now->copy()->addMinutes(5));
    $failed = app(W::class)->tick($this->now->copy()->addMinutes(7), false, fn () => throw new RuntimeException('disk full'));
    expect($failed)->toBe(W::FAILED)
        ->and(DeployState::load()->lastError)->toBe('Preparing the build failed (RuntimeException).')
        ->and(DeployState::load()->sentToday)->toBe(1);
    Http::assertSentCount(1);
})->skip(fn () => cmsBelowV3(), 'the SEO files need CMS schema v3');

// ---------------------------------------------------------------- NV-2: the PDF check fails closed

/*
| Each file hides the name /JavaScript (a harmless marker here: no script, no target) in a stream
| that the earlier scanner skipped. The check must refuse all of them.
*/
function run2Pdf(string ...$objects): string
{
    return "%PDF-1.7\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n".implode("\n", $objects)."\n%%EOF\n";
}

const RUN2_MARKER = '<< /S /JavaScript >>';

/** Each byte minus the one before it (the PNG "Sub" and TIFF horizontal predictors). */
function run2Differences(string $row): string
{
    $out = '';
    for ($i = 0, $prev = 0; $i < strlen($row); $prev = ord($row[$i]), $i++) {
        $out .= chr((ord($row[$i]) - $prev + 256) % 256);
    }
    expect($out)->not->toContain('JavaScript');

    return $out;
}

it('refuses PDFs whose streams it cannot read for certain', function (string $pdf) {
    expect(FormRules::inertPdf($pdf))->toBeFalse();
})->with([
    'bare-CR stream framing' => [run2Pdf(pdfStream(3, '/Filter /FlateDecode', gzcompress(RUN2_MARKER), "\r"))],
    'bare-CR framing, no filter' => [run2Pdf(pdfStream(3, '', 'BT (x) Tj ET', "\r"))],
    'indirect /Filter' => [run2Pdf(pdfStream(3, '/Filter 9 0 R', gzcompress(RUN2_MARKER)), '9 0 obj /FlateDecode endobj')],
    'indirect /Filter in an array' => [run2Pdf(pdfStream(3, '/Filter [9 0 R]', gzcompress(RUN2_MARKER)), '9 0 obj /FlateDecode endobj')],
    'escaped indirect /Filter' => [run2Pdf(pdfStream(3, '/Fil#74er 9 0 R', gzcompress(RUN2_MARKER)))],
    '/Filter that is not a name' => [run2Pdf(pdfStream(3, '/Filter (FlateDecode)', gzcompress(RUN2_MARKER)))],
    'two /Filter keys' => [run2Pdf(pdfStream(3, '/Filter /DCTDecode /Filter /FlateDecode', gzcompress(RUN2_MARKER)))],
    '/Filter out of reach of its obj' => [run2Pdf(pdfStream(3, '/Filter /FlateDecode /Pad ('.str_repeat('x', 5000).')', gzcompress(RUN2_MARKER)))],
    'stream with no obj header' => [run2Pdf("<< /Length 12 /Filter /FlateDecode >>\nstream\n".gzcompress(RUN2_MARKER)."\nendstream")],
    // Differencing predictors: after inflating, the marker is not in the bytes, only in what a viewer rebuilds.
    'PNG predictor in /DecodeParms' => [run2Pdf(pdfStream(3, '/Filter /FlateDecode /DecodeParms << /Predictor 12 /Columns '.strlen(RUN2_MARKER).' >>', gzcompress("\x01".run2Differences(RUN2_MARKER))))],
    'TIFF predictor in short /DP' => [run2Pdf(pdfStream(3, '/Filter /Fl /DP << /Predictor 2 /Columns '.strlen(RUN2_MARKER).' >>', gzcompress(run2Differences(RUN2_MARKER))))],
    'data in an external file (/F)' => [run2Pdf(pdfStream(3, '/F (x.bin) /FFilter /FlateDecode /Filter /FlateDecode', gzcompress('BT ET')))],
    'truncated Flate data' => [run2Pdf(pdfStream(3, '/Filter /FlateDecode', substr(gzcompress(RUN2_MARKER.str_repeat(' ', 200)), 0, -6)))],
    'Flate data with bytes after its end' => [run2Pdf(pdfStream(3, '/Filter /FlateDecode', gzcompress('BT ET').gzcompress(RUN2_MARKER)))],
    'raw deflate, not zlib' => [run2Pdf(pdfStream(3, '/Filter /FlateDecode', gzdeflate(RUN2_MARKER)))],
    '/Length that misses endstream' => [run2Pdf(pdfStream(3, '/Length 5 /Filter /FlateDecode', gzcompress('BT ET').gzcompress(RUN2_MARKER)))],
    'stream bigger than the inflate budget' => [run2Pdf(pdfStream(3, '/Filter /FlateDecode', gzcompress(str_repeat("\0", 33 * 1024 * 1024), 9)))],
]);

it('still accepts ordinary PDFs: CRLF framing, an indirect /Length, pictures with parameters', function () {
    $text = gzcompress('BT /F1 12 Tf (Hello) Tj ET');
    $pdf = run2Pdf(
        pdfStream(3, '/Filter /FlateDecode', $text, "\r\n", "\r\n"),
        "4 0 obj << /Length 9 0 R /Filter [/FlateDecode] >>\nstream\n{$text}\nendstream endobj",
        '9 0 obj '.strlen($text).' endobj',
        pdfStream(5, '/Type /XObject /Subtype /Image /Filter /CCITTFaxDecode /DecodeParms << /K -1 /Columns 8 >>', "\x26\xA0"),
        pdfStream(6, '', 'BT (Plain text) Tj ET'),
    );

    expect(FormRules::inertPdf($pdf))->toBeTrue();
});

// ---------------------------------------------------------------- NV-3: IPv4 inside IPv6, and trusted proxies

it('keys IPv6 forms that only carry an IPv4 address by that IPv4', function (string $ip, string $key) {
    expect(GuardRequests::clientKey($ip))->toBe($key);
})->with([
    'IPv4-mapped' => ['::ffff:203.0.113.9', '203.0.113.9'],
    'IPv4-mapped, hex' => ['::ffff:cb00:7109', '203.0.113.9'],
    'IPv4-compatible' => ['::203.0.113.9', '203.0.113.9'],
    // Teredo: server 65.54.227.120, client 192.0.2.45 stored inverted (3fff:fdd2).
    'Teredo' => ['2001:0:4136:e378:8000:63bf:3fff:fdd2', '192.0.2.45'],
    'plain IPv4' => ['203.0.113.9', '203.0.113.9'],
    'normal IPv6 keeps its /64' => ['2001:db8:1:2:3:4:5:6', '20010db800010002::/64'],
    'loopback is not an IPv4' => ['::1', '0000000000000000::/64'],
]);

it('gives two IPv4 visitors in mapped form separate limits', function () {
    config(['site.untrusted_per_minute' => 2]);
    $as = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->getJson('/api/v1/health');

    $as('::ffff:198.51.100.1');
    $as('::ffff:198.51.100.1');
    $as('::ffff:198.51.100.1')->assertStatus(429);

    $as('::ffff:198.51.100.2')->assertOk(); // a different visitor is not locked out
});

it('trusts no proxy by default, not even loopback: X-Forwarded-For can\'t pick the client key', function () {
    $proxies = configWithEnvRun2('trustedproxy', ['TRUSTED_PROXIES' => null]);
    expect($proxies['proxies'])->toBe([]);
    config(['trustedproxy.proxies' => [], 'site.untrusted_per_minute' => 2]);

    $from = fn (string $forwarded) => $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => $forwarded])
        ->getJson('/api/v1/health');
    $from('198.51.100.1');
    $from('198.51.100.2');
    $from('198.51.100.3')->assertStatus(429); // every "client" is 127.0.0.1: one bucket
});

it('trusts X-Forwarded-For only from the proxies listed in TRUSTED_PROXIES', function () {
    $proxies = configWithEnvRun2('trustedproxy', ['TRUSTED_PROXIES' => ' 10.0.0.5 , 2001:db8::/32, *, **, not-an-ip, 10.0.0.0/99 ']);
    expect($proxies['proxies'])->toBe(['10.0.0.5', '2001:db8::/32']);
    config(['trustedproxy.proxies' => $proxies['proxies'], 'site.untrusted_per_minute' => 1]);

    $via = fn (string $peer, string $forwarded) => $this->withServerVariables(['REMOTE_ADDR' => $peer, 'HTTP_X_FORWARDED_FOR' => $forwarded])
        ->getJson('/api/v1/health');
    $via('10.0.0.5', '198.51.100.1')->assertOk();
    $via('10.0.0.5', '198.51.100.2')->assertOk(); // the listed proxy: each forwarded client has its own limit
    $via('127.0.0.1', '198.51.100.3')->assertOk();
    $via('127.0.0.1', '198.51.100.4')->assertStatus(429); // loopback isn't listed: its header is ignored
});

/** Runs a config file with some environment variables set (null = unset), then restores them. */
function configWithEnvRun2(string $file, array $env): array
{
    $old = [];
    foreach ($env as $name => $value) {
        $old[$name] = getenv($name);
        $value === null ? putenv($name) : putenv("{$name}={$value}");
        if ($value === null) {
            unset($_ENV[$name], $_SERVER[$name]);
        } else {
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
    }
    try {
        return require base_path("config/{$file}.php");
    } finally {
        foreach ($old as $name => $value) {
            $value === false ? putenv($name) : putenv("{$name}={$value}");
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }
}

// ---------------------------------------------------------------- NV-4: /public/videos

it('lists only videos attached to no item at all: never those of draft, scheduled or expired items', function () {
    foreach (['m_free', 'm_live', 'm_draft', 'm_sched', 'm_expired'] as $i => $id) {
        cmsVideo($id, $this->now->copy()->subMinutes($i));
    }
    cmsContent('c_live', $this->now, ['video_id' => 'm_live']);
    cmsContent('c_draft', $this->now, ['video_id' => 'm_draft', 'status' => 'draft']);
    cmsContent('c_sched', $this->now, ['video_id' => 'm_sched', 'publish_at' => ts($this->now->copy()->addDay())]);
    cmsContent('c_expired', $this->now, ['video_id' => 'm_expired', 'expire_at' => ts($this->now->copy()->subDay())]);

    $ids = collect(run2Token($this)->getJson('/api/v1/public/videos')->assertOk()->json('videos'))->pluck('id')->all();

    expect($ids)->toBe(['m_free']);
});

it('lists nothing in views mode without the video links view (fail closed), and the schema check says so', function () {
    cmsVideo('m_free', $this->now);
    cmsVideo('m_draft', $this->now);
    cmsContent('c_draft', $this->now, ['video_id' => 'm_draft', 'status' => 'draft']);
    // cPanel views mode: content_items is a view with published rows only.
    $db = cms();
    $db->statement('ALTER TABLE content_items RENAME TO content_items_all');
    $db->statement("CREATE VIEW content_items AS SELECT * FROM content_items_all WHERE status = 'published'");
    Log::spy();

    expect(run2Token($this)->getJson('/api/v1/public/videos')->assertOk()->json('videos'))->toBe([])
        ->and(CmsTables::missing()['core'])->toContain(CmsTables::VIDEO_LINKS_VIEW);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m) => str_contains($m, 'public_site_video_links'));

    // With the view, the free video is listed and the draft item's video still is not.
    $db->statement('CREATE VIEW '.CmsTables::VIDEO_LINKS_VIEW.' AS SELECT video_id FROM content_items_all WHERE video_id IS NOT NULL');
    app()->forgetScopedInstances();
    expect(collect(run2Token($this)->getJson('/api/v1/public/videos')->assertOk()->json('videos'))->pluck('id')->all())->toBe(['m_free']);
})->skip(fn () => DB::connection('cms')->getDriverName() !== 'sqlite', 'rewires tables; the SQL is covered by the grants-sql test');

it('creates the video links view in cPanel views mode', function () {
    $sql = implode("\n", CmsTables::viewsSql('cms', 'site', 'v3'));

    expect($sql)->toContain('VIEW `site`.`public_site_video_links` AS SELECT `video_id` FROM `cms`.`content_items` WHERE `video_id` IS NOT NULL');
});

it('rebuilds the site when a video gets attached to a draft item', function () {
    cmsVideo('m_one', $this->now);
    cmsContent('c_draft', $this->now, ['status' => 'draft']);
    $before = app(ChangeFingerprint::class)->compute($this->now);
    cms()->table('content_items')->where('id', 'c_draft')->update(['video_id' => 'm_one']);
    app()->forgetScopedInstances();

    expect(app(ChangeFingerprint::class)->compute($this->now))->not->toBe($before);
});

/** A public, ready Rumble library video (columns common to every CMS schema). */
function cmsVideo(string $id, Carbon $updated): void
{
    cms()->table('media_assets')->insert(['id' => $id, 'uuid' => "u-{$id}", 'kind' => 'video', 'disk' => 'rumble', 'original_filename' => 'v',
        'size_label' => 'x', 'art' => 'podium', 'visibility' => 'public', 'uploaded_at' => ts($updated), 'updated_at' => ts($updated)]);
    cms()->table('media_videos')->insert(['media_id' => $id, 'source_url' => 'https://rumble.com/v'.crc32($id).'-x.html',
        'embed_url' => 'https://rumble.com/embed/v'.crc32($id).'/', 'oembed_status' => 'ready',
        'transcript_ar' => '', 'transcript_en' => '', 'transcript_ku' => '', 'transcript_syr' => '']);
}

// ---------------------------------------------------------------- NV-5: dot segments, hosting files

it('drops redirects with a . or .. segment, raw or encoded, in from or to', function (string $from, string $to) {
    config(['site.public_url' => 'https://mp.ama8.uk']);

    expect(CmsExtrasRepository::redirectFrom($from) !== null
        && CmsExtrasRepository::redirectTo($to) !== null)->toBeFalse();
})->with([
    'from /ar/./petitions' => ['/ar/./petitions', '/ar/news'],
    'from /./ar' => ['/./ar', '/en'],
    'from /.' => ['/.', '/ar'],
    'from encoded %2e' => ['/ar/%2e/contact', '/ar'],
    'from encoded %2E%2E' => ['/x/%2E%2E/contact', '/ar'],
    'from double-encoded %252e' => ['/ar/%252e/petitions', '/ar'],
    'from /./api' => ['/./api/v1/public/settings', '/ar'],
    'from trailing /.' => ['/old/.', '/ar'],
    'to /ar/./news' => ['/old', '/ar/./news'],
    'to /../x' => ['/old', '/ar/../x'],
    'to encoded' => ['/old', '/ar/%2e%2e/x'],
    'to https with dot segment' => ['/old', 'https://mp.ama8.uk/ar/./petitions'],
    'to https with encoded dot segment' => ['/old', 'https://mp.ama8.uk/ar/%2e%2e/x'],
]);

it('reserves hosting and browser files: /.well-known/, /favicon.ico, /_headers, /_redirects', function (string $from) {
    expect(CmsExtrasRepository::redirectFrom($from))->toBeNull();
})->with(['/.well-known/security.txt', '/.well-known', '/favicon.ico', '/_headers', '/_redirects', '/ar/favicon.ico', '/%2Ewell-known/x']);

it('still keeps ordinary redirects, with dots inside names', function (string $from, string $to) {
    config(['site.public_url' => 'https://mp.ama8.uk']);

    expect(CmsExtrasRepository::redirectFrom($from))->toBe($from)
        ->and(CmsExtrasRepository::redirectTo($to))->toBe($to);
})->with([
    ['/old-page', '/ar/news/some-item'],
    ['/files/report.v2.pdf', '/ar/about'],
    ['/old', 'https://mp.ama8.uk/ar/about'],
    ['/old', 'https://mp.ama8.uk/'],
    ['/old', 'https://mp.ama8.uk'],
    ['/ar/%D8%A7%D9%84%D9%82%D8%AF%D9%8A%D9%85', '/ar'],
]);

// ---------------------------------------------------------------- regex anchors: nothing after a final newline

it('refuses a trailing newline that "$" would have let through', function (callable $check) {
    expect($check())->toBeNull();
})->with([
    'content slug' => [fn () => Safe::slug("abc\n")],
    'placeholder name' => [fn () => Safe::name("podium\n")],
    'site path (trimmed, never kept with the newline)' => [fn () => str_contains(Safe::href("/ar/news\n") ?? '', "\n") ? 'kept' : null],
    'https URL (trimmed, never kept with the newline)' => [fn () => str_contains(Safe::httpsUrl("https://a.example/x\n") ?? '', "\n") ? 'kept' : null],
    'mailto (trimmed, never kept with the newline)' => [fn () => str_contains(Safe::href("mailto:a@b.example\n") ?? '', "\n") ? 'kept' : null],
    'Rumble page link' => [fn () => VideoLink::rumble('https://rumble.com/embed/v1ab/', "https://rumble.com/v1ab-x.html\n")['url'] === "https://rumble.com/v1ab-x.html\n" ? 'kept' : null],
    'Rumble embed' => [fn () => VideoLink::rumble("https://rumble.com/embed/v1ab/\n", null)],
    'Facebook link' => [fn () => VideoLink::facebook("https://www.facebook.com/officepage/videos/1\n")],
]);

it('uses the \\z anchor for content-file slugs and person codes', function () {
    $source = (string) file_get_contents(app_path('Modules/ContentFiles/ContentFiles.php'));

    expect(preg_match(Safe::SLUG, "abc\n"))->toBe(0)
        ->and($source)->toContain("'regex:/^P-[A-Z0-9]{1,20}\\z/'")
        ->and($source)->not->toMatch('/\\$[#\/]\'/');
});

// ---------------------------------------------------------------- URLs: controls, backslashes, Unicode spaces, ports

it('refuses URLs and site paths with control characters, backslashes, Unicode spaces or a bad port', function (string $value) {
    expect(Safe::href($value))->toBeNull()
        ->and(Safe::src($value))->toBeNull();
})->with([
    'C0 in https path' => ["https://a.example/x\x01y"],
    'DEL in https path' => ["https://a.example/x\x7Fy"],
    'C0 in site path' => ["/\x01/evil.example"],
    'backslash in https path' => ['https://a.example/x\\y'],
    'backslash in site path' => ['/ar\\evil'],
    'backslash in query' => ['https://a.example/x?a=\\b'],
    'en quad (U+2000)' => ["https://a.example/x\u{2000}y"],
    'ideographic space (U+3000)' => ["/ar/x\u{3000}y"],
    'ogham space (U+1680)' => ["https://a.example/\u{1680}"],
    'narrow no-break space (U+202F)' => ["/ar\u{202F}x"],
    'right-to-left override' => ["/ar/\u{202E}gpj.exe"],
    'port 99999' => ['https://a.example:99999/x'],
    'port 0' => ['https://a.example:0/x'],
    'YouTube on a bad port' => ['https://www.youtube.com:99999/watch'],
    'invalid UTF-8' => ["/ar/\xC3\x28"],
]);

it('fails closed when a URL\'s host can\'t be read, and lowercases the scheme', function () {
    expect(Safe::blockedHost('https://:80'))->toBeTrue()
        ->and(Safe::blockedHost('not a url'))->toBeTrue()
        ->and(Safe::blockedHost('https://a.example/x'))->toBeFalse()
        ->and(Safe::href('HTTPS://a.example/x'))->toBe('https://a.example/x')
        ->and(Safe::httpsUrl('HtTpS://a.example:8443/x'))->toBe('https://a.example:8443/x')
        ->and(Safe::href('HTTPS://www.YouTube.com/watch'))->toBeNull()
        ->and(Html::fromDoc(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'x', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'HTTPS://a.example/x']]]],
        ]]]]))->toContain('href="https://a.example/x"');
});

it('still accepts ordinary links, Arabic paths and normal ports', function (string $value) {
    expect(Safe::href($value))->toBe($value);
})->with(['/ar/news/x', '/ar/%D8%A7%D9%84', '/ar/الأخبار', 'https://a.example', 'https://a.example:8443/x?y=1#z', 'mailto:office@a.example']);

// ---------------------------------------------------------------- category and tag slugs

it('drops unsafe category and tag slugs, keeping Arabic ones', function () {
    $db = cms();
    $db->table('categories')->insert(['id' => 'cat1', 'parent_id' => null, 'sort_order' => 1, 'active' => 1]);
    $db->table('category_translations')->insert([
        ['category_id' => 'cat1', 'lang' => 'ar', 'name' => 'أخبار', 'slug' => 'أخبار-محلية'],
        ['category_id' => 'cat1', 'lang' => 'en', 'name' => 'News', 'slug' => '../../admin'],
        ['category_id' => 'cat1', 'lang' => 'ku', 'name' => 'x', 'slug' => "news\n"],
        ['category_id' => 'cat1', 'lang' => 'syr', 'name' => 'x', 'slug' => 'a b/<c>'],
    ]);
    $categories = run2Token($this)->getJson('/api/v1/public/settings')->assertOk()->json('categories');

    expect(collect($categories)->firstWhere('id', 'cat1')['slug'])->toBe(['ar' => 'أخبار-محلية', 'en' => null, 'ku' => null, 'syr' => null]);
})->skip(fn () => cmsV1(), 'categories come from the CMS since v2');

it('keeps only valid tag slugs', function () {
    expect(Safe::taxonomySlugs(['ar' => 'وسم', 'en' => 'tag-1', 'ku' => '/evil', 'syr' => str_repeat('a', 81)]))
        ->toBe(['ar' => 'وسم', 'en' => 'tag-1', 'ku' => null, 'syr' => null]);
});

// ---------------------------------------------------------------- bad CMS rows

it('reads only scalar values from CMS JSON', function () {
    expect(Text::str(['x']))->toBe('')
        ->and(Text::str(null))->toBe('')
        ->and(Text::str(5))->toBe('5')
        ->and(Text::strs(['ar', ['en'], 3, (object) []]))->toBe(['ar', '3'])
        ->and(Text::strs('ar'))->toBe(['ar']);
});

it('serves menus and settings when a CMS JSON value is an array instead of a string', function () {
    cms()->table('menu_versions')->insert(['menu_key' => 'main', 'version_type' => 'live', 'snapshot_json' => json_encode([
        ['id' => ['x'], 'label' => ['ar' => 'أ'], 'target' => ['kind' => ['section'], 'section' => ['news'], 'id' => ['c']]],
        ['id' => 'm2', 'label' => ['ar' => 'ب'], 'target' => ['kind' => 'url', 'url' => 'https://a.example/x']],
        ['id' => ['y'], 'label' => ['ar' => 'ج'], 'target' => ['kind' => 'url', 'url' => 'https://a.example/y']],
    ])]);

    $main = run2Token($this)->getJson('/api/v1/public/menus')->assertOk()->json('menus.main');

    expect(collect($main)->pluck('id')->all())->toBe(['m2', '']);
});

it('skips one malformed content row (and logs it) instead of failing every page', function () {
    cmsContent('c_good', $this->now);
    cmsContent('c_bad', $this->now);
    cms()->table('content_items')->where('id', 'c_bad')->update(['publish_at' => 12345]); // SQLite keeps the integer
    Log::spy();

    $slugs = collect(run2Token($this)->getJson('/api/v1/public/content')->assertOk()->json('items'))->pluck('id')->all();

    expect($slugs)->toBe(['c_good']);
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $m, array $c = []) => $m === 'Skipped a malformed CMS content item.' && $c['id'] === 'c_bad' && $c['error'] === 'TypeError');
})->skip(fn () => DB::connection('cms')->getDriverName() !== 'sqlite', 'MySQL returns DATETIME columns as strings');

it('ignores a non-string slug in an English live snapshot', function () {
    cmsContent('c_one', $this->now);
    cmsTranslation('c_one', 'en', $this->now, ['status' => 'draft', 'live' => 1, 'live_snapshot_json' => json_encode(['seo' => ['slug' => ['x']], 'title' => 'T'])]);

    run2Token($this)->getJson('/api/v1/public/content')->assertOk()->assertJsonCount(1, 'items');
})->skip(fn () => cmsV1(), 'live snapshots come with v2');

// ---------------------------------------------------------------- limits

it('caps caption cues per video and the bytes read', function () {
    $many = "WEBVTT\n\n".implode("\n\n", array_map(fn (int $i) => sprintf("00:%02d:%02d.000 --> 00:%02d:%02d.500\nline %d", intdiv($i, 60) % 60, $i % 60, intdiv($i, 60) % 60, $i % 60, $i), range(0, 5999)));

    expect(Vtt::cues($many))->toHaveCount(Vtt::MAX_CUES)
        ->and(Vtt::cues("WEBVTT\n\n".str_repeat('x', 2 * 1024 * 1024)."\n\n00:00:01.000 --> 00:00:02.000\nlate"))->toBe([]);
});

it('does not decode a CMS JSON value over the size cap', function () {
    $big = json_encode(['x' => str_repeat('a', Text::MAX_JSON_BYTES)]);

    expect(Text::json($big, 'default'))->toBe('default')
        ->and(Text::json('{"a":1}'))->toBe(['a' => 1]);
});

// ---------------------------------------------------------------- check-cms-schema

it('runs check-cms-schema --require-v3 from the scheduler every hour', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($e) => str_contains((string) $e->command, 'site:check-cms-schema --require-v3'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 * * * *');
});

it('fails the schema check when the CMS schema can\'t be read, instead of reporting features as missing', function () {
    config(['database.connections.cms.database' => '/nonexistent/dir/cms.sqlite']);
    DB::purge('cms');

    expect(fn () => CmsTables::missing())->toThrow(QueryException::class);
})->skip(fn () => DB::connection('cms')->getDriverName() !== 'sqlite', 'uses a SQLite path that does not exist');
