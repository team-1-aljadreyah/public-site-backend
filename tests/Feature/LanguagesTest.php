<?php

declare(strict_types=1);

use App\Modules\Deploy\ChangeFingerprint;
use App\Modules\PublicApi\ContentRepository;
use Illuminate\Support\Carbon;

/*
| Per-item languages: an item is on a language's site only if it has a public translation with a
| title in that language (Arabic always). Sample content only.
|
|   c_both  Arabic + English (approved)          → ar, en
|   c_all   Arabic + English + Kurdish + Syriac   → ar, en, ku, syr
|   c_ar    Arabic only, plus a Kurdish draft, a Syriac translation in review and an approved
|           English translation without a title  → ar
*/

beforeEach(function () {
    config(['site.build_token' => TEST_BUILD_TOKEN]);
    $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN]);
    $this->now = Carbon::parse('2026-12-10 09:00:00', 'UTC');
    Carbon::setTestNow($this->now);
    $now = $this->now;

    cmsContent('c_both', $now->copy()->subHours(3));
    cms()->table('content_translations')->where('content_id', 'c_both')->update(['seo_slug' => 'both-langs']);
    cmsTranslation('c_both', 'en', $now, ['title' => 'Both']);

    cmsContent('c_all', $now->copy()->subHours(2));
    cms()->table('content_translations')->where('content_id', 'c_all')->update(['seo_slug' => 'all-langs']);
    foreach (['en', 'ku', 'syr'] as $lang) {
        cmsTranslation('c_all', $lang, $now, ['title' => "All {$lang}"]);
    }

    cmsContent('c_ar', $now->copy()->subHour());
    cms()->table('content_translations')->where('content_id', 'c_ar')->update(['seo_slug' => 'arabic-only']);
    cmsTranslation('c_ar', 'ku', $now, ['status' => 'draft', 'published_at' => null, 'title' => 'DRAFT-KU']);
    cmsTranslation('c_ar', 'syr', $now, ['status' => 'review', 'published_at' => null, 'title' => 'REVIEW-SYR']);
    cmsTranslation('c_ar', 'en', $now, ['title' => '   ']);
});

afterEach(fn () => Carbon::setTestNow());

function slugsOf(array $items): array
{
    return array_column($items, 'slug');
}

it('lists every item without lang (as before), each with the languages it is available in', function () {
    $items = collect($this->getJson('/api/v1/public/content')->assertOk()->json('items'))->keyBy('id');

    expect($items->keys()->all())->toBe(['c_ar', 'c_all', 'c_both'])
        ->and($items['c_both']['languages'])->toBe(['ar', 'en'])
        ->and($items['c_all']['languages'])->toBe(['ar', 'en', 'ku', 'syr'])
        // A draft, a translation in review and an approved one without a title don't count.
        ->and($items['c_ar']['languages'])->toBe(['ar'])
        ->and($items['c_ar']['texts'])->toMatchArray(['en' => null, 'ku' => null, 'syr' => null])
        ->and(json_encode($items->all()))->not->toContain('DRAFT-KU')->not->toContain('REVIEW-SYR');
});

it('with lang, lists only the items available in that language, and pages and totals count only those', function () {
    $list = fn (string $q) => $this->getJson('/api/v1/public/content'.$q)->assertOk();

    // Arabic and English only: never on the Kurdish or Syriac lists.
    expect(slugsOf($list('?lang=ku')->json('items')))->toBe(['all-langs'])
        ->and(slugsOf($list('?lang=syr')->json('items')))->toBe(['all-langs'])
        ->and(slugsOf($list('?lang=en')->json('items')))->toBe(['all-langs', 'both-langs'])
        ->and(slugsOf($list('?lang=ar')->json('items')))->toBe(['arabic-only', 'all-langs', 'both-langs'])
        ->and($list('?lang=ku')->json())->toMatchArray(['total' => 1, 'pages' => 1, 'page' => 1])
        ->and($list('?lang=en&type=news&page=1')->json('total'))->toBe(2)
        ->and($list('')->json('total'))->toBe(3);
});

it('filters announcements by language too', function () {
    cmsContent('c_ann', $this->now->copy()->subMinutes(30), ['type' => 'announcement']);
    cmsTranslation('c_ann', 'en', $this->now, ['content_type' => 'announcement', 'title' => 'Notice']);

    expect(array_column($this->getJson('/api/v1/public/announcements?lang=en')->assertOk()->json('items'), 'id'))->toBe(['c_ann'])
        ->and($this->getJson('/api/v1/public/announcements?lang=ku')->assertOk()->json('items'))->toBe([])
        ->and($this->getJson('/api/v1/public/announcements?lang=ku')->json('total'))->toBe(0);
});

