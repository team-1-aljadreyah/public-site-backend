<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Modules\Forms\FormGuard;
use App\Support\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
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

            if (RateLimiter::tooManyAttempts($key, $max)) {
                $retry = max(1, RateLimiter::availableIn($key));

                throw new ApiException(429, 'Too many requests. Please wait and try again.', 'RATE_LIMITED', headers: ['Retry-After' => (string) $retry]);
            }
            RateLimiter::hit($key, 60);
        }

        // POST only on the form paths; everything else is read-only.
        if ($request->getMethod() === 'POST' && FormGuard::isFormPath($request)) {
            return $next($request);
        }
        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            throw new ApiException(405, 'This API is read-only.', 'METHOD_NOT_ALLOWED', headers: ['Allow' => 'GET, HEAD']);
        }

        return $next($request);
    }

    public static function clientKey(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $bin = inet_pton($ip);
            if ($bin !== false) {
                return bin2hex(substr($bin, 0, 8)).'::/64';
            }
        }

        return $ip !== '' ? $ip : 'unknown';
    }
}
