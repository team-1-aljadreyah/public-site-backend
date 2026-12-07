<?php

declare(strict_types=1);

use App\Http\Support\EarlyBodyGuard;
use App\Modules\Deploy\RebuildWatcher as W;
use App\Modules\Forms\FormGuard;
use App\Modules\Forms\FormRules;
use App\Modules\Forms\Limiter;
use App\Modules\PublicApi\Support\Html;
use App\Modules\PublicApi\Support\Safe;
use App\Modules\PublicApi\Support\Vtt;
use App\Modules\PublicApi\VideoRepository;
use App\Support\Exceptions\ApiException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/** Security audit run 4: a regression test for each finding fixed. */
const RUN4_MARKER = '<< /S /JavaScript >>';

function run4Pdf(string ...$objects): string
{
    return "%PDF-1.7\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n".implode("\n", $objects)."\n%%EOF\n";
}

/** A public, ready Rumble video with a caption in each language. */
function run4Video(string $id, Carbon $updated, string $vtt): void
{
    cms()->table('media_assets')->insert(['id' => $id, 'uuid' => "u-{$id}", 'kind' => 'video', 'disk' => 'rumble', 'original_filename' => 'v',
        'size_label' => 'x', 'art' => 'podium', 'visibility' => 'public', 'uploaded_at' => ts($updated), 'updated_at' => ts($updated)]);
    cms()->table('media_videos')->insert(['media_id' => $id, 'source_url' => 'https://rumble.com/v'.crc32($id).'-x.html',
        'embed_url' => 'https://rumble.com/embed/v'.crc32($id).'/', 'oembed_status' => 'ready',
        'transcript_ar' => '', 'transcript_en' => '', 'transcript_ku' => '', 'transcript_syr' => '']);
    foreach (['ar', 'en', 'ku', 'syr'] as $lang) {
        cms()->table('media_captions')->insert(['media_id' => $id, 'lang' => $lang, 'vtt_content' => $vtt]);
    }
}

/** A dense caption file of about $bytes bytes (one short cue a second), as the CMS accepts up to 200 KB. */
function run4DenseVtt(int $bytes): string
{
    $out = "WEBVTT\n\n";
    for ($i = 0; strlen($out) < $bytes; $i++) {
        $out .= sprintf("%02d:%02d:%02d.000 --> %02d:%02d:%02d.500\nx\n\n", intdiv($i, 3600), intdiv($i, 60) % 60, $i % 60, intdiv($i, 3600), intdiv($i, 60) % 60, $i % 60);
    }

    return $out;
}

// ------------------------------------------------- captions: bounded memory per build read

it('keeps build reads bounded however many heavily captioned videos the CMS holds', function () {
    config(['site.build_token' => TEST_BUILD_TOKEN]);
    $now = Carbon::parse('2026-12-01 09:00:00', 'UTC');
    Carbon::setTestNow($now);
    $vtt = run4DenseVtt(200 * 1024);
    foreach (range(1, 8) as $i) {
        run4Video("m_heavy{$i}", $now->copy()->subMinutes($i), $vtt);
        if ($i <= 4) {
            cmsContent("c_heavy{$i}", $now, ['type' => 'statement', 'video_id' => "m_heavy{$i}", 'publish_at' => ts($now->copy()->subDay())]);
        }
    }
    Log::spy();

    foreach (['/api/v1/public/videos', '/api/v1/public/content'] as $url) {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $res = $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN])->get($url)->assertOk();
        // Before the fix: about 20 MB per video (160 MB for 8), past PHP's default 128M limit.
        expect(memory_get_peak_usage() - $before)->toBeLessThan(80 * 1024 * 1024, $url);
        unset($res);
    }

    // Only the unattached videos, in library order; captions stop at the request's budget.
    $videos = $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN])->getJson('/api/v1/public/videos')->json('videos');
    expect(array_column($videos, 'id'))->toBe(['m_heavy5', 'm_heavy6', 'm_heavy7', 'm_heavy8'])
        ->and(count($videos[0]['captions']['ar']))->toBe(Vtt::MAX_CUES);
    $cues = array_sum(array_map(static fn (array $v) => array_sum(array_map(static fn ($t) => $t === null ? 0 : count($t), $v['captions'])), $videos));
    expect($cues)->toBeLessThanOrEqual(VideoRepository::MAX_CUES_PER_REQUEST);
    Log::shouldHaveReceived('warning')->with('Caption budget reached: later captions in this response are left out.', Mockery::any());
    Carbon::setTestNow();
});

