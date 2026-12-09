<?php

declare(strict_types=1);

use App\Modules\Deploy\ChangeFingerprint;
use App\Modules\PublicApi\Support\Vtt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

/** Security audit run 6: a regression test for each finding and lead fixed. */
const RUN6_MEDIA = 'https://media.example.gov.iq';

function run6File(string $id, string $visibility, string $key): void
{
    cms()->table('media_assets')->insert(['id' => $id, 'uuid' => "u-{$id}", 'kind' => 'document', 'disk' => 'r2', 'object_key' => $key,
        'original_filename' => "{$id}.pdf", 'size_label' => '1 MB', 'visibility' => $visibility,
        'uploaded_at' => ts(Carbon::now()), 'updated_at' => ts(Carbon::now())]);
}

function run6Snapshot(string $title, string $slug): string
{
    return json_encode(['title' => $title, 'summary' => '', 'body' => ['type' => 'doc', 'content' => [['type' => 'paragraph']]],
        'seo' => ['slug' => $slug, 'title' => '', 'description' => '']]);
}

beforeEach(function () {
    config(['site.build_token' => TEST_BUILD_TOKEN, 'site.media_base_url' => RUN6_MEDIA]);
    $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN]);
    $this->now = Carbon::parse('2026-12-08 09:00:00', 'UTC');
    Carbon::setTestNow($this->now);
});

afterEach(function () {
    Carbon::setTestNow();
});

// ------------------------------------------------- pictures and files: the public media host only (confirmed, low)

dataset('run6 picture urls', [
    'public file on the media host' => ['https://media.example.gov.iq/public/2026/12/a.jpg', true],
    'media host in capitals' => ['https://MEDIA.example.gov.iq/public/2026/12/a.jpg', true],
    'CMS logged-in download path' => ['https://cms.example.gov.iq/api/v1/media/m_priv/download', false],
    'download path on the media host' => ['https://media.example.gov.iq/api/v1/media/m_priv/download', false],
    'private key on the media host' => ['https://media.example.gov.iq/private/2026/a.jpg', false],
    'private folder under public' => ['https://media.example.gov.iq/public/private/a.jpg', false],
    'download segment under public' => ['https://media.example.gov.iq/public/m_priv/download', false],
    'dot segments' => ['https://media.example.gov.iq/public/../private/a.jpg', false],
    'encoded dot segments' => ['https://media.example.gov.iq/public/%2e%2e/private/a.jpg', false],
    'double-encoded dot segments' => ['https://media.example.gov.iq/public/%252e%252e/private/a.jpg', false],
    'look-alike host' => ['https://media.example.gov.iq.evil.example/public/a.jpg', false],
    'other host' => ['https://images.example.org/public/a.jpg', false],
    'other port' => ['https://media.example.gov.iq:8443/public/a.jpg', false],
    'query string' => ['https://media.example.gov.iq/public/a.jpg?download=1', false],
    'outside public/' => ['https://media.example.gov.iq/a.jpg', false],
]);

it('serves a cover and a body image only from the public media host', function (string $url, bool $kept) {
    cmsContent('c_1', $this->now, ['art' => $url]);
    cmsTranslation('c_1', 'ar', $this->now, ['seo_slug' => 'pic', 'body_json' => json_encode(['type' => 'doc', 'content' => [
        ['type' => 'image', 'attrs' => ['src' => $url, 'alt' => 'x']],
    ]])]);

    $item = $this->getJson('/api/v1/public/content/pic')->assertOk()->json();

    expect($item['cover'])->toBe($kept ? ['src' => $url, 'width' => null, 'height' => null] : null)
        ->and(str_contains($item['texts']['ar']['body'], '<img'))->toBe($kept);
    if (! $kept) {
        expect(json_encode($item, JSON_UNESCAPED_SLASHES))->not->toContain($url);
    }
})->with('run6 picture urls');

it('serves a portrait only from the public media host', function (string $url, bool $kept) {
    cms()->table('people')->insert(['id' => 'p_1', 'code' => 'P-1', 'kind' => 'minister',
        'approved_snapshot_json' => json_encode(['name' => ['ar' => 'أ'], 'portrait' => $url])]);

    $people = collect($this->getJson('/api/v1/public/people')->assertOk()->json('people'))->keyBy('id');

    expect($people['p_1']['portrait'])->toBe($kept ? ['src' => $url, 'width' => null, 'height' => null] : null);
})->with('run6 picture urls');

