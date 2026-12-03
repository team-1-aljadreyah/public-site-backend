<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;

/*
| One sample CMS state (sample content only), checked through every endpoint.
*/

beforeEach(function () {
    // Every endpoint here needs the build token (tests/Feature/ApiBasicsTest.php covers without it).
    config(['site.build_token' => TEST_BUILD_TOKEN]);
    $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN]);

    $this->now = Carbon::parse('2026-12-01 09:00:00', 'UTC');
    Carbon::setTestNow($this->now);
    $now = $this->now;

    cms()->table('categories')->insert([
        ['id' => 'cat_media', 'parent_id' => null, 'sort_order' => 0, 'active' => true],
        ['id' => 'cat_sub', 'parent_id' => 'cat_media', 'sort_order' => 0, 'active' => true],
    ]);
    cms()->table('category_translations')->insert([
        ['category_id' => 'cat_media', 'lang' => 'ar', 'name' => 'الإعلام', 'slug' => 'الإعلام'],
        ['category_id' => 'cat_media', 'lang' => 'en', 'name' => 'Media', 'slug' => 'media'],
    ]);
    cms()->table('tags')->insert(['id' => 'tag_a']);
    cms()->table('tag_translations')->insert([
        ['tag_id' => 'tag_a', 'lang' => 'ar', 'name' => 'وسم', 'slug' => 'وسم'],
        ['tag_id' => 'tag_a', 'lang' => 'en', 'name' => 'Tag', 'slug' => 'tag'],
    ]);

    // Published news with an English slug typed in the Arabic SEO field, approved English.
    cmsContent('c_news1', $now, ['category_id' => 'cat_sub', 'publish_at' => ts($now->copy()->subDays(1))]);
    cms()->table('content_translations')->where('content_id', 'c_news1')->where('lang', 'ar')->update([
        'seo_slug' => 'periodic-meeting', 'summary' => 'ملخص', 'seo_title' => 'عنوان SEO',
        'body_json' => '{"type":"doc","content":[{"type":"paragraph","content":[{"type":"text","text":"نص"}]}]}',
    ]);
    cmsTranslation('c_news1', 'en', $now, ['title' => 'Periodic meeting', 'summary' => 'Summary']);
    cmsTranslation('c_news1', 'ku', $now, ['status' => 'review', 'title' => 'NOT PUBLIC']);
    cms()->table('content_tags')->insert(['content_id' => 'c_news1', 'tag_id' => 'tag_a']);

    // A visit with fields stored as a plain Arabic string (as the CMS does), Arabic slug only.
    cmsContent('c_visit', $now, ['type' => 'visit', 'publish_at' => ts($now->copy()->subDays(2)),
        'fields_json' => '{"place":"بغداد","party":{"ar":"وفد","en":"A delegation"},"secretNote":"x"}']);
    cms()->table('content_translations')->where('content_id', 'c_visit')->update(['seo_slug' => 'زيارة']);

    // A decision with a document number, kind and file.
    cmsContent('c_dec', $now, ['type' => 'decision', 'publish_at' => ts($now->copy()->subDays(3)),
        'fields_json' => '{"docNo":"14 / 2026","docKind":"Directive"}',
        'files_json' => '[{"name":"decision.pdf","kind":"pdf","size":"240 KB"}]']);

    // An announcement ending in a week.
    cmsContent('c_ann', $now, ['type' => 'announcement', 'publish_at' => ts($now->copy()->subDays(4)),
        'expire_at' => ts($now->copy()->addWeek()), 'fields_json' => '{"level":"urgent"}']);

    // A statement with a ready Rumble video and Arabic captions.
    cms()->table('media_assets')->insert(['id' => 'm_vid', 'uuid' => 'u1', 'kind' => 'video', 'disk' => 'rumble',
        'original_filename' => 'Press conference', 'size_label' => 'Rumble', 'art' => 'podium', 'visibility' => 'public', 'uploaded_at' => ts($now)]);
    cms()->table('media_videos')->insert(['media_id' => 'm_vid', 'source_url' => 'https://rumble.com/vabc12-x.html',
        'embed_url' => 'https://rumble.com/embed/vabc12/', 'oembed_status' => 'ready',
        'transcript_ar' => 'نص الكلمة', 'transcript_en' => '', 'transcript_ku' => '', 'transcript_syr' => '']);
    cms()->table('media_captions')->insert(['media_id' => 'm_vid', 'lang' => 'ar',
        'vtt_content' => "WEBVTT\n\n00:00.000 --> 00:02.500\nمرحباً\n\n00:02.500 --> 00:05.000\n<b>شكراً</b>\n"]);
    cmsContent('c_stmt', $now, ['type' => 'statement', 'video_id' => 'm_vid', 'publish_at' => ts($now->copy()->subDays(5))]);

    // A statement whose video isn't resolved yet: no video.
    cms()->table('media_assets')->insert(['id' => 'm_pending', 'uuid' => 'u2', 'kind' => 'video', 'disk' => 'rumble',
        'original_filename' => 'x', 'size_label' => 'Rumble', 'art' => 'podium', 'visibility' => 'public', 'uploaded_at' => ts($now)]);
    cms()->table('media_videos')->insert(['media_id' => 'm_pending', 'source_url' => 'https://rumble.com/vzz-x.html',
        'oembed_status' => 'pending', 'transcript_ar' => '', 'transcript_en' => '', 'transcript_ku' => '', 'transcript_syr' => '']);
    cmsContent('c_stmt2', $now, ['type' => 'statement', 'video_id' => 'm_pending', 'publish_at' => ts($now->copy()->subDays(6))]);

    // Never public.
    cmsContent('c_draft', $now, ['status' => 'draft']);
    cmsContent('c_future', $now, ['status' => 'scheduled', 'publish_at' => ts($now->copy()->addDay())]);

    // People: one approved (with an email in the snapshot), one never approved.
    cms()->table('people')->insert([
        ['id' => 'p_ok', 'code' => 'P-AAA', 'kind' => 'minister', 'status' => 'draft', 'email' => 'x@example.test',
            'approved_snapshot_json' => json_encode(['kind' => 'minister', 'active' => true, 'email' => 'private@example.test',
                'name' => ['ar' => 'اسم', 'en' => 'Name', 'ku' => '', 'syr' => ''], 'bio' => ['ar' => 'سيرة'],
                'positions' => [['id' => 'pos_1', 'title' => ['ar' => 'منصب'], 'body' => ['ar' => ''], 'start' => '2025-01-01']]])],
        ['id' => 'p_new', 'code' => 'P-BBB', 'kind' => 'minister', 'status' => 'review', 'email' => null, 'approved_snapshot_json' => null],
    ]);
    cms()->table('content_people')->insert([
        ['content_id' => 'c_news1', 'person_id' => 'p_ok', 'role' => 'participant', 'sort_order' => 0],
        ['content_id' => 'c_news1', 'person_id' => 'p_new', 'role' => 'speaker', 'sort_order' => 1],
    ]);
});

