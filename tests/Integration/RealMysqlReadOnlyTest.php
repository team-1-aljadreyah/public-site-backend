<?php

declare(strict_types=1);

/*
| Runs against a REAL MySQL 8 server (the CMS's database engine), not SQLite.
| Skipped unless MYSQL_IT_HOST is set. Locally:
|
|   docker run -d --name public-site-mysql8 -p 127.0.0.1:33068:3306 \
|     -e MYSQL_ROOT_PASSWORD=root-local-only --tmpfs /var/lib/mysql mysql:8.0
|   MYSQL_IT_HOST=127.0.0.1 MYSQL_IT_PORT=33068 MYSQL_IT_PASSWORD=root-local-only \
|     php vendor/bin/pest --group=mysql
|
| It creates its own scratch database and read-only user (from site:grants-sql) and drops both.
*/

use App\Modules\Cms\CmsConnection;
use App\Modules\Cms\CmsFeatures;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Pdo\Mysql;
use Tests\Support\CmsSchema;

beforeEach(function () {
    if (! env('MYSQL_IT_HOST')) {
        $this->markTestSkipped('Set MYSQL_IT_HOST (and _PORT, _USER, _PASSWORD) to run against a real MySQL 8 server.');
    }

    $suffix = strtolower(Str::random(8));
    $this->itDb = "public_site_it_{$suffix}";
    $this->itUser = "public_site_it_{$suffix}";
    $this->itPassword = Str::random(24).'aA1!';

    $base = [
        'driver' => 'mysql',
        'host' => env('MYSQL_IT_HOST'),
        'port' => env('MYSQL_IT_PORT', '3306'),
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => '',
        'strict' => true,
        'timezone' => '+00:00',
    ];
    $admin = [...$base, 'database' => '', 'username' => env('MYSQL_IT_USER', 'root'), 'password' => env('MYSQL_IT_PASSWORD', '')];

    config(['database.connections.it_admin' => $admin]);
    DB::connection('it_admin')->statement("CREATE DATABASE `{$this->itDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    config(['database.connections.it_admin.database' => $this->itDb]);
    DB::purge('it_admin');

    // Same tables/columns as the CMS (tests/Support/CmsSchema.php), plus sample rows, as admin.
    CmsSchema::create('it_admin');
    if (CmsSchema::version() !== 'v1') {
        DB::connection('it_admin')->table('cms_settings')->insert([
            ['group_key' => 'contact', 'value_json' => json_encode(['email' => 'info@example.gov.iq', 'phone' => '+964 1 000 0000', 'address' => ['ar' => 'بغداد']]), 'secret_encrypted' => null],
            ['group_key' => 'email', 'value_json' => json_encode(['host' => 'SECRET-SMTP-HOST', 'username' => 'SECRET-SMTP-USER']), 'secret_encrypted' => 'SECRET-SMTP-PASSWORD'],
        ]);
    }
    DB::connection('it_admin')->table('tag_translations')->insert(['tag_id' => 'tag_sample', 'lang' => 'ar', 'name' => 'وسم', 'slug' => 'tag-sample']);
    DB::connection('it_admin')->table('people')->insert([
        'id' => 'p_1', 'code' => 'P-1', 'kind' => 'minister', 'email' => 'internal@example.test',
        'approved_snapshot_json' => '{"name":{"ar":"اسم"}}',
    ]);
    DB::connection('it_admin')->table('users')->insert(['id' => 'u_1', 'username' => 'staff', 'totp_secret' => 'secret']);

    // Create the read-only user exactly as DevOps will: from site:grants-sql's output.
    Artisan::call('site:grants-sql', ['--user' => $this->itUser, '--host' => '%', '--database' => $this->itDb, '--password' => $this->itPassword, '--schema' => CmsSchema::version()]);
    $lines = explode("\n", Artisan::output());
    $statements = array_filter(array_map('trim', $lines), static fn (string $l): bool => $l !== '' && ! str_starts_with($l, '--'));
    expect($statements)->not->toBeEmpty();
    foreach ($statements as $statement) {
        DB::connection('it_admin')->unprepared(rtrim($statement, ';'));
    }

    // Point the "cms" connection at it with the production init command.
    config(['database.connections.cms' => [
        ...$base,
        'database' => $this->itDb,
        'username' => $this->itUser,
        'password' => $this->itPassword,
        'options' => [Mysql::ATTR_INIT_COMMAND => CmsConnection::INIT_COMMAND],
    ]]);
    DB::purge('cms');
});

afterEach(function () {
    if (! isset($this->itDb)) {
        return;
    }
    DB::purge('cms');
    DB::connection('it_admin')->statement("DROP USER IF EXISTS '{$this->itUser}'@'%'");
    DB::connection('it_admin')->statement("DROP DATABASE IF EXISTS `{$this->itDb}`");
    DB::purge('it_admin');
});

it('runs on MySQL 8 with the read-only session statement in force', function () {
    $cms = DB::connection('cms');

    expect($cms->selectOne('select version() as v')->v)->toStartWith('8.')
        ->and((int) $cms->selectOne('select @@session.transaction_read_only as v')->v)->toBe(1);
})->group('mysql');

it('can read exactly the granted columns, and the schema check passes', function () {
    $cms = DB::connection('cms');

    expect($cms->table('tag_translations')->pluck('tag_id')->all())->toBe(['tag_sample'])
        ->and($cms->table('people')->value('approved_snapshot_json'))->toContain('اسم');

    $this->artisan('site:check-cms-schema')->expectsOutput('CMS database session: read-only.')->assertSuccessful();
})->group('mysql');

it('blocks every kind of write through the read-only user', function (string $sql) {
    // MySQL 8 refuses with 1142 (no grant) or, for DDL like DROP/ALTER, 1792 (read-only session)
    // first. Either way the statement must fail and the data must be untouched.
    try {
        DB::connection('cms')->statement($sql);
        $this->fail("Write was allowed: {$sql}");
    } catch (QueryException $e) {
        expect($e->getMessage())->toMatch('/command denied|READ ONLY transaction/');
    }

    expect(DB::connection('it_admin')->table('tag_translations')->pluck('tag_id')->all())->toBe(['tag_sample']);
})->with([
    'insert' => "insert into tag_translations (tag_id, lang, name) values ('tag_new', 'en', 'x')",
    'update' => "update tag_translations set name = 'changed'",
    'delete' => 'delete from tag_translations',
    'create' => 'create table intruder (id int)',
    'drop' => 'drop table tag_translations',
    'alter' => 'alter table tag_translations add column x int',
])->group('mysql');

it('cannot read private tables or internal columns', function (string $sql) {
    expect(fn () => DB::connection('cms')->select($sql))
        ->toThrow(QueryException::class, 'command denied');
})->with([
    'users table' => 'select id from users',
    'people.email' => 'select email from people',
    'people.return_note' => 'select return_note from people',
    'select star on people' => 'select * from people',
    'tags table (not needed, not granted)' => 'select id from tags',
    'media storage location' => 'select object_key from media_assets',
    'people.status' => 'select status from people',
])->group('mysql');

it('blocks writes through the session statement alone, even for a user that may write', function () {
    // Second layer: an admin connection opened with the same init command still can't write.
    config(['database.connections.it_admin_ro' => [
        ...config('database.connections.it_admin'),
        'options' => [Mysql::ATTR_INIT_COMMAND => CmsConnection::INIT_COMMAND],
    ]]);

    expect(fn () => DB::connection('it_admin_ro')->table('tag_translations')->insert(['tag_id' => 'tag_new', 'lang' => 'en', 'name' => 'x']))
        ->toThrow(QueryException::class, 'READ ONLY transaction');

    expect(DB::connection('it_admin')->table('tag_translations')->count())->toBe(1);
    DB::purge('it_admin_ro');
})->group('mysql');

it('can never read cms_settings (SMTP password, email group), only the 4 public groups through the view', function (string $sql) {
    if (CmsSchema::version() === 'v1') {
        $this->markTestSkipped('cms_settings exists since CMS v2.');
    }

    expect(fn () => DB::connection('cms')->select($sql))
        ->toThrow(QueryException::class, 'command denied');
})->with([
    'the secret column' => 'select secret_encrypted from cms_settings',
    'the value column' => 'select value_json from cms_settings',
    'the whole table' => 'select * from cms_settings',
    'the view\'s other columns' => 'select secret_encrypted from public_site_settings',
])->group('mysql');

it('sees only the public settings groups through the view', function () {
    if (CmsSchema::version() === 'v1') {
        $this->markTestSkipped('cms_settings exists since CMS v2.');
    }

    $rows = DB::connection('cms')->table('public_site_settings')->get(['group_key', 'value_json']);

    expect($rows->pluck('group_key')->all())->toBe(['contact'])
        ->and(json_encode($rows))->not->toContain('SECRET');
})->group('mysql');

it('serves every endpoint and runs the rebuild watcher with only the generated grants', function () {
    $admin = DB::connection('it_admin');
    $now = now();
    $admin->table('categories')->insert(['id' => 'cat_1', 'sort_order' => 0, 'active' => true]);
    $admin->table('content_items')->insert(['id' => 'c_1', 'type' => 'statement', 'status' => 'published', 'category_id' => 'cat_1',
        'video_id' => 'm_1', 'publish_at' => $now->copy()->subHour(), 'updated_at' => $now, 'fields_json' => '{}', 'files_json' => '[]']);
    $admin->table('content_translations')->insert([
        ['content_id' => 'c_1', 'content_type' => 'statement', 'lang' => 'ar', 'status' => 'published', 'title' => 'بيان',
            'summary' => '', 'body_json' => EMPTY_DOC, 'seo_slug' => 'sample', 'published_at' => $now],
        ['content_id' => 'c_1', 'content_type' => 'statement', 'lang' => 'en', 'status' => 'approved', 'title' => 'Statement',
            'summary' => '', 'body_json' => EMPTY_DOC, 'seo_slug' => null, 'published_at' => $now],
    ]);
    $admin->table('content_people')->insert(['content_id' => 'c_1', 'person_id' => 'p_1', 'role' => 'speaker']);
    $admin->table('content_tags')->insert(['content_id' => 'c_1', 'tag_id' => 'tag_sample']);
    $admin->table('media_assets')->insert(['id' => 'm_1', 'uuid' => 'u1', 'kind' => 'video', 'disk' => 'rumble', 'original_filename' => 'v',
        'size_label' => 'Rumble', 'art' => 'podium', 'visibility' => 'public', 'uploaded_at' => $now]);
    $admin->table('media_videos')->insert(['media_id' => 'm_1', 'source_url' => 'https://rumble.com/vab1-x.html', 'embed_url' => 'https://rumble.com/embed/vab1/',
        'oembed_status' => 'ready', 'transcript_ar' => '', 'transcript_en' => '', 'transcript_ku' => '', 'transcript_syr' => '']);
    $admin->table('media_captions')->insert(['media_id' => 'm_1', 'lang' => 'ar', 'vtt_content' => "WEBVTT\n\n00:00.000 --> 00:01.000\nمرحبا\n"]);
    $admin->table('menu_versions')->insert(['menu_key' => 'main', 'version_type' => 'live', 'snapshot_json' => '[{"id":"m","label":{"ar":"خبر"},"target":{"kind":"content","id":"c_1"}}]']);
    $live = $admin->table('homepage_versions')->insertGetId(['version_type' => 'live', 'published_at' => $now]);
    $admin->table('homepage_blocks')->insert(['version_id' => $live, 'block_uid' => 'b4', 'kind' => 'latestNews', 'item_count' => 3, 'source_types_json' => '["statement"]']);
    $admin->table('committees')->insert(['id' => 'cm_1', 'published_at' => $now]);
    $v = $admin->table('committee_versions')->insertGetId(['committee_id' => 'cm_1', 'version_type' => 'live', 'slug' => 'c', 'formed_date' => '2026-01-01', 'art' => 'meeting']);
    $admin->table('committee_translations')->insert(['version_id' => $v, 'lang' => 'ar', 'name' => 'لجنة', 'task' => 'مهمة']);
    $admin->table('committee_duties')->insert(['version_id' => $v, 'text_ar' => 'واجب', 'text_en' => '', 'text_ku' => '', 'text_syr' => '']);
    $admin->table('committee_members')->insert(['version_id' => $v, 'title_ar' => 'رئيس']);
    $admin->table('committee_news')->insert(['version_id' => $v, 'content_id' => 'c_1']);

    if (CmsSchema::version() !== 'v1') {
        $admin->table('content_translations')->where('lang', 'en')->update(['status' => 'draft', 'title' => 'DRAFT', 'live' => true,
            'live_snapshot_json' => json_encode(['title' => 'Live statement', 'summary' => '', 'body' => json_decode(EMPTY_DOC, true), 'seo' => ['slug' => '', 'title' => '', 'description' => '']])]);
        $admin->table('programme_files')->insert(['id' => 'pf_1', 'sort_order' => 0, 'published_at' => $now]);
        $pv = $admin->table('programme_file_versions')->insertGetId(['programme_id' => 'pf_1', 'version_type' => 'live', 'slug' => 'p', 'icon' => 'digital', 'stage' => 'underway', 'committee_id' => 'cm_1']);
        $admin->table('programme_file_translations')->insert(['version_id' => $pv, 'lang' => 'ar', 'title' => 'برنامج', 'goal' => 'هدف']);
        $admin->table('programme_file_steps')->insert(['version_id' => $pv, 'text_ar' => 'خطوة', 'text_en' => '', 'text_ku' => '', 'text_syr' => '']);
        $admin->table('programme_file_news')->insert(['version_id' => $pv, 'content_id' => 'c_1']);
        $admin->table('info_documents')->insert(['doc_key' => 'faq', 'draft_json' => '[]', 'live_json' => json_encode([['id' => 'q', 'topic' => 'site', 'q' => ['ar' => 'سؤال طويل'], 'a' => ['ar' => 'جواب']]])]);
        $admin->table('seo_settings')->insert(['id' => 'default', 'title_template_json' => '{"ar":"{title} | {site}"}', 'description_json' => '{"ar":"وصف"}', 'sitemap_excluded_json' => '[]']);
        $admin->table('seo_redirects')->insert([['id' => 'r1', 'from_path' => '/old', 'to_path' => '/news', 'code' => 301], ['id' => 'r2', 'from_path' => '/x', 'to_path' => '//evil.example', 'code' => 301]]);
    }

    config(['site.build_token' => TEST_BUILD_TOKEN, 'cache.default' => 'array']);
    $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN]);

    foreach (['settings', 'menus', 'homepage', 'content', 'content/sample', 'announcements', 'videos', 'people', 'committees', 'albums', 'downloads', 'programme', 'info-pages', ...(CmsSchema::version() !== 'v1' ? ['faq'] : [])] as $path) {
        $response = $this->getJson("/api/v1/public/{$path}");
        expect($response->status())->toBe(200, "/{$path}: ".$response->getContent());
    }
    expect($this->getJson('/api/v1/public/content/sample')->json('video.captions.ar.0.text'))->toBe('مرحبا')
        ->and($this->getJson('/api/v1/public/committees')->json('committees.0.news'))->toBe(['sample'])
        ->and($this->getJson('/api/v1/public/homepage')->json('blocks.0.items.ar'))->toBe(['sample']);

    if (CmsSchema::version() !== 'v1') {
        $site = $this->getJson('/api/v1/public/settings')->json();
        expect($this->getJson('/api/v1/public/content/sample')->json('texts.en.title'))->toBe('Live statement')
            ->and($this->getJson('/api/v1/public/programme')->json('files.0'))->toMatchArray(['committee' => 'c', 'news' => ['sample']])
            ->and($site['contact']['email'])->toBe('info@example.gov.iq')
            ->and($site['redirects'])->toBe([['from' => '/old', 'to' => '/news', 'status' => 301]])
            ->and(json_encode($site))->not->toContain('SECRET');
    }

    Storage::fake('local');
    $this->artisan('site:watch-changes')->expectsOutput('Rebuild watcher: initialized')->assertSuccessful();
})->group('mysql');

