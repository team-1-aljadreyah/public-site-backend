<?php

declare(strict_types=1);

/*
| The CMS's 2026-12-01 upgrade (schema "v2"). Run with CMS_TEST_SCHEMA=v2 (default); the v1
| fallbacks at the end run with CMS_TEST_SCHEMA=v1.
*/

use App\Modules\Deploy\ChangeFingerprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['site.media_base_url' => 'https://media.example.gov.iq']); // pictures: the public media host only
    config(['site.build_token' => TEST_BUILD_TOKEN]);
    $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN]);
    $this->now = Carbon::parse('2026-12-01 09:00:00', 'UTC');
    Carbon::setTestNow($this->now);
});

afterEach(fn () => Carbon::setTestNow());

function v2Only($test): void
{
    if (cmsV1()) {
        $test->markTestSkipped('CMS v2 feature.');
    }
}

function snapshot(string $title, string $slug = ''): string
{
    return json_encode([
        'title' => $title, 'summary' => "{$title} summary",
        'body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => "{$title} body"]]]]],
        'seo' => ['slug' => $slug, 'title' => "{$title} seo", 'description' => ''],
    ]);
}

// ---------------------------------------------------------------- 1. translations keep their last approved text

it('shows the last approved translation while it is being re-edited, never the draft', function () {
    v2Only($this);
    cmsContent('c_1', $this->now);
    cmsTranslation('c_1', 'en', $this->now, [
        'status' => 'draft', 'title' => 'DRAFT TITLE', 'summary' => 'DRAFT', 'seo_slug' => 'draft-slug',
        'body_json' => json_encode(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'DRAFT BODY']]]]]),
        'live' => true, 'live_snapshot_json' => snapshot('Approved title', 'approved-slug'),
    ]);

    $item = $this->getJson('/api/v1/public/content/approved-slug')->assertOk()->json();

    expect($item['texts']['en']['title'])->toBe('Approved title')
        ->and($item['texts']['en']['summary'])->toBe('Approved title summary')
        ->and($item['texts']['en']['body'])->toContain('Approved title body')
        ->and($item['texts']['en']['seo'])->toBe(['slug' => 'approved-slug', 'title' => 'Approved title seo', 'description' => ''])
        ->and(json_encode($item))->not->toContain('DRAFT');
});

it('drops a re-edited translation that has no snapshot, and one that was never approved', function () {
    v2Only($this);
    cmsContent('c_1', $this->now);
    cmsTranslation('c_1', 'en', $this->now, ['status' => 'draft', 'title' => 'DRAFT', 'live' => false]);
    cmsTranslation('c_1', 'ku', $this->now, ['status' => 'review', 'title' => 'DRAFT', 'live' => true, 'live_snapshot_json' => null]);

    $item = $this->getJson('/api/v1/public/content/c-1')->assertOk()->json();

    expect($item['texts']['en'])->toBeNull()->and($item['texts']['ku'])->toBeNull();
});

it('rebuilds when a re-edited translation is approved, not while its draft changes', function () {
    v2Only($this);
    cmsContent('c_1', $this->now);
    cmsTranslation('c_1', 'en', $this->now, ['status' => 'draft', 'title' => 'v1', 'live' => true, 'live_snapshot_json' => snapshot('Approved')]);
    $fp = fn () => app(ChangeFingerprint::class)->compute($this->now);
    $before = $fp();

    cms()->table('content_translations')->where('lang', 'en')->update(['title' => 'v2 of the draft', 'updated_at' => ts($this->now)]);
    expect($fp())->toBe($before);

    cms()->table('content_translations')->where('lang', 'en')->update(['status' => 'approved', 'live' => false, 'live_snapshot_json' => null, 'title' => 'New approved']);
    expect($fp())->not->toBe($before);
});

// ---------------------------------------------------------------- 2. homepage (v2 kinds)

