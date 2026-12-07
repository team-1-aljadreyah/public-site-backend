<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    config([
        'site.build_token' => TEST_BUILD_TOKEN,
        'site.public_url' => 'https://mp.ama8.uk',
        'site.robots_allow' => true,
        'site.media_base_url' => 'https://storage.ama8.uk',
    ]);
    $this->now = Carbon::parse('2026-12-05 12:00:00', 'UTC');
    Carbon::setTestNow($this->now);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('builds a valid multilingual and image XML sitemap respecting ISO 639-1 hreflang, Syriac inclusion, redirects, exclusions, and noindex', function () {
    if (cmsBelowV3()) {
        $this->markTestSkipped('Uses the live CMS media columns (v3).');
    }
    cms()->table('cms_settings')->insert([
        ['group_key' => 'languages', 'value_json' => json_encode(['order' => ['ar', 'en', 'ku', 'syr'], 'enabled' => ['ar', 'en', 'ku', 'syr']]), 'secret_encrypted' => null],
    ]);
    cms()->table('seo_settings')->insert([
        'id' => 1,
        'title_template_json' => json_encode(['ar' => '{title}']),
        'description_json' => json_encode(['ar' => 'desc']),
        'share_image_id' => null,
        'sitemap_excluded_json' => json_encode(['search', 'privacy', 'decisions']),
        'updated_at' => ts($this->now),
    ]);
    cms()->table('seo_redirects')->insert([
        ['id' => 'red_1', 'from_path' => '/gov-links', 'to_path' => '/about', 'code' => 301],
    ]);
    cms()->table('media_assets')->insert([
        'id' => 'm_hero1',
        'uuid' => 'u-hero1',
        'kind' => 'image',
        'disk' => 'r2_public',
        'object_key' => 'public/2026/12/hero.jpg',
        'original_filename' => 'hero.jpg',
        'size_label' => '100 KB',
        'w' => 1920,
        'h' => 1080,
        'visibility' => 'public',
        'uploaded_at' => ts($this->now),
        'updated_at' => ts($this->now),
    ]);

    cmsContent('c_news_pub', $this->now->copy()->subDays(2), [
        'type' => 'news',
        'art' => 'https://storage.ama8.uk/public/2026/12/cover.jpg',
        'photos_json' => json_encode(['m_hero1']),
    ]);
    cms()->table('content_translations')
        ->where('content_id', 'c_news_pub')
        ->where('lang', 'ar')
        ->update(['title' => 'خبر رسمي & مهم', 'seo_slug' => 'official-news-story']);
    cmsTranslation('c_news_pub', 'en', $this->now, ['title' => 'Official news story', 'status' => 'approved']);
    cmsTranslation('c_news_pub', 'ku', $this->now, ['title' => 'هەواڵی فەرمی', 'status' => 'draft']);
    cmsTranslation('c_news_pub', 'syr', $this->now, ['title' => 'ܛܒܐ ܪܘܫܡܝܐ', 'status' => 'approved']);

    cmsContent('c_secret_noindex', $this->now->copy()->subDays(1), [
        'type' => 'news',
        'noindex' => true,
    ]);
    cms()->table('content_translations')
        ->where('content_id', 'c_secret_noindex')
        ->where('lang', 'ar')
        ->update(['title' => 'مخفي من البحث', 'seo_slug' => 'hidden-noindex-item']);

    cmsContent('c_excluded_decision', $this->now->copy()->subDays(1), [
        'type' => 'decision',
    ]);
    cms()->table('content_translations')
        ->where('content_id', 'c_excluded_decision')
        ->where('lang', 'ar')
        ->update(['title' => 'قرار مستثنى', 'seo_slug' => 'excluded-decision']);

    cmsContent('c_announcement_pub', $this->now->copy()->subDays(1), [
        'type' => 'announcement',
        'photos_json' => json_encode(['m_hero1']),
    ]);
    cms()->table('content_translations')
        ->where('content_id', 'c_announcement_pub')
        ->where('lang', 'ar')
        ->update(['title' => 'إعلان رسمي', 'seo_slug' => 'official-notice']);

    cms()->table('committees')->insert([
        'id' => 'com_1', 'published_at' => ts($this->now), 'updated_at' => ts($this->now),
    ]);
    $cvId = cms()->table('committee_versions')->insertGetId([
        'committee_id' => 'com_1', 'version_type' => 'live', 'slug' => 'strategic-projects',
        'status' => 'active', 'formed_date' => '2025-05-01', 'art' => 'meeting',
        'created_at' => ts($this->now), 'updated_at' => ts($this->now),
    ]);
    cms()->table('committee_translations')->insert([
        'version_id' => $cvId, 'lang' => 'ar', 'name' => 'لجنة المشاريع', 'task' => 'مهمة',
    ]);

    $res = $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN])->get('/api/v1/public/sitemap.xml');

    $res->assertOk();
    expect($res->headers->get('Content-Type'))->toStartWith('application/xml')
        ->and($res->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow');

    $xml = $res->getContent();
    $doc = new DOMDocument;
    expect($doc->loadXML($xml))->toBeTrue();

    // All enabled languages (including Syriac) appear as indexable <loc> entries
    expect($xml)->toContain('<loc>https://mp.ama8.uk/ar</loc>')
        ->toContain('<loc>https://mp.ama8.uk/en</loc>')
        ->toContain('<loc>https://mp.ama8.uk/ku</loc>')
        ->toContain('<loc>https://mp.ama8.uk/syr</loc>')
        // ISO 639-1 hreflang annotations are valid; 3-letter syr and ckb are never emitted
        ->toContain('hreflang="ar-IQ"')
        ->toContain('hreflang="en"')
        ->toContain('hreflang="ku"')
        ->toContain('hreflang="x-default"')
        ->not->toContain('hreflang="ckb"')
        ->not->toContain('hreflang="syr"')
        // Deprecated tags are omitted
        ->not->toContain('<changefreq>')
        ->not->toContain('<priority>')
        ->not->toContain('<image:title>')
        ->not->toContain('<image:caption>')
        // Valid detail, committee, photo, and approved Syriac article URLs are included
        ->toContain('<loc>https://mp.ama8.uk/ar/news</loc>')
        ->toContain('<loc>https://mp.ama8.uk/ar/committees/strategic-projects</loc>')
        ->toContain('<loc>https://mp.ama8.uk/ar/news/official-news-story</loc>')
        ->toContain('<loc>https://mp.ama8.uk/en/news/official-news-story</loc>')
        ->toContain('<loc>https://mp.ama8.uk/syr/news/official-news-story</loc>')
        ->toContain('<loc>https://mp.ama8.uk/ar/photos/official-news-story</loc>')
        ->toContain('<image:loc>https://storage.ama8.uk/public/2026/12/cover.jpg</image:loc>')
        ->toContain('<image:loc>https://storage.ama8.uk/public/2026/12/hero.jpg</image:loc>')
        // Draft translations, noindex items, excluded sections, redirected paths, and 404 announcement photo paths are omitted
        ->not->toContain('ku/news/official-news-story')
        ->not->toContain('hidden-noindex-item')
        ->not->toContain('excluded-decision')
        ->not->toContain('/ar/decisions')
        ->not->toContain('/ar/privacy')
        ->not->toContain('/ar/search')
        ->not->toContain('/news/official-notice')
        ->not->toContain('/photos/official-notice')
        // A CMS redirect from a real page (/gov-links) is dropped from _redirects (it would hide the page),
        // so the page still exists and stays in the sitemap.
        ->toContain('<loc>https://mp.ama8.uk/ar/gov-links</loc>');
});

