<?php

declare(strict_types=1);

namespace App\Modules\Cms;

use Illuminate\Support\Facades\Schema;

/**
 * Every CMS table and column this app reads, which is also exactly what the read-only database
 * user is granted (`site:grants-sql`; an integration test runs every endpoint and the watcher with
 * only these grants).
 *
 * CORE exists in every CMS schema; V2 was added by the CMS's 2026-12-01 upgrade (CmsFeatures
 * switches each v2 feature on when it is readable).
 *
 * Deliberately never granted: users, sessions, roles, audit_logs, petitions*, contact_messages*,
 * newsletter*, sms/email outboxes, content_comments, content_versions, person_versions,
 * person_translations/positions, publication_deployments, failed_operations, the tags and menus
 * tables, people's email/website/portrait/return_note/status columns, media storage details
 * (disk, bucket, object_key, file name), and cms_settings itself (its secret_encrypted column holds
 * the SMTP password; the settings we need come through SETTINGS_VIEW, which only has 4 groups).
 *
 * Column grants can't filter ROWS: draft rows of the granted tables are readable by this user. What
 * is public is decided in code (PublicVisibility), which is why every query goes through it.
 */
final class CmsTables
{
    public const CORE = [
        'content_items' => ['id', 'type', 'status', 'category_id', 'art', 'video_id', 'publish_at', 'expire_at', 'fields_json', 'files_json', 'updated_at'],
        'content_translations' => ['content_id', 'lang', 'status', 'title', 'summary', 'body_json', 'seo_slug', 'seo_title', 'seo_description', 'published_at', 'updated_at'],
        'content_people' => ['content_id', 'person_id', 'role', 'sort_order'],
        'content_tags' => ['content_id', 'tag_id'],
        'categories' => ['id', 'parent_id', 'sort_order', 'active'],
        'category_translations' => ['category_id', 'lang', 'name', 'slug'],
        'tag_translations' => ['tag_id', 'lang', 'name', 'slug'],
        // The approved snapshot is the CMS's public record of a person. It also contains email and
        // website; the API leaves email out (SiteRepository::people).
        'people' => ['id', 'code', 'approved_snapshot_json'],
        'media_assets' => ['id', 'kind', 'art', 'visibility', 'updated_at'],
        'media_translations' => ['media_id', 'lang', 'alt'],
        // source_url: the Rumble page or Facebook video link (public links by nature).
        'media_videos' => ['media_id', 'source_url', 'embed_url', 'oembed_status', 'transcript_ar', 'transcript_en', 'transcript_ku', 'transcript_syr', 'updated_at'],
        'media_captions' => ['media_id', 'lang', 'vtt_content', 'updated_at'],
        'menu_versions' => ['menu_key', 'version_type', 'snapshot_json'],
        'homepage_versions' => ['id', 'version_type', 'published_at'],
        'homepage_blocks' => ['id', 'version_id', 'block_uid', 'kind', 'enabled', 'sort_order', 'title_ar', 'title_en', 'title_ku', 'title_syr', 'start_date', 'end_date', 'source_types_json', 'source_category_id', 'item_count', 'config_json'],
        'homepage_block_items' => ['block_id', 'item_kind', 'sort_order', 'content_id', 'art', 'payload_json'],
        'committees' => ['id', 'published_at'],
        'committee_versions' => ['id', 'committee_id', 'version_type', 'slug', 'status', 'formed_date', 'art', 'updated_at'],
        'committee_translations' => ['version_id', 'lang', 'name', 'task'],
        'committee_duties' => ['version_id', 'sort_order', 'text_ar', 'text_en', 'text_ku', 'text_syr'],
        'committee_members' => ['version_id', 'sort_order', 'title_ar', 'title_en', 'title_ku', 'title_syr'],
        'committee_news' => ['version_id', 'content_id', 'sort_order'],
    ];