afterEach(fn () => Carbon::setTestNow());

it('lists only visible content, newest first, with one stable slug each', function () {
    $items = $this->getJson('/api/v1/public/content')->assertOk()->json('items');

    expect(array_column($items, 'id'))->toBe(['c_news1', 'c_visit', 'c_dec', 'c_ann', 'c_stmt', 'c_stmt2'])
        ->and(array_column($items, 'slug'))->toBe(['periodic-meeting', 'c-visit', 'c-dec', 'c-ann', 'c-stmt', 'c-stmt2'])
        ->and(array_column($items, 'section'))->toBe(['news', 'visits', 'decisions', 'announcements', 'statements', 'statements']);
});

it('filters by CMS type and rejects unknown types with the error shape', function () {
    expect(array_column($this->getJson('/api/v1/public/content?type=statement')->json('items'), 'id'))->toBe(['c_stmt', 'c_stmt2']);

    $this->getJson('/api/v1/public/content?type=statements')->assertStatus(422)
        ->assertExactJson(['message' => 'Validation failed.', 'code' => 'VALIDATION', 'errors' => ['type' => 'The selected type is invalid.']]);
});

it('returns all four languages, null where a translation is not approved', function () {
    $item = collect($this->getJson('/api/v1/public/content')->json('items'))->firstWhere('id', 'c_news1');

    expect(array_map(fn ($t) => $t['title'] ?? null, $item['texts']))->toBe(['ar' => 'خبر تجريبي', 'en' => 'Periodic meeting', 'ku' => null, 'syr' => null])
        ->and($item['texts']['ar']['summary'])->toBe('ملخص')
        ->and($item['texts']['en']['summary'])->toBe('Summary')
        ->and($item['texts']['ar'])->not->toHaveKey('body')        // lists never carry bodies
        ->and($item['publishAt'])->toBe('2026-11-30T09:00:00Z')
        ->and($item['categoryId'])->toBe('cat_sub')
        ->and($item['tags'])->toBe(['tag_a'])
        ->and(json_encode($item))->not->toContain('NOT PUBLIC');
});