it('serves only public, non-video files through the media view, never a private file\'s location', function () {
    if (CmsSchema::version() !== 'v3') {
        $this->markTestSkipped('The media view needs the live CMS columns (w/h).');
    }
    $admin = DB::connection('it_admin');
    $row = fn (string $id, string $kind, string $visibility, ?string $key, ?int $w = null, ?string $dims = null) => ['id' => $id, 'uuid' => "u-{$id}",
        'kind' => $kind, 'disk' => 'r2', 'object_key' => $key, 'original_filename' => "{$id}.jpg", 'size_label' => '1 MB', 'dims' => $dims,
        'w' => $w, 'h' => $w === null ? null : 600, 'visibility' => $visibility, 'uploaded_at' => now()];
    $admin->table('media_assets')->insert([
        $row('m_pub', 'image', 'public', 'public/2026/a.jpg', 800),
        $row('m_dims', 'image', 'public', 'public/2026/b.jpg', null, '1024x768'),
        $row('m_priv', 'image', 'private', 'private/2026/secret.jpg', 800),
        $row('m_badkey', 'image', 'public', 'private/2026/c.jpg', 800),
        $row('m_vid', 'video', 'public', 'public/2026/v.mp4', 800),
    ]);

    $rows = DB::connection('cms')->table('public_site_media')->orderBy('id')->get(['id', 'storage_key', 'width', 'height'])->keyBy('id');

    expect($rows->keys()->all())->toBe(['m_dims', 'm_pub'])
        ->and((int) $rows['m_pub']->width)->toBe(800)
        ->and((int) $rows['m_dims']->width)->toBe(1024)->and((int) $rows['m_dims']->height)->toBe(768)
        ->and(json_encode($rows))->not->toContain('secret');

    config(['site.media_base_url' => 'https://media.example.test', 'site.build_token' => TEST_BUILD_TOKEN, 'cache.default' => 'array']);
    $admin->table('seo_settings')->insert(['id' => 'default', 'title_template_json' => '{}', 'description_json' => '{}', 'share_image_id' => 'm_pub', 'sitemap_excluded_json' => '[]']);
    expect($this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN])->getJson('/api/v1/public/settings')->json('seo.shareImage'))
        ->toBe(['src' => 'https://media.example.test/public/2026/a.jpg', 'width' => 800, 'height' => 600]);
})->group('mysql');

