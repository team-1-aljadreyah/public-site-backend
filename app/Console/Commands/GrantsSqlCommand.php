<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Cms\CmsTables;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class GrantsSqlCommand extends Command
{
    protected $signature = 'site:grants-sql
        {--mode=grants : grants (a MySQL admin creates the user and column grants) or views (shared cPanel: the CMS account user creates views in a second database)}
        {--user=public_site_ro : MySQL user name (grants mode)}
        {--host=localhost : MySQL host the user connects from (grants mode)}
        {--database=cms_government : CMS database name}
        {--views-database= : Views mode: the second database that holds only the views (e.g. account_publicsite)}
        {--password= : Grants mode: password for the user (default: a new random one, printed once)}
        {--max-connections=5 : Grants mode: MAX_USER_CONNECTIONS for the user}
        {--require-ssl : Grants mode: add REQUIRE SSL (when the API and the CMS database are on different servers)}
        {--schema=v3 : CMS schema: v3 (the live CMS, default), v4 (v3 + per-language video titles, once the CMS has media_video_translations), v2 (2026-12-01 upgrade) or v1 (the original)}';

    protected $description = 'Print the SQL for DevOps (MySQL 8.0): read-only access to exactly what this app reads, as column grants or as views (cPanel).';

    public function handle(): int
    {
        $db = (string) $this->option('database');
        $schema = (string) $this->option('schema');
        $mode = (string) $this->option('mode');
        if (! self::name($db) || ! in_array($schema, ['v1', 'v2', 'v3', 'v4'], true) || ! in_array($mode, ['grants', 'views'], true)) {
            $this->error('--database: letters, digits and _ only; --schema: v1, v2, v3 or v4; --mode: grants or views.');

            return self::FAILURE;
        }

        return $mode === 'views' ? $this->views($db, $schema) : $this->grants($db, $schema);
    }

    /** Shared cPanel: no CREATE USER / GRANT, but the CMS account user can create views. */
    private function views(string $cms, string $schema): int
    {
        $views = (string) $this->option('views-database');
        if (! self::name($views) || $views === $cms) {
            $this->error('--views-database is required in views mode: a second, empty database (letters, digits and _).');

            return self::FAILURE;
        }

        $this->line('-- cPanel setup for the public site backend (MySQL 8.0). Steps:');
        $this->line("--  1. cPanel > MySQL Databases: create the database {$views}; add the CMS's database user to it with ALL PRIVILEGES.");
        $this->line("--  2. Run the statements below in phpMyAdmin AS THE CMS'S DATABASE USER (it owns the views; no admin needed).");
        $this->line("--  3. cPanel: create a new user for this app and add it to {$views} ONLY, with SELECT ticked and nothing else.");
        $this->line("--     Never give it any privilege on {$cms}.");
        $this->line("--  4. This app's .env: CMS_DB_DATABASE={$views}, CMS_DB_USERNAME/PASSWORD = that new user.");
        $this->line('-- Each view has only the columns this app reads, and only rows the site may show (no drafts, no');
        $this->line('-- unpublished versions, no private media, 4 settings groups). Re-run after every update of this app.');
        foreach (CmsTables::viewsSql($cms, $views, $schema) as $sql) {
            $this->line($sql.';');
        }

        return self::SUCCESS;
    }

    /** A MySQL admin creates the user and column-level grants. */
    private function grants(string $db, string $schema): int
    {
        $name = (string) $this->option('user');
        $hostName = (string) $this->option('host');
        if (! preg_match('/^[A-Za-z0-9_]{1,32}$/', $name) || ! preg_match('/^[A-Za-z0-9.%_-]{1,255}$/', $hostName)) {
            $this->error('--user may use letters, digits and _ (max 32); --host letters, digits and . % _ -.');

            return self::FAILURE;
        }

        $password = (string) ($this->option('password') ?? '');
        $generated = $password === '';
        if ($generated) {
            $password = Str::password(32, symbols: false);
        } elseif (strlen($password) < 16) {
            $this->error('--password must be at least 16 characters.');

            return self::FAILURE;
        }

        $user = $this->quote($name);
        $host = $this->quote($hostName);
        $max = max(1, (int) $this->option('max-connections'));
        $ssl = $this->option('require-ssl') ? ' REQUIRE SSL' : '';

        $this->line('-- Read-only user for the public site backend. Run as a MySQL admin on the CMS server.');
        if ($generated) {
            $this->line("-- The password below was generated for you: put it only in this app's .env (CMS_DB_PASSWORD).");
        }
        $this->line("CREATE USER {$user}@{$host} IDENTIFIED BY {$this->quote($password)}{$ssl} WITH MAX_USER_CONNECTIONS {$max};");

        foreach (CmsTables::columns($schema) as $table => $columns) {
            $cols = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $columns));
            $this->line("GRANT SELECT ({$cols}) ON `{$db}`.`{$table}` TO {$user}@{$host};");
        }

        if ($schema !== 'v1') {
            // cms_settings is never granted (secret_encrypted = SMTP password, 'email' group = SMTP
            // host/user). A view with only the groups the site shows is granted instead.
            $this->line('-- Only these settings groups: '.implode(', ', CmsTables::SETTINGS_GROUPS).'. The view runs with the rights of the admin who creates it.');
            $this->line(CmsTables::settingsViewSql($db).';');
            $this->line('GRANT SELECT (`'.implode('`, `', CmsTables::SETTINGS_VIEW_COLUMNS)."`) ON `{$db}`.`".CmsTables::SETTINGS_VIEW."` TO {$user}@{$host};");
        }

        // Public media only (never a private file's location): media library ids → public URLs.
        $this->line('-- Public media only (no private files): their storage key and size, for public image/file URLs.');
        $this->line(CmsTables::mediaViewSql($db, $db, $schema).';');
        $this->line('GRANT SELECT (`'.implode('`, `', CmsTables::MEDIA_VIEW_COLUMNS)."`) ON `{$db}`.`".CmsTables::MEDIA_VIEW."` TO {$user}@{$host};");

        // Public videos' titles only (never other files' names).
        $this->line("-- Public videos only: their title (the CMS keeps it as the media item's name).");
        $this->line(CmsTables::videoViewSql($db, $db).';');
        $this->line('GRANT SELECT (`'.implode('`, `', CmsTables::VIDEO_VIEW_COLUMNS)."`) ON `{$db}`.`".CmsTables::VIDEO_VIEW."` TO {$user}@{$host};");

        if ($schema === 'v4') {
            // Approved per-language video texts of public videos only (never drafts or private videos).
            $this->line('-- Per-language video titles: approved rows of public videos only (needs the CMS\'s '.CmsTables::VIDEO_TEXTS_TABLE.').');
            $this->line(CmsTables::videoTextsViewSql($db, $db).';');
            $this->line('GRANT SELECT (`'.implode('`, `', CmsTables::VIDEO_TEXTS_VIEW_COLUMNS)."`) ON `{$db}`.`".CmsTables::VIDEO_TEXTS_VIEW."` TO {$user}@{$host};");
        }

        return self::SUCCESS;
    }

    private static function name(string $value): bool
    {
        return preg_match('/^[A-Za-z0-9_]{1,64}$/', $value) === 1;
    }

    private function quote(string $value): string
    {
        return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'";
    }
}
