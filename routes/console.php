<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

// cPanel cron, every minute: * * * * * cd /home/ACCOUNT/apps/public-site-backend && php artisan schedule:run

// The lock expires after 10 minutes (not Laravel's default 24 hours), so a run killed by the
// host's CPU/memory limits can't silence rebuilds for a day.
Schedule::command('site:watch-changes')
    ->everyMinute()
    ->withoutOverlapping(10);

// The rate limiter keeps one small file per client in the file cache; remove expired ones so
// many different clients can't fill the account's inode quota.
Schedule::command('site:prune-cache')
    ->hourly()
    ->withoutOverlapping(10);
