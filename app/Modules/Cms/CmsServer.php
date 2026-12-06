<?php

declare(strict_types=1);

namespace App\Modules\Cms;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The CMS database must be MySQL 8.0 or newer: that is what this app is built and tested for
 * (column grants, views, the read-only session). MariaDB is not supported.
 *
 * - `site:check-cms-schema` fails with a clear message naming the server found (DevOps runs it
 *   when installing and after every CMS release).
 * - The running API does not stop: when it first connects (checked at most once an hour) it logs
 *   a warning naming the server, so the site keeps working while the server question is settled.
 *   The real protection doesn't depend on the engine: the user has SELECT grants only.
 */
class CmsServer
{
    public const CACHE_KEY = 'cms-server-check';

    /** The server's version string, e.g. "8.0.46" or "10.11.20-MariaDB"; null for SQLite (the test suite). */
    public function version(): ?string
    {
        $connection = DB::connection('cms');
        if ($connection->getDriverName() === 'sqlite') {
            return null;
        }

        return (string) $connection->selectOne('select version() as v')->v;
    }

    public static function supported(string $version): bool
    {
        return stripos($version, 'mariadb') === false
            && preg_match('/^(\d+)\./', $version, $m) === 1 && (int) $m[1] >= 8;
    }

    /** The problem as one clear sentence, or null when the server is fine (or is the test SQLite). */
    public function problem(): ?string
    {
        $version = $this->version();
        if ($version === null || self::supported($version)) {
            return null;
        }

        return "The CMS database server is \"{$version}\", but this app needs MySQL 8.0 or newer"
            .(stripos($version, 'mariadb') !== false ? ' (MariaDB is not supported)' : '')
            .'. Run SELECT VERSION(); on the CMS database and see README.md, "DevOps checklist".';
    }

    /** For the running app: logs a warning (at most once an hour), never throws. */
    public function warnIfUnsupported(): void
    {
        try {
            Cache::remember(self::CACHE_KEY, 3600, function (): bool {
                $problem = $this->problem();
                if ($problem !== null) {
                    Log::warning($problem);
                }

                return $problem === null;
            });
        } catch (Throwable) {
            // A failing check must never take the API down; site:check-cms-schema reports it.
        }
    }
}