it('normalises per-type fields from the free-form CMS data', function () {
    $byId = collect($this->getJson('/api/v1/public/content')->json('items'))->keyBy('id');

    expect($byId['c_visit']['fields'])->toBe([
        'place' => ['ar' => 'بغداد', 'en' => null, 'ku' => null, 'syr' => null],
        'party' => ['ar' => 'وفد', 'en' => 'A delegation', 'ku' => null, 'syr' => null],
    ])
        ->and($byId['c_dec']['fields'])->toBe(['doc' => ['no' => '14 / 2026', 'kind' => 'directive', 'issued' => null]])
        ->and($byId['c_dec']['files'])->toBe([['name' => 'decision.pdf', 'kind' => 'pdf', 'size' => '240 KB', 'url' => null]])
        ->and($byId['c_ann']['fields'])->toBe(['level' => 'urgent', 'until' => '2026-12-08T09:00:00Z'])
        ->and($byId['c_news1']['fields'])->toBe([]);
});

it('returns one item by slug with body, SEO, approved people only and its video', function () {
    $item = $this->getJson('/api/v1/public/content/periodic-meeting')->assertOk()->json();

    expect($item['texts']['ar']['body'])->toBe('<p>نص</p>')
        ->and($item['texts']['en']['body'])->toBeString()
        ->and($item['texts']['ku'])->toBeNull()
        ->and($item['texts']['ar']['seo'])->toBe(['slug' => 'periodic-meeting', 'title' => 'عنوان SEO', 'description' => ''])
        ->and($item['texts']['en']['seo']['title'])->toBe('')
        ->and($item['people'])->toBe([['personId' => 'p_ok', 'role' => 'participant']])
        ->and($item['photos'])->toBe([])
        ->and($item)->not->toHaveKeys(['status', 'author', 'translations', 'comments'])
        ->and($item['video'])->toBeNull();

    $stmt = $this->getJson('/api/v1/public/content/c-stmt')->assertOk()->json();
    expect($stmt['video']['platform'])->toBe('rumble')
        ->and($stmt['video']['rumbleId'])->toBe('vabc12')
        ->and($stmt['video']['url'])->toBe('https://rumble.com/vabc12-x.html')
        ->and($stmt['video']['embedUrl'])->toBe('https://rumble.com/embed/vabc12/')
        ->and($stmt['video']['captions']['ar'])->toBe([
            ['from' => 0, 'to' => 2.5, 'text' => 'مرحباً'],
            ['from' => 2.5, 'to' => 5, 'text' => 'شكراً'],
        ])
        ->and($stmt['video']['captions']['en'])->toBeNull();

    expect($this->getJson('/api/v1/public/content/c-stmt2')->json('video'))->toBeNull();
});

it('answers 404 for drafts, scheduled items and unknown slugs', function (string $slug) {
    $this->getJson("/api/v1/public/content/{$slug}")->assertNotFound()->assertJson(['code' => 'NOT_FOUND']);
})->with(['c-draft', 'c-future', 'nothing-here']);