it('answers 404 for an item asked for in a language it is not available in', function () {
    $this->getJson('/api/v1/public/content/both-langs?lang=ku')->assertNotFound();
    $this->getJson('/api/v1/public/content/both-langs?lang=syr')->assertNotFound();
    $this->getJson('/api/v1/public/content/arabic-only?lang=en')->assertNotFound(); // approved, but no title

    expect($this->getJson('/api/v1/public/content/both-langs?lang=en')->assertOk()->json('languages'))->toBe(['ar', 'en'])
        ->and($this->getJson('/api/v1/public/content/both-langs?lang=ar')->assertOk()->json('texts.en.title'))->toBe('Both')
        ->and($this->getJson('/api/v1/public/content/both-langs')->assertOk()->json('languages'))->toBe(['ar', 'en']);
});

it('accepts only ar, en, ku and syr for lang (422 otherwise), on every endpoint that takes it', function (string $path) {
    foreach (['?lang=fr', '?lang=', '?lang=AR', '?lang[]=ku', '?lang=ku%00', '?lang=%20ku', '?lang=ku%09', '?lang=ar,en', '?lang=%3Cscript%3E'] as $bad) {
        $this->getJson($path.$bad)->assertStatus(422)->assertJsonPath('code', 'VALIDATION');
    }
    $this->getJson($path.'?lang=ku')->assertStatus($path === '/api/v1/public/content/both-langs' ? 404 : 200);
})->with([
    '/api/v1/public/content', '/api/v1/public/announcements', '/api/v1/public/videos', '/api/v1/public/homepage',
    '/api/v1/public/menus', '/api/v1/public/committees', '/api/v1/public/programme', '/api/v1/public/content/both-langs',
]);

it('still needs the build token with lang', function (string $path) {
    $this->withHeaders(['X-Build-Token' => ''])->getJson($path.'?lang=ku')->assertStatus(401);
})->with(['/api/v1/public/content', '/api/v1/public/content/all-langs', '/api/v1/public/homepage', '/api/v1/public/menus', '/api/v1/public/videos']);

it('keeps a re-edited translation in its language through its approved snapshot, never through the draft', function () {
    if (cmsV1()) {
        $this->markTestSkipped('Translation snapshots are CMS v2.');
    }
    cmsContent('c_edit', $this->now->copy()->subMinutes(10));
    cms()->table('content_translations')->where('content_id', 'c_edit')->update(['seo_slug' => 'being-edited']);
    // Kurdish: approved before, now back in review with a new draft; the last approved text stays live.
    cmsTranslation('c_edit', 'ku', $this->now, ['status' => 'review', 'published_at' => null, 'title' => 'NEW-DRAFT',
        'live' => true, 'live_snapshot_json' => json_encode(['title' => 'Approved KU', 'summary' => '', 'body' => null])]);
    // Syriac: re-edited, but its approved snapshot has no title: not in Syriac.
    cmsTranslation('c_edit', 'syr', $this->now, ['status' => 'draft', 'published_at' => null, 'title' => 'Draft title',
        'live' => true, 'live_snapshot_json' => json_encode(['title' => '', 'summary' => ''])]);

    $item = $this->getJson('/api/v1/public/content/being-edited?lang=ku')->assertOk()->json();

    expect($item['languages'])->toBe(['ar', 'ku'])
        ->and($item['texts']['ku']['title'])->toBe('Approved KU')
        ->and(json_encode($item))->not->toContain('NEW-DRAFT')
        ->and(slugsOf($this->getJson('/api/v1/public/content?lang=ku')->json('items')))->toContain('being-edited');
    $this->getJson('/api/v1/public/content/being-edited?lang=syr')->assertNotFound();
});