it('cuts a caption on a character boundary, never inside an Arabic letter', function () {
    $cue = "00:00:00.000 --> 00:00:01.000\n".str_repeat('مرحبا ', 40)."\n\n";
    $body = str_repeat($cue, intdiv(Vtt::MAX_BYTES, strlen($cue)) + 2);
    // Pad so the byte at the cut is in the middle of a two-byte letter.
    for ($pad = 0; ; $pad++) {
        $raw = "WEBVTT\n\n".str_repeat('x', $pad)."\n\n".$body;
        if ((ord($raw[Vtt::MAX_BYTES]) & 0xC0) === 0x80) {
            break;
        }
    }

    $cues = Vtt::cues($raw);
    expect($cues)->not->toBeEmpty()
        ->and(mb_check_encoding(end($cues)['text'], 'UTF-8'))->toBeTrue()
        ->and(json_encode($cues))->toBeString(); // without the fix: false (invalid UTF-8)
});

// ------------------------------------------------- rich text: repeated marks

it('keeps one mark of each type per text node, so repeated marks render in linear time', function () {
    $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
        ['type' => 'text', 'text' => 'x', 'marks' => array_fill(0, 100000, ['type' => 'bold'])],
        ['type' => 'text', 'text' => 'y', 'marks' => [['type' => 'italic'], ['type' => 'bold'], ['type' => 'italic']]],
    ]]]];

    $started = microtime(true);
    $html = Html::fromDoc($doc);

    expect(microtime(true) - $started)->toBeLessThan(1.0)
        ->and($html)->toBe('<p><strong>x</strong><strong><em>y</em></strong></p>')
        ->and(Safe::doc($doc)['content'][0]['content'][0]['marks'])->toBe([['type' => 'bold']]);
});

// ------------------------------------------------- URLs: look-alike Unicode letters in the host

it('refuses hosts with letters that only look like ASCII (Kelvin sign, long s)', function (string $url) {
    expect(Safe::httpsUrl($url))->toBeNull()
        ->and(Safe::href($url))->toBeNull()
        ->and(Safe::src($url))->toBeNull()
        ->and(Html::fromDoc(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'x', 'marks' => [['type' => 'link', 'attrs' => ['href' => $url]]]],
        ]]]]))->toBe('<p>x</p>');
})->with([
    'Kelvin sign: youtubekids' => ["https://www.youtube\u{212A}ids.com/watch"],
    'Kelvin sign: youtube-nocookie' => ["https://www.youtube-nocoo\u{212A}ie.com/embed/x"],
    'long s: youtubekids' => ["https://www.youtubekid\u{017F}.com/x"],
    'other non-ASCII host' => ['https://exämple.com/x'],
]);

it('still accepts ordinary ASCII hosts', function () {
    expect(Safe::httpsUrl('https://Example.COM/a?b=1'))->toBe('https://Example.COM/a?b=1')
        ->and(Safe::httpsUrl('https://storage.ama8.uk:8443/x.jpg'))->toBe('https://storage.ama8.uk:8443/x.jpg');
});

// ------------------------------------------------- rebuild watcher: max wait is a hard bound

it('rebuilds within the maximum wait even when the content changes before every tick', function () {
    Storage::fake('local');
    $now = Carbon::parse('2026-12-01 09:00:00', 'UTC');
    $hook = 'https://api.cloudflare.com/client/v4/pages/webhooks/deploy_hooks/run4-test-token';
    config(['site.deploy.hook_url' => $hook, 'site.deploy.max_wait_seconds' => 600, 'site.deploy.quiet_seconds' => 60]);
    Http::fake([$hook => Http::response(['success' => true])]);
    cmsContent('c_busy', $now);
    $tick = fn (int $s) => app(W::class)->tick($now->copy()->addSeconds($s), false);
    $tick(0);

    $sentAt = null;
    for ($minute = 1; $minute <= 15 && $sentAt === null; $minute++) {
        // An edit lands between every two cron ticks (one a minute): never 60 quiet seconds.
        cms()->table('content_items')->where('id', 'c_busy')->update(['updated_at' => ts($now->copy()->addSeconds($minute * 60 - 30))]);
        app()->forgetScopedInstances();
        if ($tick($minute * 60) === W::SENT) {
            $sentAt = $minute * 60;
        }
    }

    expect($sentAt)->not->toBeNull()->toBeLessThanOrEqual(600 + 60);
    Http::assertSentCount(1);
});

// ------------------------------------------------- JSON bodies: refused before Laravel decodes them

