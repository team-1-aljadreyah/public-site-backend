<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Modules\Forms\Secrets;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step 1 of 2 (global, before routing): checks X-Build-Token and marks the request as the site's build.
 * It never rejects anything itself:
 *   - GuardRequests lets marked requests through unlimited and limits everything else
 *     (health checks, missing/wrong tokens, unknown paths) per client, so the token can't be
 *     brute-forced and the server can't be flooded;
 *   - RequireBuildToken (step 2) then answers 401 on every endpoint except /health.
 *
 * Fails closed: with no token configured (or one shorter than MIN_LENGTH) nothing is ever marked.
 * The token is compared in constant time and never logged or echoed.
 */
class BuildToken
{
    public const HEADER = 'X-Build-Token';

    public const ATTRIBUTE = 'site.build';

    /** Shorter configured tokens are ignored: too easy to guess. */
    public const MIN_LENGTH = 32;

    /** …and so are tokens with too few different characters ("aaaa…", "abab…"). */
    public const MIN_DISTINCT = 8;

    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set(self::ATTRIBUTE, self::matches($request->headers->get(self::HEADER)));

        return $next($request);
    }

    public static function isBuild(Request $request): bool
    {
        return $request->attributes->get(self::ATTRIBUTE) === true;
    }

    public static function configured(): ?string
    {
        $token = trim((string) config('site.build_token', ''));

        // Same rules as the other secrets: not weak, and not a copy of APP_KEY, the deploy hook or a form key
        // (the build token is a Cloudflare Pages build secret: it must not carry any other secret there).
        return strlen($token) >= self::MIN_LENGTH && count(array_unique(str_split($token))) >= self::MIN_DISTINCT
            && ! Secrets::weak($token) && ! Secrets::reused($token, 'build') ? $token : null;
    }

    private static function matches(?string $sent): bool
    {
        $token = self::configured();

        return $token !== null && $sent !== null && hash_equals($token, $sent);
    }
}
