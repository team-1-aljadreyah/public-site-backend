<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Cms\CmsTables;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class GrantsSqlCommand extends Command
{
    protected $signature = 'site:grants-sql
        {--user=public_site_ro : MySQL user name}
        {--host=localhost : MySQL host the user connects from}
        {--database=cms_government : CMS database name}
        {--password= : Password for the user (default: a new random one, printed once)}
        {--max-connections=5 : MAX_USER_CONNECTIONS for the user}
        {--require-ssl : Add REQUIRE SSL (use when the API and the CMS database are on different servers)}
        {--schema=v2 : CMS schema: v2 (2026-12-01 upgrade, default) or v1 (the original)}';

    protected $description = 'Print the SQL for DevOps (MySQL 8.0): a read-only user with column-level SELECT on exactly what this app reads (v2 adds a settings view).';

    public function handle(): int
    {
        $name = (string) $this->option('user');
        $hostName = (string) $this->option('host');
        if (! preg_match('/^[A-Za-z0-9_]{1,32}$/', $name) || ! preg_match('/^[A-Za-z0-9.%_-]{1,255}$/', $hostName)) {
            $this->error('--user may use letters, digits and _ (max 32); --host letters, digits and . % _ -.');

            return self::FAILURE;
        }
        $db = (string) $this->option('database');
        if (! preg_match('/^[A-Za-z0-9_]{1,64}$/', $db)) {
            $this->error('--database may use letters, digits and _ only.');

            return self::FAILURE;
        }

        $schema = (string) $this->option('schema');
        if (! in_array($schema, ['v1', 'v2'], true)) {
            $this->error('--schema must be v1 or v2.');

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

        if ($schema === 'v2') {
            // cms_settings is never granted (secret_encrypted = SMTP password, 'email' group = SMTP
            // host/user). A view with only the groups the site shows is granted instead.
            $this->line('-- Only these settings groups: '.implode(', ', CmsTables::SETTINGS_GROUPS).'. The view runs with the rights of the admin who creates it.');
            $this->line(CmsTables::settingsViewSql($db).';');
            $this->line('GRANT SELECT (`'.implode('`, `', CmsTables::SETTINGS_VIEW_COLUMNS)."`) ON `{$db}`.`".CmsTables::SETTINGS_VIEW."` TO {$user}@{$host};");
        }

        return self::SUCCESS;
    }

    private function quote(string $value): string
    {
        return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'";
    }
}