it('works on shared cPanel hosting: views made by the CMS account user, our user sees only the views database', function () {
    if (CmsSchema::version() === 'v1') {
        $this->markTestSkipped('Checked on the v2/v3 schema.');
    }
    $admin = DB::connection('it_admin');
    $views = "{$this->itDb}_v";
    $owner = "{$this->itUser}_o";
    $reader = "{$this->itUser}_r";
    $pw = Str::random(24).'aA1!';
    // Like cPanel: the account's CMS user has ALL on its own databases and no GRANT OPTION; our user
    // only gets SELECT on the views database ("add user to database", SELECT ticked).
    $admin->statement("CREATE DATABASE `{$views}`");
    $admin->statement("CREATE USER '{$owner}'@'%' IDENTIFIED BY '{$pw}'");
    $admin->statement("GRANT ALL PRIVILEGES ON `{$this->itDb}`.* TO '{$owner}'@'%'");
    $admin->statement("GRANT ALL PRIVILEGES ON `{$views}`.* TO '{$owner}'@'%'");
    $admin->statement("CREATE USER '{$reader}'@'%' IDENTIFIED BY '{$pw}'");
    $admin->statement("GRANT SELECT ON `{$views}`.* TO '{$reader}'@'%'");

    try {
        $base = [...config('database.connections.cms'), 'password' => $pw];
        config(['database.connections.it_owner' => [...$base, 'database' => $views, 'username' => $owner, 'options' => []]]);
        Artisan::call('site:grants-sql', ['--mode' => 'views', '--database' => $this->itDb, '--views-database' => $views, '--schema' => CmsSchema::version()]);
        foreach (array_filter(array_map('trim', explode("\n", Artisan::output())), static fn (string $l): bool => $l !== '' && ! str_starts_with($l, '--')) as $sql) {
            DB::connection('it_owner')->unprepared(rtrim($sql, ';'));
        }

        // The CMS owner can't hand out column grants on shared hosting, which is why views exist.
        expect(fn () => DB::connection('it_owner')->statement("GRANT SELECT (`id`) ON `{$this->itDb}`.`content_items` TO '{$reader}'@'%'"))
            ->toThrow(QueryException::class);

        $admin->table('categories')->insert(['id' => 'cat_1', 'sort_order' => 0, 'active' => true]);
        $admin->table('content_items')->insert([
            ['id' => 'c_pub', 'type' => 'news', 'status' => 'published', 'category_id' => 'cat_1', 'publish_at' => now()->subHour(), 'updated_at' => now(), 'fields_json' => '{}', 'files_json' => '[]'],
            ['id' => 'c_draft', 'type' => 'news', 'status' => 'draft', 'category_id' => 'cat_1', 'publish_at' => now()->subHour(), 'updated_at' => now(), 'fields_json' => '{}', 'files_json' => '[]'],
        ]);
        $admin->table('content_translations')->insert(['content_id' => 'c_pub', 'content_type' => 'news', 'lang' => 'ar', 'status' => 'published',
            'title' => 'خبر', 'summary' => '', 'body_json' => EMPTY_DOC, 'seo_slug' => 'pub', 'published_at' => now()]);

        config(['database.connections.cms' => [...$base, 'database' => $views, 'username' => $reader]]);
        DB::purge('cms');

        // Drafts never reach our user, and the CMS database itself is closed to it.
        expect(DB::connection('cms')->table('content_items')->pluck('id')->all())->toBe(['c_pub'])
            ->and(fn () => DB::connection('cms')->select("select id from `{$this->itDb}`.`content_items`"))->toThrow(QueryException::class, 'denied')
            ->and(fn () => DB::connection('cms')->select("select secret_encrypted from `{$this->itDb}`.`cms_settings`"))->toThrow(QueryException::class, 'denied')
            ->and(fn () => DB::connection('cms')->table('content_items')->insert(['id' => 'x']))->toThrow(QueryException::class);

        $this->artisan('site:check-cms-schema')->assertSuccessful();
        config(['site.build_token' => TEST_BUILD_TOKEN, 'cache.default' => 'array']);
        $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN]);
        foreach (['settings', 'menus', 'homepage', 'content', 'content/pub', 'announcements', 'videos', 'people', 'committees', 'programme', 'info-pages'] as $path) {
            expect($this->getJson("/api/v1/public/{$path}")->status())->toBe(200, $path);
        }
    } finally {
        DB::purge('cms');
        DB::purge('it_owner');
        $admin->statement("DROP USER IF EXISTS '{$owner}'@'%'");
        $admin->statement("DROP USER IF EXISTS '{$reader}'@'%'");
        $admin->statement("DROP DATABASE IF EXISTS `{$views}`");
    }
})->group('mysql');

