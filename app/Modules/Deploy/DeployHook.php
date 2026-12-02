<?php

declare(strict_types=1);

namespace App\Modules\Deploy;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Calls the Cloudflare Pages deploy hook. The URL is a secret:
 * it is never logged, never put in an error message and never returned by the API.
 */
final class DeployHook
{
    public function configured(): bool
    {
        return trim((string) config('site.deploy.hook_url', '')) !== '';
    }

    /** @return array{ok: bool, error: ?string} */
    public function send(): array
    {
        $url = trim((string) config('site.deploy.hook_url', ''));
        if ($url === '') {
            return ['ok' => false, 'error' => 'Deploy hook is not configured.'];
        }

        try {
            $response = Http::timeout((int) config('site.deploy.timeout_seconds', 10))->post($url);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'Deploy hook request failed ('.class_basename($e).').'];
        }

        return $response->successful()
            ? ['ok' => true, 'error' => null]
            : ['ok' => false, 'error' => 'Deploy hook answered HTTP '.$response->status().'.'];
    }
}
