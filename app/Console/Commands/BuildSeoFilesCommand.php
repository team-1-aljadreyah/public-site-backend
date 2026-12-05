<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\PublicApi\SeoFilesBuilder;
use Illuminate\Console\Command;

class BuildSeoFilesCommand extends Command
{
    protected $signature = 'site:build-seo';

    protected $description = 'Build canonical sitemap.xml and robots.txt on the backend disk from published CMS data.';

    public function handle(SeoFilesBuilder $builder): int
    {
        $result = $builder->writeToDisk(now());
        $this->line("Built sitemap.xml ({$result['sitemapBytes']} bytes) -> {$result['sitemapPath']}");
        $this->line("Built robots.txt ({$result['robotsBytes']} bytes) -> {$result['robotsPath']}");

        return self::SUCCESS;
    }
}