it('builds a canonical robots.txt and supports staging disallow mode', function () {
    $res = $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN])->get('/api/v1/public/robots.txt');

    $res->assertOk();
    expect($res->headers->get('Content-Type'))->toStartWith('text/plain');

    $txt = $res->getContent();
    expect($txt)->toContain('User-agent: *')
        ->toContain('Allow: /')
        ->toContain('Disallow: /*/search')
        ->toContain('Disallow: /*/newsletter/confirm')
        ->toContain('Disallow: /*/newsletter/unsubscribe')
        ->toContain('Disallow: /api/')
        ->toContain('Disallow: /cdn-cgi/')
        ->toContain('Sitemap: https://mp.ama8.uk/sitemap.xml');

    config(['site.robots_allow' => false]);
    $staging = $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN])->get('/api/v1/public/robots.txt');
    $staging->assertOk();
    expect($staging->getContent())->toContain("User-agent: *\nDisallow: /")
        ->not->toContain('Sitemap:');
});

it('materializes sitemap.xml and robots.txt onto backend disk via site:build-seo', function () {
    $tmpDir = storage_path('app/test-public-seo');
    File::deleteDirectory($tmpDir);
    config(['site.seo_build_path' => $tmpDir]);

    try {
        $this->artisan('site:build-seo')->assertSuccessful();

        expect(is_file($tmpDir.'/sitemap.xml'))->toBeTrue()
            ->and(is_file($tmpDir.'/robots.txt'))->toBeTrue()
            ->and(file_get_contents($tmpDir.'/robots.txt'))->toContain('Sitemap: https://mp.ama8.uk/sitemap.xml')
            ->and((new DOMDocument)->loadXML((string) file_get_contents($tmpDir.'/sitemap.xml')))->toBeTrue();
    } finally {
        File::deleteDirectory($tmpDir);
    }
});
