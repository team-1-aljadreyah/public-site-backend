<?php

declare(strict_types=1);

namespace App\Modules\Cms;

/**
 * The CMS database engine is MySQL 8.0 (cms-backend: README "MySQL 8+", DB_CONNECTION=mysql,
 * cms:export-sql targets server version 8.0.36). Verified against mysql:8.0.46.
 */
final class CmsConnection
{
    /**
     * Runs when every connection opens. MySQL 8.0 syntax; sets @@session.transaction_read_only = 1,
     * so any write fails with error 1792 even if the user had write grants.
     */
    public const INIT_COMMAND = 'SET SESSION TRANSACTION READ ONLY';
}
