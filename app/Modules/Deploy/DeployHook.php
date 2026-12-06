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
    /** Only a real Cloudflare Pages deploy hook is ever called (never a placeholder or another host). */
    public const URL_PATTERN = '#^https://api\.cloudflare\.com/client/v4/pages/webhooks/deploy_hooks/[A-Za-z0-9-]{8,100}$#';

    public function configured(): bool
    {
        return self::valid(trim((string) config('site.deploy.hook_url', '')));
    }

    /** Set, but not a Cloudflare deploy hook address (a placeholder, a typo, another host). */
    public function misconfigured(): bool
    {
        $url = trim((string) config('site.deploy.hook_url', ''));

        return $url !== '' && ! self::valid($url);
    }

    public static function valid(string $url): bool
    {
        return preg_match(self::URL_PATTERN, $url) === 1;
    }

    /** DEPLOY_TIMEOUT clamped to 1-30 s: 0 would mean "wait forever" and could outlive the scheduler lock. */
    public static function timeout(): int
    {
        return max(1, min(30, (int) config('site.deploy.timeout_seconds', 10)));
    }

    /** @return array{ok: bool, error: ?string} */
    public function send(): array
    {
        $url = trim((string) config('site.deploy.hook_url', ''));
        if (! self::valid($url)) {
            return ['ok' => false, 'error' => 'Deploy hook is not configured.'];
        }

        try {
            $response = Http::timeout(self::timeout())->connectTimeout(min(10, self::timeout()))
                ->withOptions(['allow_redirects' => false])->post($url);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'Deploy hook request failed ('.class_basename($e).').'];
        }

        return $response->successful()
            ? ['ok' => true, 'error' => null]
            : ['ok' => false, 'error' => 'Deploy hook answered HTTP '.$response->status().'.'];
    }
}
