<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Cms\CmsTables;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The CMS tables this app reads, rebuilt in SQLite for tests.
 * Mirrors cms-backend database/migrations/2026_11_30_1200*.php (only the tables we read).
 * When the CMS schema changes, update this file and App\Modules\Cms\CmsTables together.
 */
final class CmsSchema
{
    /** The CMS schema the tests run against: CMS_TEST_SCHEMA=v1|v2 (default v2). */
    public static function version(): string
    {
        $v = (string) env('CMS_TEST_SCHEMA', 'v3');

        return in_array($v, ['v1', 'v2', 'v3'], true) ? $v : 'v3';
    }

    public static function create(string $connection = 'cms', ?string $version = null): void
    {
        $version ??= self::version();
        $s = Schema::connection($connection);

        $s->create('categories', function (Blueprint $t) {
            $t->string('id', 64)->primary();
            $t->string('parent_id', 64)->nullable();
            $t->unsignedInteger('sort_order')->default(0);
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        $s->create('category_translations', function (Blueprint $t) {
            $t->id();
            $t->string('category_id', 64);
            $t->string('lang', 8);
            $t->string('name', 191)->default('');
            $t->string('slug', 120)->nullable();
        });
        $s->create('tags', function (Blueprint $t) {
            $t->string('id', 64)->primary();
            $t->timestamps();
        });
        $s->create('tag_translations', function (Blueprint $t) {
            $t->id();
            $t->string('tag_id', 64);
            $t->string('lang', 8);
            $t->string('name', 191)->default('');
            $t->string('slug', 120)->nullable();
        });

        $s->create('media_assets', function (Blueprint $t) {
            $t->string('id', 64)->primary();
            $t->char('uuid', 36);
            $t->string('kind', 32);
            $t->string('disk', 32);
            $t->string('bucket', 128)->nullable();
            $t->string('object_key', 500)->nullable();
            $t->string('original_filename', 255);
            $t->string('mime_type', 128)->nullable();
            $t->unsignedBigInteger('file_size_bytes')->default(0);
            $t->string('size_label', 32);
            $t->string('dims', 64)->nullable();
            $t->string('art', 255)->nullable();
            $t->string('visibility', 16)->default('public');
            $t->timestamp('uploaded_at');
            $t->timestamps();
        });
        $s->create('media_translations', function (Blueprint $t) {
            $t->id();
            $t->string('media_id', 64);
            $t->string('lang', 8);
            $t->string('alt', 500)->default('');
        });
        $s->create('media_videos', function (Blueprint $t) {
            $t->string('media_id', 64)->primary();
            $t->string('source_url', 500);
            $t->string('embed_url', 500)->nullable();
            $t->string('oembed_status', 16)->default('pending');
            $t->text('transcript_ar');
            $t->text('transcript_en');
            $t->text('transcript_ku');
            $t->text('transcript_syr');
            $t->timestamps();
        });
        $s->create('media_captions', function (Blueprint $t) {
            $t->id();
            $t->string('media_id', 64);
            $t->string('lang', 8);
            $t->mediumText('vtt_content');
            $t->timestamps();
        });

        $s->create('people', function (Blueprint $t) {
            $t->string('id', 64)->primary();
            $t->string('code', 64);
            $t->string('kind', 32);
            $t->string('status', 32)->default('draft');
            // Internal / draft columns that exist in the CMS but must stay unreadable.
            $t->string('email', 191)->nullable();
            $t->string('website', 500)->nullable();
            $t->string('portrait', 255)->nullable();
            $t->text('return_note')->nullable();
            $t->boolean('active')->default(true);
            $t->json('approved_snapshot_json')->nullable();
            $t->timestamps();
        });

        // A private CMS table this app must never be able to read.
        $s->create('users', function (Blueprint $t) {
            $t->string('id', 64)->primary();
            $t->string('username', 100);
            $t->text('totp_secret')->nullable();
        });

        $s->create('content_items', function (Blueprint $t) {
            $t->string('id', 64)->primary();
            $t->string('type', 32);
            $t->string('status', 32)->default('draft');
            $t->string('category_id', 64);
            $t->string('art', 255)->default('meeting');
            $t->string('author_id', 64)->default('u_test');
            $t->string('video_id', 64)->nullable();
            $t->timestamp('publish_at')->nullable();
            $t->timestamp('expire_at')->nullable();
            $t->json('fields_json')->nullable();
            $t->json('files_json')->nullable();
            $t->timestamps();
        });
        $s->create('content_translations', function (Blueprint $t) {
            $t->id();
            $t->string('content_id', 64);
            $t->string('content_type', 32);
            $t->string('lang', 8);
            $t->string('status', 32)->default('missing');
            $t->boolean('machine')->default(false);
            $t->string('title', 500)->default('');
            $t->text('summary');
            $t->json('body_json');
            $t->string('seo_slug', 120)->nullable();
            $t->string('seo_title', 60)->default('');
            $t->string('seo_description', 160)->default('');
            $t->timestamp('scheduled_at')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamp('expired_at')->nullable();
            $t->timestamps();
        });
        $s->create('content_people', function (Blueprint $t) {
            $t->string('content_id', 64);
            $t->string('person_id', 64);
            $t->string('role', 32);
            $t->unsignedInteger('sort_order')->default(0);
        });
        $s->create('content_tags', function (Blueprint $t) {
            $t->string('content_id', 64);
            $t->string('tag_id', 64);
        });

        $s->create('menus', function (Blueprint $t) {
            $t->string('key', 32)->primary();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('published_at')->nullable();
        });
        $s->create('menu_versions', function (Blueprint $t) {
            $t->id();
            $t->string('menu_key', 32);
            $t->string('version_type', 16);
            $t->json('snapshot_json');
            $t->timestamps();
        });

        $s->create('homepage_versions', function (Blueprint $t) {
            $t->id();
            $t->string('version_type', 16);
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('published_at')->nullable();
        });
        $s->create('homepage_blocks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('version_id');
            $t->string('block_uid', 64);
            $t->string('kind', 32);
            $t->boolean('enabled')->default(true);
            $t->unsignedInteger('sort_order')->default(0);
            $t->string('title_ar', 255)->default('');
            $t->string('title_en', 255)->default('');
            $t->string('title_ku', 255)->default('');
            $t->string('title_syr', 255)->default('');
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->json('source_types_json')->nullable();
            $t->string('source_category_id', 64)->nullable();
            $t->unsignedTinyInteger('item_count')->nullable();
            $t->json('config_json')->nullable();
        });
        $s->create('homepage_block_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('block_id');
            $t->string('item_kind', 16);
            $t->unsignedInteger('sort_order')->default(0);
            $t->string('content_id', 64)->nullable();
            $t->string('art', 255)->nullable();
            $t->string('link_id', 64)->nullable();
            $t->json('payload_json')->nullable();
        });

        $s->create('committees', function (Blueprint $t) {
            $t->string('id', 64)->primary();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('published_at')->nullable();
        });
        $s->create('committee_versions', function (Blueprint $t) {
            $t->id();
            $t->string('committee_id', 64);
            $t->string('version_type', 16);
            $t->string('slug', 120);
            $t->string('status', 16)->default('active');
            $t->date('formed_date');
            $t->string('art', 255);
            $t->timestamps();
        });
        $s->create('committee_translations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('version_id');
            $t->string('lang', 8);
            $t->string('name', 255)->default('');
            $t->text('task');
        });
        $s->create('committee_duties', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('version_id');
            $t->unsignedInteger('sort_order')->default(0);
            foreach (['ar', 'en', 'ku', 'syr'] as $lang) {
                $t->text("text_{$lang}");
            }
        });
        $s->create('committee_members', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('version_id');
            $t->unsignedInteger('sort_order')->default(0);
            foreach (['ar', 'en', 'ku', 'syr'] as $lang) {
                $t->string("title_{$lang}", 255)->default('');
            }
        });
        $s->create('committee_news', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('version_id');
            $t->string('content_id', 64);
            $t->unsignedInteger('sort_order')->default(0);
        });

        if ($version !== 'v1') {
            self::v2($connection);
        }
        if ($version === 'v3') {
            self::v3($connection);
        }
    }

    /**
     * The live CMS (2026-12-03): C100 albums, C101 video length/platform, real image sizes, as the CMS
     * owner described them (photos_json, length, platform, w, h), plus the public-media view.
     */
    private static function v3(string $connection): void
    {
        $s = Schema::connection($connection);
        $s->table('content_items', fn (Blueprint $t) => $t->json('photos_json')->nullable());
        $s->table('media_videos', function (Blueprint $t) {
            $t->string('length', 16)->nullable();
            $t->string('platform', 16)->default('rumble'); // cms-backend 2026_12_03 migration
        });
        $s->table('media_assets', function (Blueprint $t) {
            $t->unsignedInteger('w')->nullable();
            $t->unsignedInteger('h')->nullable();
        });

        // The view site:grants-sql creates (MySQL syntax there; the same rows and columns here).
        if ($s->getConnection()->getDriverName() === 'sqlite') {
            $s->getConnection()->statement('CREATE VIEW '.CmsTables::MEDIA_VIEW.' AS SELECT id, kind, object_key AS storage_key, w AS width, h AS height, '
                ."original_filename AS name, size_label AS size, updated_at FROM media_assets WHERE visibility = 'public' AND kind <> 'video' "
                ."AND object_key IS NOT NULL AND object_key LIKE 'public/%'");
            $s->getConnection()->statement('CREATE VIEW '.CmsTables::VIDEO_VIEW." AS SELECT id, original_filename AS title, updated_at FROM media_assets WHERE visibility = 'public' AND kind = 'video'");
        } else {
            // Real MySQL: exactly the SQL site:grants-sql prints for DevOps.
            $db = $s->getConnection()->getDatabaseName();
            $s->getConnection()->statement(CmsTables::mediaViewSql($db, $db, 'v3'));
            $s->getConnection()->statement(CmsTables::videoViewSql($db, $db));
        }
    }

    /** cms-backend database/migrations/2026_12_01_00000{2,4,5,7}*.php (tables/columns we read, plus the secrets we must not). */
    private static function v2(string $connection): void
    {
        $s = Schema::connection($connection);

        $s->table('content_items', fn (Blueprint $t) => $t->boolean('noindex')->default(false));
        $s->table('content_translations', function (Blueprint $t) {
            $t->boolean('stale')->default(false);
            $t->boolean('returned')->default(false);
            $t->boolean('live')->default(false);
            $t->json('live_snapshot_json')->nullable();
            $t->string('claimed_by_user_id', 64)->nullable();
        });

        $s->create('programme_files', function (Blueprint $t) {
            $t->string('id', 64)->primary();
            $t->unsignedInteger('sort_order')->default(0);
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('published_at')->nullable();
        });
        $s->create('programme_file_versions', function (Blueprint $t) {
            $t->id();
            $t->string('programme_id', 64);
            $t->string('version_type', 16);
            $t->string('slug', 120);
            $t->string('icon', 32);
            $t->string('stage', 16);
            $t->string('committee_id', 64)->nullable();
            $t->string('updated_by', 64)->nullable();
            $t->timestamps();
        });
        $s->create('programme_file_translations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('version_id');
            $t->string('lang', 8);
            $t->string('title', 255)->default('');
            $t->text('goal');
        });
        $s->create('programme_file_steps', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('version_id');
            $t->unsignedInteger('sort_order')->default(0);
            foreach (['ar', 'en', 'ku', 'syr'] as $lang) {
                $t->text("text_{$lang}");
            }
        });
        $s->create('programme_file_news', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('version_id');
            $t->string('content_id', 64);
            $t->unsignedInteger('sort_order')->default(0);
        });

        $s->create('info_documents', function (Blueprint $t) {
            $t->string('doc_key', 32)->primary();
            $t->json('draft_json');
            $t->json('live_json')->nullable();
            $t->string('updated_by', 64)->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('published_at')->nullable();
        });
        $s->create('seo_settings', function (Blueprint $t) {
            $t->string('id', 32)->primary();
            $t->json('title_template_json');
            $t->json('description_json');
            $t->string('share_image_id', 64)->nullable();
            $t->json('sitemap_excluded_json');
            $t->string('updated_by', 64)->nullable();
            $t->timestamps();
        });
        $s->create('seo_redirects', function (Blueprint $t) {
            $t->string('id', 64)->primary();
            $t->string('from_path', 300);
            $t->string('to_path', 500);
            $t->unsignedSmallInteger('code')->default(301);
            $t->boolean('auto')->default(false);
            $t->timestamp('created_at')->nullable();
        });

        // All groups, including the ones we must never read (email: SMTP host/user; secret_encrypted: SMTP password).
        $s->create('cms_settings', function (Blueprint $t) {
            $t->string('group_key', 32)->primary();
            $t->json('value_json');
            $t->text('secret_encrypted')->nullable();
            $t->timestamp('secret_updated_at')->nullable();
            $t->string('updated_by', 64)->nullable();
            $t->timestamps();
        });

        // The view site:grants-sql creates (MySQL syntax there; the same SELECT here).
        $groups = implode(', ', array_map(static fn (string $g): string => "'{$g}'", CmsTables::SETTINGS_GROUPS));
        if (Schema::connection($connection)->getConnection()->getDriverName() === 'sqlite') {
            Schema::connection($connection)->getConnection()->statement(
                'CREATE VIEW '.CmsTables::SETTINGS_VIEW." AS SELECT group_key, value_json, updated_at FROM cms_settings WHERE group_key IN ({$groups})"
            );
        }
    }
}
