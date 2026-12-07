<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Deploy\DeployHook;
use App\Modules\Deploy\RebuildWatcher;
use App\Modules\PublicApi\SeoFilesBuilder;
use Illuminate\Console\Command;

class WatchChangesCommand extends Command
{
    protected $signature = 'site:watch-changes {--force : Send a rebuild now, even if nothing changed}';

    protected $description = 'Check the CMS data and content files for public changes and trigger one site rebuild once they settle.';

    public function handle(RebuildWatcher $watcher, DeployHook $hook, SeoFilesBuilder $seo): int
    {
        if ($hook->misconfigured()) {
            // Never print the value: it is a secret even when it is wrong.
            $this->warn('CLOUDFLARE_PAGES_DEPLOY_HOOK is set but is not a Cloudflare Pages deploy hook URL '
                .'(https://api.cloudflare.com/client/v4/pages/webhooks/deploy_hooks/…); no build will be started.');
        }
        $now = now();
        $status = $watcher->tick($now, (bool) $this->option('force'));
        if (! app()->runningUnitTests() && in_array($status, [RebuildWatcher::INITIALIZED, RebuildWatcher::SENT], true)) {
            $seo->writeToDisk($now);
        }
        $this->line("Rebuild watcher: {$status}");

        return $status === RebuildWatcher::FAILED ? self::FAILURE : self::SUCCESS;
    }
}