it('resolves the v2 homepage: hero welcome, ticker items, citizen band', function () {
    v2Only($this);
    cmsContent('c_news', $this->now);
    cmsContent('c_ann', $this->now, ['type' => 'announcement']);
    $live = cms()->table('homepage_versions')->insertGetId(['version_type' => 'live', 'published_at' => ts($this->now)]);
    $block = fn (array $b) => cms()->table('homepage_blocks')->insertGetId([...['version_id' => $live, 'enabled' => true, 'title_ar' => 'عنوان'], ...$b]);
    $block(['block_uid' => 'b1', 'kind' => 'hero', 'sort_order' => 0, 'config_json' => json_encode(['welcome' => ['ar' => 'أهلاً بكم', 'en' => 'Welcome', 'ku' => '', 'syr' => '']])]);
    $block(['block_uid' => 'b3', 'kind' => 'ticker', 'sort_order' => 1, 'item_count' => 6, 'source_types_json' => '["news","announcement"]']);
    $block(['block_uid' => 'b7', 'kind' => 'citizenBand', 'sort_order' => 2]);

    $blocks = collect($this->getJson('/api/v1/public/homepage')->assertOk()->json('blocks'))->keyBy('id');

    expect($blocks['b1']['welcome'])->toBe(['ar' => 'أهلاً بكم', 'en' => 'Welcome', 'ku' => null, 'syr' => null])
        ->and($blocks['b1']['slides'])->toBe([])
        ->and($blocks['b3']['items']['ar'])->toHaveCount(2)
        ->and($blocks['b7'])->toBe(['id' => 'b7', 'kind' => 'citizenBand', 'title' => ['ar' => 'عنوان', 'en' => null, 'ku' => null, 'syr' => null]]);
});

// ---------------------------------------------------------------- 3. menu sections

it('accepts the programme section and drops terms (v2 menu sections)', function () {
    cms()->table('menu_versions')->insert(['menu_key' => 'main', 'version_type' => 'live', 'snapshot_json' => json_encode([
        ['id' => 'a', 'label' => ['ar' => 'البرنامج'], 'target' => ['kind' => 'section', 'section' => 'programme']],
        ['id' => 'b', 'label' => ['ar' => 'الشروط'], 'target' => ['kind' => 'section', 'section' => 'terms']],
    ])]);

    $main = $this->getJson('/api/v1/public/menus')->assertOk()->json('menus.main');

    expect(array_column($main, 'href'))->toBe(['/programme']);
});

// ---------------------------------------------------------------- 4. settings: only 4 groups, never the e-mail secrets

function seedSettings(): void
{
    cms()->table('cms_settings')->insert([
        ['group_key' => 'identity', 'value_json' => json_encode(['siteName' => ['ar' => 'المكتب', 'en' => 'The Office'], 'officeName' => ['ar' => 'مكتب'], 'footer' => ['ar' => 'تذييل'], 'copyright' => ['ar' => '©']]), 'secret_encrypted' => null],
        ['group_key' => 'contact', 'value_json' => json_encode(['email' => 'info@example.gov.iq', 'phone' => '+964 1 000 0000', 'address' => ['ar' => 'بغداد']]), 'secret_encrypted' => null],
        ['group_key' => 'languages', 'value_json' => json_encode(['order' => ['en', 'ar', 'ku', 'syr', 'xx'], 'enabled' => ['en', 'ku']]), 'secret_encrypted' => null],
        ['group_key' => 'maintenance', 'value_json' => json_encode(['on' => true, 'reason' => 'صيانة', 'until' => '2026-12-02T10:00:00Z']), 'secret_encrypted' => null],
        ['group_key' => 'email', 'value_json' => json_encode(['host' => 'smtp.SECRET-HOST.example', 'username' => 'SECRET-USER']), 'secret_encrypted' => 'SECRET-PASSWORD-CIPHERTEXT'],
        ['group_key' => 'content', 'value_json' => json_encode(['perPage' => 12]), 'secret_encrypted' => null],
    ]);
}

it('serves identity, contact, languages and maintenance from the settings view', function () {
    v2Only($this);
    seedSettings();

    $site = $this->getJson('/api/v1/public/settings')->assertOk()->json();

    expect($site['identity']['siteName'])->toBe(['ar' => 'المكتب', 'en' => 'The Office', 'ku' => null, 'syr' => null])
        ->and($site['contact'])->toBe(['email' => 'info@example.gov.iq', 'phone' => '+964 1 000 0000', 'address' => ['ar' => 'بغداد', 'en' => null, 'ku' => null, 'syr' => null]])
        ->and($site['languages'])->toBe(['order' => ['en', 'ar', 'ku', 'syr'], 'enabled' => ['ar', 'en', 'ku']])
        ->and($site['maintenance'])->toBe(['enabled' => true, 'message' => 'صيانة', 'until' => '2026-12-02T10:00:00Z']);
});

