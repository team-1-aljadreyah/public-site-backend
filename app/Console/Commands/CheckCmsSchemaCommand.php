<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Cms\CmsFeatures;
use App\Modules\Cms\CmsServer;
use App\Modules\Cms\CmsTables;
use App\Modules\Cms\PublicVisibility as V;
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
        // Every MySQL session must start read-only (CmsConnection::INIT_COMMAND).
        if (V::db()->getDriverName() === 'mysql') {
            if ((int) (V::db()->selectOne('select @@session.transaction_read_only as v')->v ?? 0) !== 1) {
                $this->error('The CMS database session is not read-only: check CmsConnection::INIT_COMMAND in config/database.php.');

                return self::FAILURE;
            }
            $this->info('CMS database session: read-only.');
        }

        ['core' => $core, 'v2' => $v2, 'v3' => $v3, 'videoTexts' => $videoTexts] = CmsTables::missing();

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

        // Per-language video titles: not in the CMS yet (proposed: docs/backend.md §3.3).
        if ($videoTexts === []) {
            $this->info('Per-language video titles: on (approved titles from '.CmsTables::VIDEO_TEXTS_VIEW.').');
        } else {
            $this->warn('Per-language video titles: not yet. Videos have the CMS\'s single name, in Arabic only. When the CMS has '
                .CmsTables::VIDEO_TEXTS_TABLE.', run php artisan site:grants-sql --schema=v4 (creates '.CmsTables::VIDEO_TEXTS_VIEW.').');
        }

        $fail = ($this->option('require-v2') && $v2 !== []) || ($this->option('require-v3') && ($v2 !== [] || $v3 !== []));

        return $fail ? self::FAILURE : self::SUCCESS;
    }
}
