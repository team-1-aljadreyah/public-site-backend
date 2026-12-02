<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class PruneCacheCommand extends Command
{
    protected $signature = 'site:prune-cache';

    protected $description = 'Delete expired entries from the file cache (rate-limit counters, health check).';

    public function handle(): int
    {
        $dir = (string) config('cache.stores.file.path', storage_path('framework/cache/data'));
        if (! File::isDirectory($dir)) {
            $this->line('Pruned 0 expired cache files.');

            return self::SUCCESS;
        }

        $now = time();
        $deleted = 0;
        foreach (File::allFiles($dir) as $file) {
            // Laravel's file cache starts each file with its 10-digit expiry timestamp.
            $handle = @fopen($file->getPathname(), 'rb');
            $head = $handle !== false ? (string) fread($handle, 10) : '';
            if ($handle !== false) {
                fclose($handle);
            }
            if (ctype_digit($head) && (int) $head !== 0 && (int) $head < $now && @unlink($file->getPathname())) {
                $deleted++;
            }
        }

        // Remove the now-empty two-level hash directories.
        foreach (array_reverse(File::directories($dir)) as $sub) {
            foreach (File::directories($sub) as $leaf) {
                if (File::isEmptyDirectory($leaf)) {
                    @rmdir($leaf);
                }
            }
            if (File::isEmptyDirectory($sub)) {
                @rmdir($sub);
            }
        }

        $this->line("Pruned {$deleted} expired cache files.");

        return self::SUCCESS;
    }
}