it('gives a colliding slug a suffix on the newer item only', function () {
    cmsContent('c_other_9zz001', $this->now, ['type' => 'activity', 'publish_at' => ts($this->now->copy()->subHour())]);
    cms()->table('content_translations')->where('content_id', 'c_other_9zz001')->update(['seo_slug' => 'periodic-meeting']);

    $slugs = collect($this->getJson('/api/v1/public/content')->json('items'))->pluck('slug', 'id');

    expect($slugs['c_news1'])->toBe('periodic-meeting')
        ->and($slugs['c_other_9zz001'])->toBe('periodic-meeting-9zz001');
});

it('lists only videos not attached to an item (an attached one comes with its item)', function () {
    expect($this->getJson('/api/v1/public/videos')->assertOk()->json('videos'))->toBe([]);

    $video = $this->getJson('/api/v1/public/content/c-stmt')->assertOk()->json('video');
    expect($video)->toMatchArray(['id' => 'm_vid', 'platform' => 'rumble'])
        ->and($video['transcript'])->toBe(['ar' => 'نص الكلمة', 'en' => null, 'ku' => null, 'syr' => null]);
});

it('shows people from the approved snapshot only, without email', function () {
    $people = $this->getJson('/api/v1/public/people')->assertOk()->json('people');

    expect($people)->toHaveCount(1)
        ->and($people[0])->toMatchArray(['id' => 'p_ok', 'code' => 'P-AAA', 'kind' => 'minister', 'active' => true, 'website' => null])
        ->and($people[0]['name'])->toBe(['ar' => 'اسم', 'en' => 'Name', 'ku' => null, 'syr' => null])
        ->and($people[0]['positions'][0])->toBe([
            'title' => ['ar' => 'منصب', 'en' => null, 'ku' => null, 'syr' => null],
            'body' => ['ar' => '', 'en' => null, 'ku' => null, 'syr' => null],
            'start' => '2025-01-01', 'end' => null,
        ])
        ->and(json_encode($people))->not->toContain('example.test');
});

it('returns live committees with only visible linked news', function () {
    cms()->table('committees')->insert(['id' => 'cm_1', 'published_at' => ts($this->now)]);
    $draft = cms()->table('committee_versions')->insertGetId(['committee_id' => 'cm_1', 'version_type' => 'draft', 'slug' => 'draft-slug', 'formed_date' => '2026-01-01', 'art' => 'meeting']);
    $live = cms()->table('committee_versions')->insertGetId(['committee_id' => 'cm_1', 'version_type' => 'live', 'slug' => 'projects', 'status' => 'active', 'formed_date' => '2026-02-01', 'art' => 'meeting']);
    cms()->table('committee_translations')->insert([
        ['version_id' => $live, 'lang' => 'ar', 'name' => 'لجنة', 'task' => 'مهمة'],
        ['version_id' => $draft, 'lang' => 'ar', 'name' => 'مسودة', 'task' => 'مسودة'],
    ]);
    cms()->table('committee_duties')->insert(['version_id' => $live, 'sort_order' => 0, 'text_ar' => 'واجب', 'text_en' => 'Duty', 'text_ku' => '', 'text_syr' => '']);
    cms()->table('committee_members')->insert(['version_id' => $live, 'sort_order' => 0, 'title_ar' => 'رئيس اللجنة', 'title_en' => '', 'title_ku' => '', 'title_syr' => '']);
    cms()->table('committee_news')->insert([
        ['version_id' => $live, 'content_id' => 'c_news1', 'sort_order' => 0],
        ['version_id' => $live, 'content_id' => 'c_draft', 'sort_order' => 1],
    ]);

    $committees = $this->getJson('/api/v1/public/committees')->assertOk()->json('committees');

    expect($committees)->toHaveCount(1)
        ->and($committees[0])->toMatchArray(['id' => 'cm_1', 'slug' => 'projects', 'status' => 'active', 'formed' => '2026-02-01', 'news' => ['periodic-meeting']])
        ->and($committees[0]['duties'])->toBe([['ar' => 'واجب', 'en' => 'Duty', 'ku' => null, 'syr' => null]])
        ->and($committees[0]['members'][0]['ar'])->toBe('رئيس اللجنة')
        ->and(json_encode($committees))->not->toContain('مسودة');
});

