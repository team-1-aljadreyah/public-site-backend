<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\ContentFiles\ContentFiles;
use Illuminate\Console\Command;

class CheckContentCommand extends Command
{
    protected $signature = 'site:check-content';

    protected $description = 'Validate the JSON files in content/ (run before every merge).';

    public function handle(ContentFiles $files): int
    {
        $problems = $files->problems();

        if ($problems === []) {
            $this->info('content/: '.count($files->all()).' files, all valid.');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        return self::FAILURE;
    }
}