it('reads per-language video titles (schema v4) only through the view: approved rows of public videos, never the CMS table', function () {
    if (CmsSchema::version() !== 'v3') {
        $this->markTestSkipped('Per-language video titles build on the live CMS (v3).');
    }
    $admin = DB::connection('it_admin');
    // The table the CMS will add (proposed), then the v4 SQL exactly as DevOps will run it.
    $admin->statement('CREATE TABLE `media_video_translations` (`id` bigint unsigned auto_increment primary key, `media_id` varchar(64) not null, '
        ."`lang` varchar(8) not null, `title` varchar(500) not null default '', `description` text null, `status` varchar(16) not null default 'draft')");
    $video = fn (string $id, string $visibility) => ['id' => $id, 'uuid' => "u-{$id}", 'kind' => 'video', 'disk' => 'facebook',
        'original_filename' => 'اسم', 'size_label' => 'Facebook', 'visibility' => $visibility, 'uploaded_at' => now()];
    $admin->table('media_assets')->insert([$video('m_pub', 'public'), $video('m_priv', 'private')]);
    $admin->table('media_video_translations')->insert([
        ['media_id' => 'm_pub', 'lang' => 'en', 'title' => 'Approved', 'description' => 'd', 'status' => 'approved'],
        ['media_id' => 'm_pub', 'lang' => 'ku', 'title' => 'DRAFT-KU', 'description' => null, 'status' => 'draft'],
        ['media_id' => 'm_priv', 'lang' => 'en', 'title' => 'PRIVATE-EN', 'description' => null, 'status' => 'approved'],
    ]);
    Artisan::call('site:grants-sql', ['--user' => $this->itUser, '--host' => '%', '--database' => $this->itDb, '--password' => $this->itPassword, '--schema' => 'v4']);
    foreach (explode("\n", Artisan::output()) as $line) {
        $line = trim($line);
        if ($line !== '' && ! str_starts_with($line, '--') && ! str_starts_with($line, 'CREATE USER')) {
            $admin->unprepared(rtrim($line, ';'));
        }
    }

    $rows = DB::connection('cms')->table('public_site_video_texts')->get(['media_id', 'lang', 'title'])->all();

    expect(array_map(static fn ($r) => [$r->media_id, $r->lang, $r->title], $rows))->toBe([['m_pub', 'en', 'Approved']])
        ->and(fn () => DB::connection('cms')->table('media_video_translations')->get())->toThrow(QueryException::class)
        ->and(app(CmsFeatures::class)->videoTexts())->toBeTrue();
})->group('mysql');