it('never reads the email group or the SMTP secret, not even through the view', function () {
    v2Only($this);
    seedSettings();

    $all = json_encode($this->getJson('/api/v1/public/settings')->json());
    expect($all)->not->toContain('SECRET')->not->toContain('perPage');

    // The view itself has no email/content rows and no secret column.
    $rows = cms()->table('public_site_settings')->pluck('group_key')->sort()->values()->all();
    expect($rows)->toBe(['contact', 'identity', 'languages', 'maintenance'])
        ->and(array_keys((array) cms()->table('public_site_settings')->first()))->toBe(['group_key', 'value_json', 'updated_at']);
    // (On real MySQL the read-only user can't read cms_settings at all: tests/Integration.)
});

it('checks contact values and ignores bad ones', function () {
    v2Only($this);
    cms()->table('cms_settings')->insert(['group_key' => 'contact', 'value_json' => json_encode(['email' => 'not-an-email', 'phone' => 'call <script>', 'address' => ['ar' => '<b>x</b>']])]);

    $contact = $this->getJson('/api/v1/public/settings')->json('contact');

    expect($contact['email'])->toBeNull()->and($contact['phone'])->toBeNull()
        ->and($contact['address']['ar'])->toBe('<b>x</b>'); // plain text: the site renders it as text
});

it('rebuilds when a public settings group changes, not when the email group does', function () {
    v2Only($this);
    seedSettings();
    $fp = fn () => app(ChangeFingerprint::class)->compute($this->now);
    $before = $fp();

    cms()->table('cms_settings')->where('group_key', 'email')->update(['value_json' => '{"host":"other"}', 'secret_encrypted' => 'other']);
    expect($fp())->toBe($before);

    cms()->table('cms_settings')->where('group_key', 'maintenance')->update(['value_json' => '{"on":false}']);
    expect($fp())->not->toBe($before);
});

// ---------------------------------------------------------------- 4. SEO, programme, info pages

it('serves SEO defaults from the CMS; the share image (a media id) is null for now', function () {
    v2Only($this);
    cms()->table('seo_settings')->insert(['id' => 'default', 'title_template_json' => json_encode(['ar' => '{title} | {site}', 'en' => '{title} | {site}']),
        'description_json' => json_encode(['ar' => 'وصف']), 'share_image_id' => 'm_01abc', 'sitemap_excluded_json' => json_encode(['search', 'nope', 'privacy'])]);

    $seo = $this->getJson('/api/v1/public/settings')->json('seo');

    expect($seo)->toBe([
        'titleTemplate' => ['ar' => '{title} | {site}', 'en' => '{title} | {site}', 'ku' => null, 'syr' => null],
        'defaultDescription' => ['ar' => 'وصف', 'en' => null, 'ku' => null, 'syr' => null],
        'shareImage' => null,
        'sitemapExcluded' => ['search', 'privacy'],
    ]);
});

