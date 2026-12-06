<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Modules\Forms\FormGuard;
use App\Modules\Forms\Limiter;
use App\Support\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global, before routing (runs after BuildToken has marked the site's build):
 * - The build (valid X-Build-Token) is never limited.
 * - Every other request — /health, failed token attempts, unknown paths anywhere, OPTIONS and write
 *   methods — counts against ONE low per-client limit, then 429 with Retry-After. A shared build IP
 *   can't lock the build out (the build carries the token).
 * - Only GET and HEAD exist; anything else is 405 here, after being counted.
 *
 * Clients are keyed by IPv4 address, or by IPv6 /64 (one customer usually owns a whole /64, so
 * keying full IPv6 addresses would give an attacker unlimited buckets).
 */
class GuardRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! BuildToken::isBuild($request)) {
            $key = 'untrusted:'.self::clientKey((string) $request->ip());
            $max = max(1, (int) config('site.untrusted_per_minute', 30));

            Limiter::hit($key, $max, 60); // check and count in one locked step
        }

        // POST only on the form paths; everything else is read-only.
        if ($request->getMethod() === 'POST' && FormGuard::isFormPath($request)) {
            return $next($request);
        }
        // A browser's CORS preflight for a form (already counted above): HandleCors answers it next.
        if ($request->getMethod() === 'OPTIONS' && FormGuard::isFormPath($request) && $request->headers->has('Access-Control-Request-Method')) {
            return $next($request);
        }
        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            throw new ApiException(405, 'This API is read-only.', 'METHOD_NOT_ALLOWED', headers: ['Allow' => 'GET, HEAD']);
        }

        return $next($request);
    }

    /**
     * The rate-limit key for a client: an IPv4 address as is, an IPv6 address by its /64 (one home or
     * server usually holds a whole /64). IPv6 forms that only carry an IPv4 address are keyed by that
     * IPv4, so all IPv4 visitors never share one bucket: IPv4-mapped (::ffff:a.b.c.d), the old
     * IPv4-compatible form (::a.b.c.d) and Teredo (2001:0::/32, whose clients share their server's /64).
     */
    public static function clientKey(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $bin = inet_pton($ip);
            if ($bin !== false) {
                $ipv4 = self::embeddedIpv4($bin);

                return $ipv4 ?? bin2hex(substr($bin, 0, 8)).'::/64';
            }
        }

        return $ip !== '' ? $ip : 'unknown';
    }

    /** The IPv4 address an IPv6 address only wraps, or null. $bin is 16 bytes. */
    private static function embeddedIpv4(string $bin): ?string
    {
        $last = substr($bin, 12, 4);
        if (str_starts_with($bin, str_repeat("\0", 10)."\xff\xff")) {
            return inet_ntop($last) ?: null; // ::ffff:a.b.c.d
        }
        // ::a.b.c.d, but not :: or ::1 (and nothing below 0.1.0.0, which is not a real IPv4 client).
        if (str_starts_with($bin, str_repeat("\0", 12)) && ord($bin[12]) | ord($bin[13])) {
            return inet_ntop($last) ?: null;
        }
        if (str_starts_with($bin, "\x20\x01\x00\x00")) {
            return inet_ntop($last ^ "\xff\xff\xff\xff") ?: null; // Teredo: the client's IPv4, inverted
        }

        return null;
    }
}
