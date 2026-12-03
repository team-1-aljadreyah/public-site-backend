<?php

declare(strict_types=1);

namespace App\Modules\Forms;

use App\Http\Middleware\GuardRequests;
use App\Support\Exceptions\ApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The gates in front of every form, before anything is checked or forwarded:
 * the site's origin, the request size, and limits per IP (IPv6 per /64), per phone and per e-mail.
 * Phones and e-mails are only ever used as keyed hashes in the limiter, never stored as such.
 */
final class FormGuard
{
    /** Paths (under /api/v1) that accept POST and CORS. Everything else stays GET/HEAD only. */
    public const PATHS = [
        'api/v1/public/contact-messages',
        'api/v1/public/petitions',
        'api/v1/public/newsletter/subscribe',
        'api/v1/public/newsletter/confirm',
        'api/v1/public/newsletter/unsubscribe',
    ];

    /** Bytes per request: petitions carry files; the rest are small JSON. */
    public const MAX_PETITION_BYTES = 16 * 1024 * 1024;

    public const MAX_JSON_BYTES = 32 * 1024;

    /** [max, seconds] per IP (or /64) for each form. */
    public const IP_LIMITS = [
        'petition' => [[3, 3600], [6, 86400]],
        'contact' => [[5, 3600]],
        'newsletter' => [[5, 3600]],
        'newsletter-link' => [[10, 3600]],
    ];

    public static function isFormPath(Request $request): bool
    {
        return in_array(trim($request->path(), '/'), self::PATHS, true);
    }

    /** @return list<string> exact https origins, e.g. https://mp.ama8.uk */
    public static function origins(): array
    {
        return self::parseOrigins((string) config('site.forms.origins', ''));
    }

    /** @return list<string> the valid https origins of a comma-separated list (anything else dropped) */
    public static function parseOrigins(string $list): array
    {
        $out = [];
        foreach (explode(',', $list) as $o) {
            $o = rtrim(trim($o), '/');
            if (preg_match('#^https://[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+(:\d{1,5})?$#', $o)) {
                $out[] = $o;
            }
        }

        return array_values(array_unique($out));
    }

    /** @return list<string> */
    public static function hostnames(): array
    {
        return array_values(array_unique(array_map(static fn (string $o): string => (string) parse_url($o, PHP_URL_HOST), self::origins())));
    }

    public function check(Request $request, string $form, int $maxBytes): void
    {
        // The browser's Origin must be one of the site's (CORS is only the browser's side of this).
        if (! in_array((string) $request->headers->get('Origin'), self::origins(), true)) {
            throw new ApiException(403, 'Forbidden.', 'FORBIDDEN');
        }
        $length = $request->headers->get('Content-Length');
        if ($length === null || ! ctype_digit($length) || (int) $length > $maxBytes) {
            throw new ApiException(413, 'The request is too large.', 'TOO_LARGE');
        }
        foreach (self::IP_LIMITS[$form] as $i => [$max, $seconds]) {
            $this->limit("form:{$form}:{$i}:".GuardRequests::clientKey((string) $request->ip()), $max, $seconds);
        }
    }

    /** Per phone / per e-mail, after the form is valid. */
    public function limitValue(string $name, string $value, int $max, int $seconds): void
    {
        $this->limit("form:{$name}:".hash_hmac('sha256', $value, (string) config('app.key')), $max, $seconds);
    }

    private function limit(string $key, int $max, int $seconds): void
    {
        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw new ApiException(429, 'Too many requests. Please wait and try again.', 'RATE_LIMITED',
                headers: ['Retry-After' => (string) max(1, RateLimiter::availableIn($key))]);
        }
        RateLimiter::hit($key, $seconds);
    }
}