it('refuses a JSON body over 64 KiB before reading more than that', function () {
    $read = 0;
    $reader = function (int $max) use (&$read): string {
        $read = $max;

        return str_repeat('a', $max); // a body at least this long
    };

    expect(EarlyBodyGuard::tooLarge('application/json', $reader))->toBeTrue()
        ->and($read)->toBe(EarlyBodyGuard::MAX_BYTES + 1)
        ->and(EarlyBodyGuard::tooLarge('application/vnd.api+json; charset=utf-8', $reader))->toBeTrue()
        ->and(EarlyBodyGuard::tooLarge('application/json', fn () => str_repeat('a', EarlyBodyGuard::MAX_BYTES)))->toBeFalse()
        ->and(EarlyBodyGuard::tooLarge('application/json', fn () => false))->toBeFalse();

    // Not JSON (a petition's multipart upload, a plain GET): never read here.
    $touched = false;
    $spy = function () use (&$touched): string {
        $touched = true;

        return '';
    };
    expect(EarlyBodyGuard::tooLarge('multipart/form-data; boundary=x', $spy))->toBeFalse()
        ->and(EarlyBodyGuard::tooLarge(null, $spy))->toBeFalse()
        ->and($touched)->toBeFalse()
        ->and(EarlyBodyGuard::MAX_BYTES)->toBeGreaterThan(FormGuard::MAX_JSON_BYTES);
});

it('wires the JSON size check into public/index.php before Laravel builds the request', function () {
    $index = (string) file_get_contents(base_path('public/index.php'));

    $guard = strpos($index, 'EarlyBodyGuard::tooLarge');
    expect($guard)->toBeInt()->toBeLessThan(strpos($index, 'Request::capture()'));
});

// ------------------------------------------------- limiter: no waiting to be refused

it('refuses a client already over its limit without waiting for the lock', function () {
    $key = 'untrusted:203.0.113.77';
    foreach (range(1, 3) as $_) {
        Limiter::hit($key, 3, 60);
    }
    $lock = Cache::lock('limiter-lock:'.sha1($key), 10);
    expect($lock->get())->toBeTrue(); // another request holds the lock

    $started = microtime(true);
    try {
        Limiter::hit($key, 3, 60);
        $status = null;
    } catch (ApiException $e) {
        $status = $e->status;
    } finally {
        $lock->release();
    }

    expect($status)->toBe(429)->and(microtime(true) - $started)->toBeLessThan(0.2);
});

// ------------------------------------------------- prune: lock folders too

it('also prunes the cache lock folder, keeping a lock that is still held', function () {
    $root = storage_path('framework/testing/run4-cache');
    File::deleteDirectory($root);
    config(['cache.default' => 'file', 'cache.stores.file.path' => "{$root}/data", 'cache.stores.file.lock_path' => "{$root}/locks"]);
    Cache::forgetDriver('file');

    try {
        $this->travel(-2)->hours();
        foreach (range(1, 40) as $i) {
            Cache::lock("run4-old-{$i}", 60)->get(); // expired by now, never released
            $released = Cache::lock("run4-released-{$i}", 60);
            $released->get();
            $released->release(); // file gone, its two hash folders left behind
        }
        $this->travelBack();
        $held = Cache::lock('run4-held', 600);
        expect($held->get())->toBeTrue();

        $this->artisan('site:prune-cache')->assertSuccessful();

        $files = File::allFiles("{$root}/locks");
        expect($files)->toHaveCount(1)
            ->and(count(File::directories("{$root}/locks")))->toBe(1)
            ->and(Cache::lock('run4-held', 600)->get())->toBeFalse(); // still held
    } finally {
        File::deleteDirectory($root);
    }
});

// ------------------------------------------------- PDF: the dictionary a stream belongs to

it('refuses PDFs whose stream dictionary is hidden behind a fake object header or /F', function (string $pdf) {
    expect(FormRules::inertPdf($pdf))->toBeFalse();
})->with([
    'fake "N G obj <<" inside a string' => [run4Pdf("3 0 obj << /Title (7 0 obj<<) /Length 0 >> endobj\n4 0 obj << /Filter /FlateDecode /T (9 0 obj<<>>) /Length ".strlen(gzcompress(RUN4_MARKER))." >>\nstream\n".gzcompress(RUN4_MARKER)."\nendstream endobj")],
    'fake "N G obj <<" inside a comment' => [run4Pdf('4 0 obj << /Filter /FlateDecode /Length '.strlen(gzcompress(RUN4_MARKER))."\n% 9 0 obj <<\n>>\nstream\n".gzcompress(RUN4_MARKER)."\nendstream endobj")],
    '/F /Fl alone' => [run4Pdf('4 0 obj << /F /Fl /Length '.strlen(gzcompress(RUN4_MARKER))." >>\nstream\n".gzcompress(RUN4_MARKER)."\nendstream endobj")],
    '/F with a plain stream' => [run4Pdf("4 0 obj << /F (other.pdf) /Length 3 >>\nstream\nabc\nendstream endobj")],
]);

it('still accepts an ordinary compressed PDF stream after the stricter dictionary lookup', function () {
    $data = gzcompress('BT /F1 12 Tf (Hello) Tj ET');
    $pdf = run4Pdf("3 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica >> endobj\n4 0 obj << /Filter /FlateDecode /Length ".strlen($data)." >>\nstream\n{$data}\nendstream\nendobj");

    expect(FormRules::inertPdf($pdf))->toBeTrue();
});