it('drops homepage picks, slides and content links not available in the language asked for', function () {
    $live = cms()->table('homepage_versions')->insertGetId(['version_type' => 'live', 'published_at' => ts($this->now)]);
    $block = fn (array $b) => cms()->table('homepage_blocks')->insertGetId([...['version_id' => $live, 'enabled' => true, 'title_ar' => 'عنوان'], ...$b]);
    $hero = $block(['block_uid' => 'hero', 'kind' => 'hero', 'sort_order' => 0]);
    $ticker = $block(['block_uid' => 'ticker', 'kind' => 'ticker', 'sort_order' => 1, 'item_count' => 5, 'source_types_json' => '[]']);
    $cards = $block(['block_uid' => 'cards', 'kind' => 'quickCards', 'sort_order' => 2]);
    $card = fn (string $id, string $content) => ['block_id' => $cards, 'item_kind' => 'link', 'sort_order' => 0, 'content_id' => null, 'art' => null,
        'payload_json' => json_encode(['id' => $id, 'label' => ['ar' => 'رابط'], 'target' => ['kind' => 'content', 'id' => $content]])];
    cms()->table('homepage_block_items')->insert([
        ['block_id' => $hero, 'item_kind' => 'slide', 'sort_order' => 0, 'content_id' => 'c_both', 'art' => 'river', 'payload_json' => null],
        ['block_id' => $hero, 'item_kind' => 'slide', 'sort_order' => 1, 'content_id' => 'c_all', 'art' => 'river', 'payload_json' => null],
        ['block_id' => $ticker, 'item_kind' => 'picked', 'sort_order' => 0, 'content_id' => 'c_both', 'art' => null, 'payload_json' => null],
        ['block_id' => $ticker, 'item_kind' => 'picked', 'sort_order' => 1, 'content_id' => 'c_all', 'art' => null, 'payload_json' => null],
        $card('k1', 'c_both'),
        $card('k2', 'c_all'),
    ]);
    $blocks = fn (string $q) => collect($this->getJson('/api/v1/public/homepage'.$q)->assertOk()->json('blocks'))->keyBy('id');

    $all = $blocks('');
    $ku = $blocks('?lang=ku');

    // Without lang: everything, each with its languages; the ticker is per language.
    expect($all['hero']['slides'])->toHaveCount(2)
        ->and($all['hero']['slides'][0])->toMatchArray(['slug' => 'both-langs', 'languages' => ['ar', 'en']])
        ->and($all['cards']['links'][0])->toMatchArray(['contentSlug' => 'both-langs', 'languages' => ['ar', 'en']])
        ->and($all['ticker']['items']['ku'])->toBe(['all-langs'])
        ->and($all['ticker']['items']['en'])->toBe(['both-langs', 'all-langs'])
        // Kurdish view: the Arabic/English item is gone everywhere.
        ->and(array_column($ku['hero']['slides'], 'slug'))->toBe(['all-langs'])
        ->and(array_column($ku['cards']['links'], 'contentSlug'))->toBe(['all-langs'])
        ->and($ku['ticker']['items']['ku'])->toBe(['all-langs'])
        ->and(array_column($blocks('?lang=en')['hero']['slides'], 'slug'))->toBe(['both-langs', 'all-langs']);
});

it('drops menu links to items not available in the language asked for', function () {
    cms()->table('menu_versions')->insert(['menu_key' => 'main', 'version_type' => 'live', 'snapshot_json' => json_encode([
        ['id' => 'm1', 'label' => ['ar' => 'خبر'], 'target' => ['kind' => 'content', 'id' => 'c_both']],
        ['id' => 'm2', 'label' => ['ar' => 'أخبار'], 'target' => ['kind' => 'section', 'section' => 'news'], 'children' => [
            ['id' => 'm3', 'label' => ['ar' => 'خبر'], 'target' => ['kind' => 'content', 'id' => 'c_both']],
            ['id' => 'm4', 'label' => ['ar' => 'خبر'], 'target' => ['kind' => 'content', 'id' => 'c_all']],
        ]],
    ])]);

    $all = $this->getJson('/api/v1/public/menus')->assertOk()->json('menus.main');
    $ku = $this->getJson('/api/v1/public/menus?lang=ku')->assertOk()->json('menus.main');

    expect(array_column($all, 'id'))->toBe(['m1', 'm2'])
        ->and($all[0]['languages'])->toBe(['ar', 'en'])
        ->and(array_column($ku, 'id'))->toBe(['m2']) // sections stay
        ->and(array_column($ku[0]['children'], 'id'))->toBe(['m4']);
});

