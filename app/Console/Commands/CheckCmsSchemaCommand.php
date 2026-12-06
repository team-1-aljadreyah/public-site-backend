<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Cms\CmsFeatures;
use App\Modules\Cms\CmsServer;
use App\Modules\Cms\CmsTables;
use Illuminate\Console\Command;

class CheckCmsSchemaCommand extends Command
{
    protected $signature = 'site:check-cms-schema
        {--require-v2 : Also fail when a v2 feature is not readable}
        {--require-v3 : Also fail when a v2 or v3 feature is not readable (the live CMS)}';

    protected $description = 'Check that every CMS table/column this app reads still exists and is readable (run after each CMS release).';

    public function handle(CmsFeatures $features, CmsServer $server): int
    {
        // First the engine: MySQL 8.0+ only. Anything else (MariaDB, MySQL 5.7) fails here, by name.
        $problem = $server->problem();
        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }
        if (($version = $server->version()) !== null) {
            $this->info("CMS database server: MySQL {$version}.");
        }

        ['core' => $core, 'v2' => $v2, 'v3' => $v3] = CmsTables::missing();

        if ($core !== []) {
            $this->error('CMS schema changed. Missing or not readable:');
            foreach ($core as $item) {
                $this->line("  - {$item}");
            }

            return self::FAILURE;
        }

        $level = $v2 !== [] ? 'v1' : ($v3 !== [] ? 'v2' : 'v3');
        $this->info("CMS schema {$level}: all ".count(CmsTables::columns($level)).' tables and their columns are readable.');
        foreach (['v2' => $v2, 'v3' => $v3] as $name => $missing) {
            if ($missing !== []) {
                $this->warn("{$name} features are off (missing or not granted):");
                foreach ($missing as $item) {
                    $this->line("  - {$item}");
                }
            }
        }
        if (! $features->mediaLibrary() && $v3 === []) {
            $this->warn('Media library pictures are off: set SITE_MEDIA_BASE_URL (the CMS\'s public media address).');
        }

        $fail = ($this->option('require-v2') && $v2 !== []) || ($this->option('require-v3') && ($v2 !== [] || $v3 !== []));

        return $fail ? self::FAILURE : self::SUCCESS;
    }
}
