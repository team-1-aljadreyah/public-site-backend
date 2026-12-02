<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Deploy\RebuildWatcher;
use Illuminate\Console\Command;

class WatchChangesCommand extends Command
{
    protected $signature = 'site:watch-changes {--force : Send a rebuild now, even if nothing changed}';

    protected $description = 'Check the CMS data and content files for public changes and trigger one site rebuild once they settle.';

    public function handle(RebuildWatcher $watcher): int
    {
        $status = $watcher->tick(now(), (bool) $this->option('force'));
        $this->line("Rebuild watcher: {$status}");

        return $status === RebuildWatcher::FAILED ? self::FAILURE : self::SUCCESS;
    }
}