    /** Added by the CMS's 2026-12-01 upgrade; merged per table with CORE. */
    public const V2 = [
        'content_items' => ['noindex'],
        'content_translations' => ['live', 'live_snapshot_json'],
        'programme_files' => ['id', 'sort_order', 'published_at'],
        'programme_file_versions' => ['id', 'programme_id', 'version_type', 'slug', 'icon', 'stage', 'committee_id', 'updated_at'],
        'programme_file_translations' => ['version_id', 'lang', 'title', 'goal'],
        'programme_file_steps' => ['version_id', 'sort_order', 'text_ar', 'text_en', 'text_ku', 'text_syr'],
        'programme_file_news' => ['version_id', 'content_id', 'sort_order'],
        // Only the published version (live_json); never the draft.
        'info_documents' => ['doc_key', 'live_json', 'published_at'],
        'seo_settings' => ['id', 'title_template_json', 'description_json', 'share_image_id', 'sitemap_excluded_json', 'updated_at'],
        'seo_redirects' => ['from_path', 'to_path', 'code'],
    ];

    /**
     * Columns the live CMS added on 2026-12-03 for its contract's C100 (albums) and C101 (videos), plus
     * real image sizes ("v3"). Each switches a feature on when readable (CmsFeatures).
     */
    public const V3 = [
        'content_items' => ['photos_json'],
        'media_videos' => ['length', 'platform'],
    ];

    /** Public media only: id, storage key, size; never private files (created by site:grants-sql). */
    public const MEDIA_VIEW = 'public_site_media';

    public const MEDIA_VIEW_COLUMNS = ['id', 'kind', 'storage_key', 'width', 'height', 'name', 'size', 'updated_at'];

    /** Public videos' names (the title the editor gives a video in the media library), created by site:grants-sql. */
    public const VIDEO_VIEW = 'public_site_videos';

    public const VIDEO_VIEW_COLUMNS = ['id', 'title', 'updated_at'];

    /** A view over cms_settings with only the groups the public site shows (created by site:grants-sql, v2). */
    /**
     * cPanel views mode only: the video id of EVERY content item, whatever its status, and nothing
     * else. The content_items view there has published rows only, so without this the videos of
     * draft or scheduled items would look unattached and be listed on /public/videos.
     */
    /**
     * Per-language video titles and descriptions (proposed to the CMS, not in it yet: docs/backend.md
     * §3.3). The CMS table and the view over it: only APPROVED rows of PUBLIC videos, so drafts and
     * private videos never reach our user. Created by site:grants-sql --schema=v4 once the CMS has the table.
     */
    public const VIDEO_TEXTS_TABLE = 'media_video_translations';

    public const VIDEO_TEXTS_TABLE_COLUMNS = ['media_id', 'lang', 'title', 'description', 'status'];

    public const VIDEO_TEXTS_VIEW = 'public_site_video_texts';

    public const VIDEO_TEXTS_VIEW_COLUMNS = ['media_id', 'lang', 'title', 'description'];

    public const VIDEO_LINKS_VIEW = 'public_site_video_links';

    public const VIDEO_LINKS_VIEW_COLUMNS = ['video_id'];

    public const SETTINGS_VIEW = 'public_site_settings';

    /** The cms_settings groups the view exposes. Never 'email' (SMTP host/user), 'meta' or 'content'. */
    public const SETTINGS_GROUPS = ['identity', 'contact', 'languages', 'maintenance'];

    public const SETTINGS_VIEW_COLUMNS = ['group_key', 'value_json', 'updated_at'];

    /**
     * @return array<string, list<string>> table => columns, for one schema version
     */
    public static function columns(string $version = 'v3'): array
    {
        $all = self::CORE;
        foreach ($version === 'v1' ? [] : ($version === 'v2' ? [self::V2] : [self::V2, self::V3]) as $level) {
            foreach ($level as $table => $columns) {
                $all[$table] = array_values(array_unique([...($all[$table] ?? []), ...$columns]));
            }
        }

        return $all;
    }

    /**
     * Public media only (images and documents, never videos or private files): the storage key the
     * public URL is built from, the size in pixels, and the file name and size for downloads.
     * v3 has real w/h columns; before that the size comes from `dims` ("2048x1376").
     */
    public static function mediaViewSql(string $source, string $target, string $version): string
    {
        $dims = static fn (int $part): string => "CAST(NULLIF(SUBSTRING_INDEX(REPLACE(`dims`, '×', 'x'), 'x', {$part}), '') AS UNSIGNED)";
        $live = in_array($version, ['v3', 'v4'], true);
        $width = $live ? "COALESCE(`w`, {$dims(1)})" : $dims(1);
        $height = $live ? "COALESCE(`h`, {$dims(-1)})" : $dims(-1);

        return "CREATE OR REPLACE ALGORITHM=MERGE SQL SECURITY DEFINER VIEW `{$target}`.`".self::MEDIA_VIEW.'` AS '
            ."SELECT `id`, `kind`, `object_key` AS `storage_key`, {$width} AS `width`, {$height} AS `height`, "
            .'`original_filename` AS `name`, `size_label` AS `size`, `updated_at` '
            ."FROM `{$source}`.`media_assets` "
            ."WHERE `visibility` = 'public' AND `kind` <> 'video' AND `object_key` IS NOT NULL AND `object_key` LIKE 'public/%'";
    }

