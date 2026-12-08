<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

// cPanel cron, every minute: * * * * * cd /home/ACCOUNT/apps/public-site-backend && php artisan schedule:run

// The lock expires after 10 minutes (not Laravel's default 24 hours), so a run killed by the
// host's CPU/memory limits can't silence rebuilds for a day.
Schedule::command('site:watch-changes')
    ->everyMinute()
    ->withoutOverlapping(10);

// The CMS schema (and server: MySQL 8.0+) is checked every hour, as for the live CMS (--require-v3):
// a CMS release that drops a column we read, a lost grant or a missing view is logged as an error
// within the hour instead of silently turning features off.
Schedule::command('site:check-cms-schema --require-v3')
    ->hourly()
    ->withoutOverlapping(10)
    ->onFailure(static fn () => Log::error('site:check-cms-schema --require-v3 failed: run it by hand to see what is missing.'));

// The rate limiter keeps one small file per client in the file cache; remove expired ones so
// many different clients can't fill the account's inode quota.
Schedule::command('site:prune-cache')
    ->hourly()
    ->withoutOverlapping(10)
    ->onFailure(static fn () => Log::error('site:prune-cache failed: expired cache files are piling up; run it by hand to see why.'));