it('serves the live programme only, in order, with live committee slugs and public news', function () {
    v2Only($this);
    cmsContent('c_news', $this->now);
    cmsContent('c_draft', $this->now, ['status' => 'draft']);
    cms()->table('committees')->insert(['id' => 'cm_1']);
    cms()->table('committee_versions')->insert(['committee_id' => 'cm_1', 'version_type' => 'live', 'slug' => 'services-committee', 'formed_date' => '2026-01-01', 'art' => 'meeting']);
    cms()->table('programme_files')->insert([['id' => 'pf_b', 'sort_order' => 1, 'published_at' => ts($this->now)], ['id' => 'pf_a', 'sort_order' => 0, 'published_at' => ts($this->now)], ['id' => 'pf_draft', 'sort_order' => 2, 'published_at' => null]]);
    $a = cms()->table('programme_file_versions')->insertGetId(['programme_id' => 'pf_a', 'version_type' => 'live', 'slug' => 'digital', 'icon' => 'digital', 'stage' => 'underway', 'committee_id' => 'cm_1']);
    $b = cms()->table('programme_file_versions')->insertGetId(['programme_id' => 'pf_b', 'version_type' => 'live', 'slug' => 'services', 'icon' => 'bogus', 'stage' => 'planning', 'committee_id' => 'cm_gone']);
    cms()->table('programme_file_versions')->insert(['programme_id' => 'pf_draft', 'version_type' => 'draft', 'slug' => 'secret-plan', 'icon' => 'admin', 'stage' => 'planning']);
    cms()->table('programme_file_translations')->insert([['version_id' => $a, 'lang' => 'ar', 'title' => 'رقمي', 'goal' => 'هدف'], ['version_id' => $b, 'lang' => 'ar', 'title' => 'خدمات', 'goal' => 'هدف']]);
    cms()->table('programme_file_steps')->insert(['version_id' => $a, 'sort_order' => 0, 'text_ar' => 'خطوة', 'text_en' => 'Step', 'text_ku' => '', 'text_syr' => '']);
    cms()->table('programme_file_news')->insert([['version_id' => $a, 'content_id' => 'c_news', 'sort_order' => 0], ['version_id' => $a, 'content_id' => 'c_draft', 'sort_order' => 1]]);

    $files = $this->getJson('/api/v1/public/programme')->assertOk()->json('files');

    expect(array_column($files, 'id'))->toBe(['pf_a', 'pf_b'])
        ->and($files[0])->toMatchArray(['slug' => 'digital', 'icon' => 'digital', 'stage' => 'underway', 'committee' => 'services-committee', 'news' => ['c-news']])
        ->and($files[0]['steps'])->toBe([['ar' => 'خطوة', 'en' => 'Step', 'ku' => null, 'syr' => null]])
        ->and($files[1])->toMatchArray(['icon' => null, 'committee' => null])
        ->and(json_encode($files))->not->toContain('secret-plan');
});

it('serves the published info pages, whitelisted field by field', function () {
    v2Only($this);
    $doc = fn (string $key, ?array $live, array $draft = ['DRAFT' => true]) => cms()->table('info_documents')->insert(['doc_key' => $key, 'draft_json' => json_encode($draft), 'live_json' => $live === null ? null : json_encode($live)]);
    $doc('citizenPage', [
        'intro' => ['ar' => 'مقدمة'], 'conditions' => [['ar' => 'شرط'], ['ar' => '']], 'hackerField' => '<script>',
        'channels' => [
            ['key' => 'email', 'visible' => true, 'value' => 'citizen@example.gov.iq', 'note' => ['ar' => 'بريد']],
            ['key' => 'hotline', 'visible' => true, 'value' => 'javascript:alert(1)', 'note' => ['ar' => 'هاتف']],
            ['key' => 'whatsapp', 'visible' => false, 'value' => '+964 770 000 0000', 'note' => ['ar' => 'واتساب']],
            ['key' => 'evil', 'visible' => true, 'value' => 'x', 'note' => ['ar' => 'x']],
        ],
    ]);
    $doc('faq', [['id' => 'q1', 'topic' => 'site', 'q' => ['ar' => 'سؤال طويل'], 'a' => ['ar' => 'جواب']], ['id' => 'q2', 'topic' => 'bogus', 'q' => ['ar' => 'x'], 'a' => ['ar' => 'y']]]);
    $doc('mediaKit', ['intro' => ['ar' => 'م'], 'usage' => ['ar' => 'استخدام'], 'contact' => ['email' => 'media@example.gov.iq', 'phone' => '+964 1 000 0002', 'note' => []],
        'blocks' => [['id' => 'logo', 'title' => ['ar' => 'الشعار'], 'text' => [], 'mediaIds' => ['m_private_1']]]]);
    $doc('accessibility', null); // never published

    expect($this->getJson('/api/v1/public/info-pages')->json('pages'))->toBe(['media-kit']); // faq and citizen-page have their own paths
    $this->getJson('/api/v1/public/info-pages/faq')->assertNotFound();
    $this->getJson('/api/v1/public/info-pages/citizen-affairs')->assertNotFound();

    $citizen = $this->getJson('/api/v1/public/citizen-page')->assertOk()->json();
    expect($citizen['source'])->toBe('cms')
        ->and($citizen['channels'])->toBe([
            ['key' => 'email', 'value' => 'citizen@example.gov.iq', 'note' => ['ar' => 'بريد', 'en' => null, 'ku' => null, 'syr' => null]],
            ['key' => 'hotline', 'value' => null, 'note' => ['ar' => 'هاتف', 'en' => null, 'ku' => null, 'syr' => null]],
        ])
        ->and($citizen['conditions'])->toHaveCount(1)
        ->and(json_encode($citizen))->not->toContain('hackerField')->not->toContain('DRAFT');

    expect(array_column($this->getJson('/api/v1/public/faq')->json('items'), 'id'))->toBe(['q1']);
    expect($this->getJson('/api/v1/public/info-pages/media-kit')->json('blocks.0'))->toMatchArray(['id' => 'logo', 'files' => []]);
    $this->getJson('/api/v1/public/info-pages/accessibility')->assertNotFound();
});

