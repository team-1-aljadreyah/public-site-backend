<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class HealthController extends Controller
{
    /**
     * Is the API up, and can it reach the CMS database? Says nothing else.
     * Open without the token, so the database check is cached for 30 s, and only one request at a
     * time runs it (the others answer at once instead of each opening a connection and waiting on a
     * stalled database). The connection itself times out after CMS_DB_CONNECT_TIMEOUT seconds.
     */
    public function __invoke(): JsonResponse
    {
        $ok = Cache::get('health:cms-db');
        if (! is_bool($ok)) {
            $lock = Cache::lock('health:cms-db:probe', 30);
            if ($lock->get()) {
                try {
                    $ok = self::probe();
                    Cache::put('health:cms-db', $ok, 30);
                } finally {
                    $lock->release();
                }
            } else {
                // Another request is checking right now: don't start a second check.
                $ok = Cache::get('health:cms-db') === true;
            }
        }

        return response()->json(['ok' => $ok], $ok ? 200 : 503);
    }

    private static function probe(): bool
    {
        try {
            DB::connection('cms')->select('select 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