it('serves an attachment url only from the public media host', function (string $url, bool $kept) {
    cmsContent('c_dec', $this->now, ['type' => 'decision', 'files_json' => json_encode([
        ['name' => 'file.pdf', 'kind' => 'pdf', 'size' => '1 MB', 'url' => $url],
    ])]);
    cmsTranslation('c_dec', 'ar', $this->now, ['seo_slug' => 'decision']);

    $files = $this->getJson('/api/v1/public/content/decision')->assertOk()->json('files');

    expect(array_column($files, 'url'))->toBe($kept ? [$url] : []);
})->with('run6 picture urls');

it('drops every https picture while the public media address is not configured', function () {
    config(['site.media_base_url' => null]);
    cmsContent('c_1', $this->now, ['art' => 'https://media.example.gov.iq/public/2026/12/a.jpg']);
    cmsTranslation('c_1', 'ar', $this->now, ['seo_slug' => 'pic']);

    expect($this->getJson('/api/v1/public/content/pic')->assertOk()->json('cover'))->toBeNull();
});

it('never lists a private download URL as a sitemap image', function () {
    if (cmsBelowV3()) {
        $this->markTestSkipped('Uses the live CMS media columns (v3).');
    }
    config(['site.public_url' => 'https://mp.ama8.uk', 'site.robots_allow' => true]);
    cmsContent('c_ok', $this->now, ['art' => 'https://media.example.gov.iq/public/2026/12/ok.jpg']);
    cmsTranslation('c_ok', 'ar', $this->now, ['seo_slug' => 'ok-item']);
    cmsContent('c_priv', $this->now, ['art' => 'https://cms.example.gov.iq/api/v1/media/m_priv/download']);
    cmsTranslation('c_priv', 'ar', $this->now, ['seo_slug' => 'private-item']);

    $xml = $this->get('/api/v1/public/sitemap.xml')->assertOk()->getContent();

    expect($xml)->toContain('<image:loc>https://media.example.gov.iq/public/2026/12/ok.jpg</image:loc>')
        ->toContain('/ar/news/private-item</loc>')
        ->not->toContain('/media/m_priv/download')
        ->not->toContain('cms.example.gov.iq');
});

// ------------------------------------------------- attachments: a media id decides, never a stale url

it('leaves out an attachment whose media id is no longer public, even if its old public url is stored', function () {
    if (cmsBelowV3()) {
        $this->markTestSkipped('Uses the live CMS media view (v3).');
    }
    config(['site.media_base_url' => 'https://media.example.test']);
    run6File('m_pub', 'public', 'public/2026/m_pub.pdf');
    run6File('m_priv', 'private', 'public/2026/m_priv.pdf');
    cmsContent('c_dec', $this->now, ['type' => 'decision', 'files_json' => json_encode([
        ['name' => 'public.pdf', 'kind' => 'pdf', 'size' => '1 MB', 'url' => 'https://media.example.test/public/2026/m_pub.pdf', 'mediaId' => 'm_pub'],
        ['name' => 'stale-private.pdf', 'kind' => 'pdf', 'size' => '1 MB', 'url' => 'https://media.example.test/public/2026/m_priv.pdf', 'mediaId' => 'm_priv'],
        ['name' => 'deleted.pdf', 'kind' => 'pdf', 'size' => '1 MB', 'url' => 'https://media.example.test/public/2026/gone.pdf', 'mediaId' => 'm_gone'],
    ])]);
    cmsTranslation('c_dec', 'ar', $this->now, ['seo_slug' => 'decision']);

    $files = $this->getJson('/api/v1/public/content/decision')->assertOk()->json('files');

    expect(array_column($files, 'url'))->toBe(['https://media.example.test/public/2026/m_pub.pdf'])
        ->and(json_encode($files))->not->toContain('stale-private')->not->toContain('m_priv')->not->toContain('gone');
});

// ------------------------------------------------- rebuild fingerprint: the Arabic original

