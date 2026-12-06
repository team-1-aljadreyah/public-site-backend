<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Deploy\DeployHook;
use App\Modules\Deploy\RebuildWatcher;
use App\Modules\PublicApi\SeoFilesBuilder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class WatchChangesCommand extends Command
{
    public const LOCK = 'site:watch-changes';

    protected $signature = 'site:watch-changes {--force : Send a rebuild now, even if nothing changed}';

    protected $description = 'Check the CMS data and content files for public changes and trigger one site rebuild once they settle.';

    public function handle(RebuildWatcher $watcher, DeployHook $hook, SeoFilesBuilder $seo): int
    {
        if ($hook->misconfigured()) {
            // Never print the value: it is a secret even when it is wrong.
            $this->warn('CLOUDFLARE_PAGES_DEPLOY_HOOK is set but is not a Cloudflare Pages deploy hook URL '
                .'(https://api.cloudflare.com/client/v4/pages/webhooks/deploy_hooks/…); no build will be started.');
        }
        // One watcher at a time, also when someone runs this by hand next to the cron (both would load
        // the same state and call the hook twice). Expires after 10 minutes like the scheduler's lock.
        $lock = Cache::lock(self::LOCK, 600);
        if (! $lock->get()) {
            $this->line('Rebuild watcher: already running');

            return self::SUCCESS;
        }
        try {
            $now = now();
            // The SEO files are written before the hook is called, so the build never picks up old ones.
            $status = $watcher->tick($now, (bool) $this->option('force'), fn () => $seo->writeToDisk($now));
            if ($status === RebuildWatcher::INITIALIZED) {
                $seo->writeToDisk($now);
            }
        } finally {
            $lock->release();
        }
        $this->line("Rebuild watcher: {$status}");

        return $status === RebuildWatcher::FAILED ? self::FAILURE : self::SUCCESS;
    }
}