    /**
     * Public videos only: their name (media_assets.original_filename, which the CMS uses as a video's
     * title). Never other files' names: a private file's name can contain a person's name.
     */
    public static function videoViewSql(string $source, string $target): string
    {
        return "CREATE OR REPLACE ALGORITHM=MERGE SQL SECURITY DEFINER VIEW `{$target}`.`".self::VIDEO_VIEW.'` AS '
            .'SELECT `id`, `original_filename` AS `title`, `updated_at` '
            ."FROM `{$source}`.`media_assets` WHERE `visibility` = 'public' AND `kind` = 'video'";
    }

    /** Approved per-language texts of public videos only (schema v4: needs the CMS's media_video_translations). */
    public static function videoTextsViewSql(string $source, string $target): string
    {
        return "CREATE OR REPLACE ALGORITHM=MERGE SQL SECURITY DEFINER VIEW `{$target}`.`".self::VIDEO_TEXTS_VIEW.'` AS '
            .'SELECT `t`.`media_id`, `t`.`lang`, `t`.`title`, `t`.`description` '
            ."FROM `{$source}`.`".self::VIDEO_TEXTS_TABLE.'` `t` '
            ."JOIN `{$source}`.`media_assets` `a` ON `a`.`id` = `t`.`media_id` "
            ."WHERE `t`.`status` = 'approved' AND `t`.`lang` IN ('ar', 'en', 'ku', 'syr') "
            ."AND `a`.`visibility` = 'public' AND `a`.`kind` = 'video'";
    }

    public static function videoLinksViewSql(string $source, string $target): string
    {
        return "CREATE OR REPLACE ALGORITHM=MERGE SQL SECURITY DEFINER VIEW `{$target}`.`".self::VIDEO_LINKS_VIEW.'` AS '
            ."SELECT `video_id` FROM `{$source}`.`content_items` WHERE `video_id` IS NOT NULL";
    }

