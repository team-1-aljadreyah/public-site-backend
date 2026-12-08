<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class PruneCacheCommand extends Command
{
    protected $signature = 'site:prune-cache';

    protected $description = 'Delete expired entries from the file cache (rate-limit counters, health check) and its locks.';

    public function handle(): int
    {
        $data = (string) config('cache.stores.file.path', storage_path('framework/cache/data'));
        // Locks have their own folder; releasing one deletes its file but leaves its two hash folders.
        $locks = (string) config('cache.stores.file.lock_path', $data);
        $deleted = 0;
        foreach (array_unique([$data, $locks]) as $dir) {
            $deleted += $this->prune($dir);
        }

        $this->line("Pruned {$deleted} expired cache files.");

        return self::SUCCESS;
    }

    private function prune(string $dir): int
    {
        if (! File::isDirectory($dir)) {
            return 0;
        }

        $now = time();
        $deleted = 0;
        // Walk the folder as a stream and delete as we go: File::allFiles() would build (and sort) one
        // object per file first, so the memory this job needs would grow with the very file count it
        // exists to bound, and enough anonymous clients could make every run fail.
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
        );
        foreach ($files as $path) {
            if (! is_string($path) || is_link($path) || ! is_file($path)) {
                continue;
            }
            // Laravel's file cache starts each file with its 10-digit expiry timestamp.
            $handle = @fopen($path, 'rb');
            $head = $handle !== false ? (string) fread($handle, 10) : '';
            if ($handle !== false) {
                fclose($handle);
            }
            if (ctype_digit($head) && (int) $head !== 0 && (int) $head < $now && @unlink($path)) {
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

        return $deleted;
    }
}