// ---------------------------------------------------------------- 5. pictures: https URLs only, media ids null

it('returns https picture URLs, never other schemes, and null for media ids', function (string $art, ?string $artOut, ?string $src) {
    cmsContent('c_1', $this->now, ['art' => $art]);

    $item = $this->getJson('/api/v1/public/content/c-1')->assertOk()->json();

    expect($item['art'])->toBe($artOut)
        ->and($item['cover'])->toBe($src === null ? null : ['src' => $src, 'width' => null, 'height' => null]);
})->with([
    'placeholder name' => ['podium', 'podium', null],
    'https URL' => ['https://media.example.gov.iq/public/a.webp', null, 'https://media.example.gov.iq/public/a.webp'],
    'media id' => ['m_01kabc', null, null],
    'http URL' => ['http://media.example.gov.iq/a.webp', null, null],
    'javascript' => ['javascript:alert(1)', null, null],
    'data URL' => ['data:image/png;base64,AAAA', null, null],
    'protocol-relative' => ['//evil.example/a.png', null, null],
    'userinfo' => ['https://good@evil.example/a.png', null, null],
]);

it('gives people an https portrait or null', function () {
    cms()->table('people')->insert([
        ['id' => 'p_1', 'code' => 'P-1', 'kind' => 'minister', 'approved_snapshot_json' => json_encode(['name' => ['ar' => 'أ'], 'portrait' => 'https://media.example.gov.iq/public/p.jpg'])],
        ['id' => 'p_2', 'code' => 'P-2', 'kind' => 'minister', 'approved_snapshot_json' => json_encode(['name' => ['ar' => 'ب'], 'portrait' => 'm_01kxyz'])],
    ]);

    $people = collect($this->getJson('/api/v1/public/people')->json('people'))->keyBy('id');

    expect($people['p_1']['portrait'])->toBe(['src' => 'https://media.example.gov.iq/public/p.jpg', 'width' => null, 'height' => null])
        ->and($people['p_2']['portrait'])->toBeNull();
});

// ---------------------------------------------------------------- 6. noindex

it('returns noindex', function () {
    v2Only($this);
    cmsContent('c_hidden', $this->now, ['noindex' => true]);
    cmsContent('c_open', $this->now);

    $items = collect($this->getJson('/api/v1/public/content')->json('items'))->pluck('noindex', 'id');

    expect($items->all())->toEqual(['c_hidden' => true, 'c_open' => false]);
});

// ---------------------------------------------------------------- v1 fallbacks

it('on the original CMS schema, the v2 parts are simply empty', function () {
    if (! cmsV1()) {
        $this->markTestSkipped('Runs with CMS_TEST_SCHEMA=v1.');
    }
    cmsContent('c_1', $this->now);
    cmsTranslation('c_1', 'en', $this->now, ['status' => 'draft']);

    expect($this->getJson('/api/v1/public/programme')->assertOk()->json('files'))->toBe([])
        ->and($this->getJson('/api/v1/public/info-pages')->json('pages'))->toBe([])
        ->and($this->getJson('/api/v1/public/settings')->json('maintenance'))->toBe(['enabled' => false, 'message' => null, 'until' => null])
        ->and($this->getJson('/api/v1/public/content/c-1')->json())->texts->en->toBeNull()->noindex->toBeFalse();
    $this->artisan('site:check-cms-schema')->expectsOutputToContain('v2 features are off')->assertSuccessful();
    $this->artisan('site:check-cms-schema', ['--require-v2' => true])->assertFailed();
});

it('on the v2 schema, check-cms-schema reports everything readable', function () {
    v2Only($this);
    $this->artisan('site:check-cms-schema', ['--require-v2' => true])->expectsOutputToContain(cmsBelowV3() ? 'CMS schema v2' : 'CMS schema v3')->assertSuccessful();
    // DB used: the facade is referenced so static analysers keep the import.
    expect(DB::connection('cms')->getDriverName())->toBeString();
});
