<?php

declare(strict_types=1);

namespace App\Modules\Forms;

use App\Http\Middleware\GuardRequests;
use App\Support\Exceptions\ApiException;
use Illuminate\Http\Request;

/**
 * The gates in front of every form, before anything is checked or forwarded:
 * the site's origin, the request size, and limits per IP (IPv6 per /64), per phone and per e-mail.
 * Phones and e-mails are only ever used as keyed hashes (FORMS_LIMITER_KEY) in the limiter, never stored as such.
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
            Limiter::hit("form:{$form}:{$i}:".GuardRequests::clientKey((string) $request->ip()), $max, $seconds);
        }
    }

    /**
     * Per phone / per e-mail, after the form is valid: runs $send and charges the limit only if it
     * succeeds. The key is the value AND the sender's IP (or /64), so someone else typing a
     * citizen's phone or e-mail spends their own quota, never the citizen's. The attempt is
     * reserved first (so parallel requests can't overshoot) and given back if $send fails.
     *
     * @template T
     *
     * @param  callable(): T  $send
     * @return T
     */
    /**
     * Like withValueLimit(), for one value whatever the client (no IP in the key), with several
     * windows: e.g. one address can't be sent confirmation e-mails over and over from many IPs.
     *
     * @template T
     *
     * @param  list<array{0: int, 1: int}>  $limits  [max, seconds] pairs
     * @param  callable(): T  $send
     * @return T
     */
    public function withGlobalValueLimit(string $name, string $value, array $limits, callable $send): mixed
    {
        $keys = [];
        try {
            foreach ($limits as $i => [$max, $seconds]) {
                $key = "form:{$name}:{$i}:".Limiter::digest($value);
                Limiter::hit($key, $max, $seconds);
                $keys[$key] = $seconds;
            }

            return $send();
        } catch (\Throwable $e) {
            foreach ($keys as $key => $seconds) {
                Limiter::refund($key, $seconds);
            }

            throw $e;
        }
    }

    public function withValueLimit(Request $request, string $name, string $value, int $max, int $seconds, callable $send): mixed
    {
        $key = "form:{$name}:".Limiter::digest($value."\n".GuardRequests::clientKey((string) $request->ip()));
        Limiter::hit($key, $max, $seconds);
        try {
            return $send();
        } catch (\Throwable $e) {
            Limiter::refund($key, $seconds);

            throw $e;
        }
    }
}