it('changes the rebuild fingerprint when only the Arabic original of a published item is edited', function () {
    cmsContent('c_1', $this->now);
    cmsTranslation('c_1', 'ar', $this->now, ['seo_slug' => 'item', 'title' => 'DUMMY-NAME', 'body_json' => json_encode(['type' => 'doc', 'content' => [
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'DUMMY-NAME said']]],
    ]])]);
    $before = app(ChangeFingerprint::class)->compute($this->now);

    // A redaction that touches neither content_items nor the row's own updated_at.
    cms()->table('content_translations')->where('content_id', 'c_1')->where('lang', 'ar')
        ->update(['title' => 'redacted', 'body_json' => EMPTY_DOC]);
    app()->forgetScopedInstances();
    $textOnly = app(ChangeFingerprint::class)->compute($this->now);

    // And an edit that only moves the row's updated_at.
    cms()->table('content_translations')->where('content_id', 'c_1')->where('lang', 'ar')
        ->update(['updated_at' => ts($this->now)]);
    app()->forgetScopedInstances();
    $stampOnly = app(ChangeFingerprint::class)->compute($this->now);

    expect($textOnly)->not->toBe($before)
        ->and($stampOnly)->not->toBe($textOnly)
        ->and(app(ChangeFingerprint::class)->compute($this->now))->toBe($stampOnly); // stable when nothing changes
    expect($this->getJson('/api/v1/public/content/item')->json('texts.ar.title'))->toBe('redacted');
});

it('ignores Arabic edits to items that are not public', function () {
    cmsContent('c_draft', $this->now, ['status' => 'draft']);
    cmsTranslation('c_draft', 'ar', $this->now, ['seo_slug' => 'draft']);
    $before = app(ChangeFingerprint::class)->compute($this->now);

    cms()->table('content_translations')->where('content_id', 'c_draft')->update(['title' => 'changed', 'updated_at' => ts($this->now)]);
    app()->forgetScopedInstances();

    expect(app(ChangeFingerprint::class)->compute($this->now))->toBe($before);
});

// ------------------------------------------------- site:prune-cache streams the folder (confirmed, low)

it('prunes a large cache folder without holding one object per file in memory', function () {
    $root = storage_path('framework/testing/run6-prune-'.bin2hex(random_bytes(4)));
    config(['cache.stores.file.path' => "{$root}/data", 'cache.stores.file.lock_path' => "{$root}/data"]);
    $expired = (string) (time() - 3600); // the command reads the real clock
    $live = (string) (time() + 86400);
    $count = 6000;

    try {
        for ($i = 0; $i < $count; $i++) {
            $hash = sha1((string) $i);
            $dir = "{$root}/data/".substr($hash, 0, 2).'/'.substr($hash, 2, 2);
            File::ensureDirectoryExists($dir);
            file_put_contents("{$dir}/{$hash}", $expired.'s:1:"x";');
        }
        File::ensureDirectoryExists("{$root}/data/ff/ff");
        file_put_contents("{$root}/data/ff/ff/keep", $live.'s:1:"x";');

        gc_collect_cycles();
        $base = memory_get_usage();
        memory_reset_peak_usage();
        $exit = Artisan::call('site:prune-cache');
        $grew = memory_get_peak_usage() - $base;

        // File::allFiles() held one object per file at once: ~56 MB here, growing with the file count.
        // The stream needs a few MB of fixed start-up cost, whatever the count.
        expect($exit)->toBe(0)
            ->and(Artisan::output())->toContain("Pruned {$count} expired cache files.")
            ->and($grew)->toBeLessThan(16 * 1024 * 1024)
            ->and(File::allFiles("{$root}/data"))->toHaveCount(1)
            ->and(count(File::directories("{$root}/data")))->toBe(1);
    } finally {
        File::deleteDirectory($root);
    }
});

// ------------------------------------------------- captions: control characters can't rebuild a tag

it('never returns markup in cue text, whatever control characters surround it', function (string $cue) {
    $plain = Vtt::plain($cue);

    expect($plain)->not->toMatch('/<[A-Za-z\/!?]/')->not->toContain('<')->not->toContain('>');
})->with([
    'tab inside a tag' => ["<\timg src=x onerror=alert(1)>"],
    'encoded tag with an encoded tab' => ['&lt;&Tab;svg onload=alert(1)&gt;'],
    'encoded tag with a raw tab' => ["&lt;\tscript&gt;alert(1)&lt;/script&gt;"],
    'NUL inside a tag' => ["<\0b>x"],
    'LRM inside a tag' => ["<\u{200E}img src=x>"],
    'plain angle brackets' => ['a < b > c'],
]);

it('keeps ordinary cue text', function () {
    expect(Vtt::plain("<b>مرحبا</b>\tبكم &amp; أهلا"))->toBe('مرحبابكم & أهلا')
        ->and(Vtt::plain("سطر\nثان"))->toBe("سطر\nثان");
});