it('drops committee and programme news not available in the language asked for', function () {
    if (cmsV1()) {
        $this->markTestSkipped('Programme files are CMS v2.');
    }
    cms()->table('committees')->insert(['id' => 'cm_1']);
    $cv = cms()->table('committee_versions')->insertGetId(['committee_id' => 'cm_1', 'version_type' => 'live', 'slug' => 'services', 'formed_date' => '2026-01-01', 'art' => 'meeting']);
    cms()->table('committee_news')->insert([['version_id' => $cv, 'content_id' => 'c_both', 'sort_order' => 0], ['version_id' => $cv, 'content_id' => 'c_all', 'sort_order' => 1]]);
    cms()->table('programme_files')->insert(['id' => 'pf_1', 'sort_order' => 0, 'published_at' => ts($this->now)]);
    $pv = cms()->table('programme_file_versions')->insertGetId(['programme_id' => 'pf_1', 'version_type' => 'live', 'slug' => 'health', 'icon' => 'health', 'stage' => 'planning']);
    cms()->table('programme_file_news')->insert([['version_id' => $pv, 'content_id' => 'c_both', 'sort_order' => 0], ['version_id' => $pv, 'content_id' => 'c_all', 'sort_order' => 1]]);

    $committee = $this->getJson('/api/v1/public/committees')->assertOk()->json('committees.0');
    $file = $this->getJson('/api/v1/public/programme')->assertOk()->json('files.0');

    expect($committee['news'])->toBe(['both-langs', 'all-langs'])
        ->and($committee['newsLinks'][0])->toBe(['slug' => 'both-langs', 'languages' => ['ar', 'en']])
        ->and($this->getJson('/api/v1/public/committees?lang=ku')->json('committees.0.news'))->toBe(['all-langs'])
        ->and($file['newsLinks'][1])->toBe(['slug' => 'all-langs', 'languages' => ['ar', 'en', 'ku', 'syr']])
        ->and($this->getJson('/api/v1/public/programme?lang=ku')->json('files.0.news'))->toBe(['all-langs'])
        ->and($this->getJson('/api/v1/public/programme?lang=syr')->json('files.0.newsLinks'))->toBe([['slug' => 'all-langs', 'languages' => ['ar', 'en', 'ku', 'syr']]]);
});

it('lists each item in the sitemap only under its languages, with hreflang for those only', function () {
    config(['site.public_url' => 'https://mp.ama8.uk']);
    if (! cmsV1()) {
        cms()->table('cms_settings')->insert(['group_key' => 'languages', 'value_json' => json_encode(['order' => ['ar', 'en', 'ku', 'syr'], 'enabled' => ['ar', 'en', 'ku', 'syr']]), 'secret_encrypted' => null]);
    }
    $xml = new SimpleXMLElement($this->get('/api/v1/public/sitemap.xml')->assertOk()->getContent());
    $xml->registerXPathNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
    $xml->registerXPathNamespace('x', 'http://www.w3.org/1999/xhtml');
    $locs = array_map('strval', $xml->xpath('//s:url/s:loc'));
    $hreflangs = fn (string $loc): array => array_map('strval', $xml->xpath('//s:url[s:loc="'.$loc.'"]/x:link/@hreflang'));
    $news = fn (string $lang, string $slug): string => "https://mp.ama8.uk/{$lang}/news/{$slug}";

    // Arabic + English item: never in the Kurdish (or Syriac) sitemap; the Arabic-only item only in Arabic.
    expect($locs)->not->toContain($news('ku', 'both-langs'))->not->toContain($news('syr', 'both-langs'))
        ->not->toContain($news('en', 'arabic-only'))->not->toContain($news('ku', 'arabic-only'))
        ->toContain($news('ar', 'arabic-only'))->toContain($news('ar', 'both-langs'));

    if (cmsV1()) {
        return; // v1 has no language settings: only Arabic is enabled
    }
    expect($locs)->toContain($news('en', 'both-langs'))->toContain($news('ku', 'all-langs'))->toContain($news('syr', 'all-langs'))
        // hreflang only for the item's own languages (Syriac has no ISO 639-1 code, so never an hreflang).
        ->and($hreflangs($news('en', 'both-langs')))->toBe(['ar-IQ', 'en', 'x-default'])
        ->and($hreflangs($news('ar', 'both-langs')))->toBe(['ar-IQ', 'en', 'x-default'])
        ->and($hreflangs($news('ku', 'all-langs')))->toBe(['ar-IQ', 'en', 'ku', 'x-default'])
        ->and($hreflangs($news('ar', 'arabic-only')))->toBe([]);
});

it('triggers a rebuild when a translation is approved or withdrawn', function () {
    $fingerprint = fn (): string => app(ChangeFingerprint::class)->compute($this->now);
    $start = $fingerprint();

    // Kurdish approved: c_both appears in Kurdish.
    cmsTranslation('c_both', 'ku', $this->now, ['title' => 'KU']);
    $approved = $fingerprint();
    expect($approved)->not->toBe($start);
    expect(slugsOf($this->getJson('/api/v1/public/content?lang=ku')->json('items')))->toContain('both-langs');

    // Withdrawn: it disappears from Kurdish again.
    cms()->table('content_translations')->where(['content_id' => 'c_both', 'lang' => 'ku'])->update(['status' => 'withdrawn']);
    app()->forgetScopedInstances(); // a new request (the test reuses the same app)
    expect($fingerprint())->not->toBe($approved)->toBe($start)
        ->and(app(ContentRepository::class)->index($this->now)['c_both']['langs'])->toBe(['ar', 'en']);
});