it('resolves the live homepage: windows, picks, fill by type and category, and links', function () {
    $draftV = cms()->table('homepage_versions')->insertGetId(['version_type' => 'draft']);
    $liveV = cms()->table('homepage_versions')->insertGetId(['version_type' => 'live', 'published_at' => ts($this->now)]);
    $block = fn (array $b) => cms()->table('homepage_blocks')->insertGetId([...['version_id' => $liveV, 'enabled' => true, 'title_ar' => 'عنوان'], ...$b]);

    $hero = $block(['block_uid' => 'b1', 'kind' => 'hero', 'sort_order' => 0]);
    $latest = $block(['block_uid' => 'b4', 'kind' => 'latestNews', 'sort_order' => 1, 'item_count' => 3, 'source_types_json' => '["news","visit","decision"]']);
    $cat = $block(['block_uid' => 'b3', 'kind' => 'highlights', 'sort_order' => 2, 'item_count' => 4, 'source_types_json' => '["news"]', 'source_category_id' => 'cat_media']);
    $block(['block_uid' => 'b5', 'kind' => 'announcements', 'sort_order' => 3, 'item_count' => 3, 'source_types_json' => '["announcement"]', 'start_date' => '2026-12-02']);
    $block(['block_uid' => 'b8', 'kind' => 'newsletter', 'sort_order' => 4, 'enabled' => false]);
    $links = $block(['block_uid' => 'b2', 'kind' => 'quickCards', 'sort_order' => 5]);
    cms()->table('homepage_blocks')->insert(['version_id' => $draftV, 'block_uid' => 'b1', 'kind' => 'hero', 'title_ar' => 'DRAFT']);

    cms()->table('homepage_block_items')->insert([
        ['block_id' => $hero, 'item_kind' => 'slide', 'sort_order' => 0, 'content_id' => 'c_visit', 'art' => 'river', 'payload_json' => null],
        ['block_id' => $hero, 'item_kind' => 'slide', 'sort_order' => 1, 'content_id' => 'c_draft', 'art' => 'arches', 'payload_json' => null],
        ['block_id' => $latest, 'item_kind' => 'picked', 'sort_order' => 0, 'content_id' => 'c_dec', 'art' => null, 'payload_json' => null],
        ['block_id' => $latest, 'item_kind' => 'picked', 'sort_order' => 1, 'content_id' => 'c_future', 'art' => null, 'payload_json' => null],
        ['block_id' => $links, 'item_kind' => 'link', 'sort_order' => 0, 'content_id' => null, 'art' => null,
            'payload_json' => '{"id":"l1","label":{"ar":"الأخبار","en":"News"},"target":{"kind":"section","section":"news"}}'],
        ['block_id' => $links, 'item_kind' => 'link', 'sort_order' => 1, 'content_id' => null, 'art' => null,
            'payload_json' => '{"id":"l2","label":{"ar":"خبر"},"target":{"kind":"content","id":"c_draft"}}'],
    ]);

    $blocks = collect($this->getJson('/api/v1/public/homepage')->assertOk()->json('blocks'))->keyBy('id');

    expect($blocks->keys()->all())->toBe(['b1', 'b4', 'b3', 'b2'])   // b5 starts tomorrow, b8 disabled
        ->and($blocks['b1']['slides'])->toBe([['slug' => 'c-visit', 'art' => 'river', 'image' => null]])
        ->and($blocks['b4']['items']['ar'])->toBe(['c-dec', 'periodic-meeting', 'c-visit'])
        ->and($blocks['b4']['items']['en'])->toBe(['periodic-meeting'])  // only items public in English
        ->and($blocks['b3']['items']['ar'])->toBe(['periodic-meeting'])  // news in cat_media or its sub-category
        ->and($blocks['b2']['links'])->toBe([['id' => 'l1', 'label' => ['ar' => 'الأخبار', 'en' => 'News', 'ku' => null, 'syr' => null], 'text' => ['ar' => '', 'en' => null, 'ku' => null, 'syr' => null], 'kind' => 'section', 'href' => '/news']])
        ->and(json_encode($blocks))->not->toContain('DRAFT');
});