    /**
     * cPanel mode: one view per table in a separate database, created by the CMS's own database user.
     * Columns as granted, and rows already limited to what the site can show (drafts, unpublished
     * versions and private media never reach our user at all). PublicVisibility still applies on top.
     *
     * @return list<string> CREATE VIEW statements
     */
    public static function viewsSql(string $cms, string $views, string $version): array
    {
        $q = static fn (string $t): string => "`{$cms}`.`{$t}`";
        $published = "SELECT `id` FROM {$q('content_items')} WHERE `status` = 'published'";
        $liveCommittees = "SELECT `id` FROM {$q('committee_versions')} WHERE `version_type` = 'live'";
        $liveProgramme = "SELECT `id` FROM {$q('programme_file_versions')} WHERE `version_type` = 'live'";
        $liveHome = "SELECT `id` FROM {$q('homepage_versions')} WHERE `version_type` = 'live'";
        $filters = [
            'content_items' => "`status` = 'published'",
            'content_translations' => "`content_id` IN ({$published})",
            'content_people' => "`content_id` IN ({$published})",
            'content_tags' => "`content_id` IN ({$published})",
            'people' => '`approved_snapshot_json` IS NOT NULL',
            'media_assets' => "`visibility` = 'public'",
            'media_translations' => "`media_id` IN (SELECT `id` FROM {$q('media_assets')} WHERE `visibility` = 'public')",
            'media_videos' => "`media_id` IN (SELECT `id` FROM {$q('media_assets')} WHERE `visibility` = 'public')",
            'media_captions' => "`media_id` IN (SELECT `id` FROM {$q('media_assets')} WHERE `visibility` = 'public')",
            'menu_versions' => "`version_type` = 'live'",
            'homepage_versions' => "`version_type` = 'live'",
            'homepage_blocks' => "`version_id` IN ({$liveHome})",
            'homepage_block_items' => "`block_id` IN (SELECT `id` FROM {$q('homepage_blocks')} WHERE `version_id` IN ({$liveHome}))",
            'committee_versions' => "`version_type` = 'live'",
            'committee_translations' => "`version_id` IN ({$liveCommittees})",
            'committee_duties' => "`version_id` IN ({$liveCommittees})",
            'committee_members' => "`version_id` IN ({$liveCommittees})",
            'committee_news' => "`version_id` IN ({$liveCommittees})",
            'programme_file_versions' => "`version_type` = 'live'",
            'programme_file_translations' => "`version_id` IN ({$liveProgramme})",
            'programme_file_steps' => "`version_id` IN ({$liveProgramme})",
            'programme_file_news' => "`version_id` IN ({$liveProgramme})",
            'info_documents' => '`live_json` IS NOT NULL',
        ];

        $out = [];
        foreach (self::columns($version) as $table => $columns) {
            $cols = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $columns));
            $where = isset($filters[$table]) ? " WHERE {$filters[$table]}" : '';
            $out[] = "CREATE OR REPLACE SQL SECURITY DEFINER VIEW `{$views}`.`{$table}` AS SELECT {$cols} FROM {$q($table)}{$where}";
        }
        if ($version !== 'v1') {
            $out[] = self::settingsViewSql($cms, $views);
        }
        $out[] = self::mediaViewSql($cms, $views, $version);
        $out[] = self::videoViewSql($cms, $views);
        $out[] = self::videoLinksViewSql($cms, $views);

        if ($version === 'v4') {
            $out[] = self::videoTextsViewSql($cms, $views);
        }

        return $out;
    }

    /** SQL (MySQL 8.0) that creates the settings view; run by a MySQL admin, then granted to our user. */
    public static function settingsViewSql(string $source, ?string $target = null): string
    {
        $target ??= $source;
        $groups = implode(', ', array_map(static fn (string $g): string => "'{$g}'", self::SETTINGS_GROUPS));

        return "CREATE OR REPLACE ALGORITHM=MERGE SQL SECURITY DEFINER VIEW `{$target}`.`".self::SETTINGS_VIEW.'` AS '
            .'SELECT `group_key`, `value_json`, `updated_at` FROM `'.$source.'`.`cms_settings` '
            ."WHERE `group_key` IN ({$groups})";
    }

    /**
     * What's missing for each schema level. Core problems break the app; v2 problems only switch
     * features off.
     *
     * @return array{core: list<string>, v2: list<string>, v3: list<string>, videoTexts: list<string>}
     */
    public static function missing(): array
    {
        $schema = Schema::connection('cms');
        // Not swallowed: if the views can't be listed, the check fails instead of misreporting features.
        $views = array_column($schema->getViews(), 'name');
        $check = static function (array $tables) use ($schema, $views): array {
            $missing = [];
            foreach ($tables as $table => $columns) {
                if (! $schema->hasTable($table) && ! in_array($table, $views, true)) {
                    $missing[] = $table;

                    continue;
                }
                $present = array_map('strtolower', $schema->getColumnListing($table));
                foreach ($columns as $column) {
                    if (! in_array(strtolower($column), $present, true)) {
                        $missing[] = "{$table}.{$column}";
                    }
                }
            }

            return $missing;
        };

        // Views mode (content_items is a view): the video links view is needed too (VIDEO_LINKS_VIEW).
        $core = in_array('content_items', $views, true)
            ? [...self::CORE, self::VIDEO_LINKS_VIEW => self::VIDEO_LINKS_VIEW_COLUMNS] : self::CORE;

        return [
            'core' => $check($core),
            'v2' => $check([...self::V2, self::SETTINGS_VIEW => self::SETTINGS_VIEW_COLUMNS]),
            'v3' => $check([...self::V3, self::MEDIA_VIEW => self::MEDIA_VIEW_COLUMNS, self::VIDEO_VIEW => self::VIDEO_VIEW_COLUMNS]),
            // Not a schema level the app needs: per-language video titles, once the CMS has them.
            'videoTexts' => $check([self::VIDEO_TEXTS_VIEW => self::VIDEO_TEXTS_VIEW_COLUMNS]),
        ];
    }
}