// ------------------------------------------------- translation snapshots: allowlisted statuses only

it('shows a live snapshot only while the translation is being re-edited (draft, review, missing)', function (string $status, bool $shown) {
    if (cmsV1()) {
        $this->markTestSkipped('CMS v2 feature.');
    }
    cmsContent('c_1', $this->now);
    cmsTranslation('c_1', 'ar', $this->now, ['seo_slug' => 'item']);
    cmsTranslation('c_1', 'en', $this->now, ['status' => $status, 'published_at' => null, 'title' => 'DRAFT',
        'live' => true, 'live_snapshot_json' => run6Snapshot('Snapshot title', 'snap-slug')]);

    $item = $this->getJson('/api/v1/public/content/item')->assertOk()->json();

    expect($item['texts']['en']['title'] ?? null)->toBe($shown ? 'Snapshot title' : null)
        ->and(json_encode($item))->not->toContain('DRAFT');
})->with([
    'draft' => ['draft', true],
    'review' => ['review', true],
    'missing' => ['missing', true],
    'withdrawn' => ['withdrawn', false],
    'expired' => ['expired', false],
    'rejected' => ['rejected', false],
    'unknown future status' => ['archived', false],
]);

// ------------------------------------------------- /health: one database check at a time

it('does not start a second database check while one is running', function () {
    Cache::forget('health:cms-db');
    $probe = Cache::lock('health:cms-db:probe', 30);
    expect($probe->get())->toBeTrue();
    cms()->enableQueryLog();
    cms()->flushQueryLog();

    try {
        $this->withHeaders(['X-Build-Token' => ''])->getJson('/api/v1/health')->assertStatus(503)->assertExactJson(['ok' => false]);
        expect(cms()->getQueryLog())->toBe([]);
    } finally {
        $probe->release();
        cms()->disableQueryLog();
    }

    // Once free, the check runs and its answer is cached.
    $this->getJson('/api/v1/health')->assertOk()->assertExactJson(['ok' => true]);
    expect(Cache::get('health:cms-db'))->toBeTrue();
});

// ------------------------------------------------- SITE_MEDIA_BASE_URL builds the CMS's own public URL

it('builds the same picture URL as the CMS media library for SITE_MEDIA_BASE_URL=https://storage.ama8.uk', function (string $base) {
    if (cmsBelowV3()) {
        $this->markTestSkipped('Uses the live CMS media view (v3).');
    }
    // The CMS's URL for this key: Storage::disk('r2_public')->url($key) with AWS_URL=https://storage.ama8.uk
    // (StorageManager::publicUrl; keys are public/YYYY/MM/<uuid>.<ext>, MediaService). Checked against
    // the CMS's own code on 2026-12-09 (with and without a trailing slash on AWS_URL).
    $key = 'public/2026/12/0193a4f2-7c1e-4b8a-9d2e-5f6a7b8c9d0e.jpg';
    $cmsUrl = 'https://storage.ama8.uk/public/2026/12/0193a4f2-7c1e-4b8a-9d2e-5f6a7b8c9d0e.jpg';
    config(['site.media_base_url' => $base]);
    cms()->table('media_assets')->insert(['id' => 'm_live', 'uuid' => 'u-live', 'kind' => 'image', 'disk' => 'r2_public', 'object_key' => $key,
        'original_filename' => 'cover.jpg', 'size_label' => '1 MB', 'w' => 1600, 'h' => 900, 'visibility' => 'public',
        'uploaded_at' => ts($this->now), 'updated_at' => ts($this->now)]);
    cmsContent('c_lib', $this->now, ['art' => 'm_live']);
    cmsContent('c_url', $this->now, ['art' => $cmsUrl]);
    cmsTranslation('c_lib', 'ar', $this->now, ['seo_slug' => 'from-library']);
    cmsTranslation('c_url', 'ar', $this->now, ['seo_slug' => 'from-url']);

    // A media library id: our URL is the CMS's URL, byte for byte.
    expect($this->getJson('/api/v1/public/content/from-library')->assertOk()->json('cover.src'))->toBe($cmsUrl)
        // The CMS's URL stored as an https picture passes the public-host check unchanged.
        ->and($this->getJson('/api/v1/public/content/from-url')->assertOk()->json('cover.src'))->toBe($cmsUrl);
})->with(['https://storage.ama8.uk', 'https://storage.ama8.uk/']);