it('builds the site bundle: settings, SEO, redirects, live menus with resolved links, taxonomy', function () {
    cms()->table('menus')->insert(['key' => 'main']);
    cms()->table('menu_versions')->insert([
        ['menu_key' => 'main', 'version_type' => 'live', 'snapshot_json' => json_encode([
            ['id' => 'm1', 'label' => ['ar' => 'الرئيسية'], 'target' => ['kind' => 'section', 'section' => 'home']],
            ['id' => 'm2', 'label' => ['ar' => 'خبر'], 'target' => ['kind' => 'content', 'id' => 'c_news1'], 'children' => [
                ['id' => 'm3', 'label' => ['ar' => 'مسودة'], 'target' => ['kind' => 'content', 'id' => 'c_draft']],
                ['id' => 'm4', 'label' => ['ar' => 'رابط'], 'target' => ['kind' => 'url', 'url' => 'https://example.gov.iq']],
            ]],
        ])],
        ['menu_key' => 'main', 'version_type' => 'draft', 'snapshot_json' => '[{"id":"x","label":{"ar":"DRAFT"},"target":{"kind":"section","section":"news"}}]'],
    ]);

    $site = $this->getJson('/api/v1/public/settings')->assertOk()->json();
    $menus = $this->getJson('/api/v1/public/menus')->assertOk()->json('menus');

    // Settings/SEO/redirects come from the CMS (tests/Feature/CmsV2Test.php); empty CMS = defaults.
    expect($site['maintenance'])->toBe(['enabled' => false, 'message' => null, 'until' => null])
        ->and($site['staffEmailUrl'])->toBeNull()
        ->and($site['seo']['shareImage'])->toBeNull()
        ->and($site['redirects'])->toBe([])
        ->and($site['social'])->toBe([])
        ->and($site)->not->toHaveKey('channels')
        ->and($site)->not->toHaveKey('menus')
        ->and($menus['main'][0])->toMatchArray(['id' => 'm1', 'kind' => 'section', 'href' => '/'])
        ->and($menus['main'][1])->toMatchArray(['href' => '/news/periodic-meeting', 'contentSlug' => 'periodic-meeting'])
        ->and(array_column($menus['main'][1]['children'], 'id'))->toBe(['m4'])
        ->and($menus['footer'])->toBe([])
        ->and(array_column($site['categories'], 'id'))->toBe(['cat_media', 'cat_news', 'cat_sub']) // top level first, then sub-categories
        ->and($site['categories'][0]['name'])->toBe(['ar' => 'الإعلام', 'en' => 'Media', 'ku' => null, 'syr' => null])
        ->and($site['tags'][0])->toBe(['id' => 'tag_a', 'name' => ['ar' => 'وسم', 'en' => 'Tag', 'ku' => null, 'syr' => null], 'slug' => ['ar' => 'وسم', 'en' => 'tag', 'ku' => null, 'syr' => null]])
        ->and(json_encode([$site, $menus]))->not->toContain('DRAFT');
});

it('serves the content files, and 404s for unknown pages', function () {
    $this->getJson('/api/v1/public/albums')->assertOk()->assertExactJson(['albums' => []]);
    $this->getJson('/api/v1/public/downloads')->assertOk()->assertJsonStructure(['categories', 'topics', 'files']);
    $this->getJson('/api/v1/public/programme')->assertOk()->assertExactJson(['files' => []]);
    $this->getJson('/api/v1/public/info-pages')->assertOk()->assertExactJson(['pages' => []]);
    $this->getJson('/api/v1/public/info-pages/about')->assertNotFound()->assertJson(['code' => 'NOT_FOUND']);
    $this->getJson('/api/v1/public/info-pages/..%2Fsettings')->assertNotFound();
});
