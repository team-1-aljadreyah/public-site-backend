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
     * Open without the token, so the database check is cached for 30 s: calling /health many
     * times can't open many connections to the CMS database.
     */
    public function __invoke(): JsonResponse
    {
        $ok = Cache::remember('health:cms-db', 30, static function (): bool {
            try {
                DB::connection('cms')->select('select 1');

                return true;
            } catch (Throwable) {
                return false;
            }
        });

        return response()->json(['ok' => $ok], $ok ? 200 : 503);
    }
}
