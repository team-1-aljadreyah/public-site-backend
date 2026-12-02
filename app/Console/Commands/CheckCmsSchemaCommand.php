<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Cms\CmsTables;
use Illuminate\Console\Command;

class CheckCmsSchemaCommand extends Command
{
    protected $signature = 'site:check-cms-schema {--require-v2 : Also fail when a v2 feature is not readable}';

    protected $description = 'Check that every CMS table/column this app reads still exists and is readable (run after each CMS release).';

    public function handle(): int
    {
        ['core' => $core, 'v2' => $v2] = CmsTables::missing();

        if ($core !== []) {
            $this->error('CMS schema changed. Missing or not readable:');
            foreach ($core as $item) {
                $this->line("  - {$item}");
            }

            return self::FAILURE;
        }

        if ($v2 === []) {
            $this->info('CMS schema v2: all '.count(CmsTables::columns('v2')).' tables, the settings view and their columns are readable.');

            return self::SUCCESS;
        }

        $this->info('CMS schema: all '.count(CmsTables::CORE).' core tables and their columns are readable.');
        $this->warn('v2 features are off (missing or not granted):');
        foreach ($v2 as $item) {
            $this->line("  - {$item}");
        }

        return $this->option('require-v2') ? self::FAILURE : self::SUCCESS;
    }
}
