<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step 2 of 2 (every endpoint except /health): only the site's build may read content.
 * Missing and wrong tokens get the same answer, so a caller learns nothing from the difference.
 * (They were already counted by the low per-client limit in GuardRequests.)
 */
class RequireBuildToken
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! BuildToken::isBuild($request)) {
            throw new ApiException(401, 'A valid build token is required.', 'UNAUTHENTICATED');
        }

        return $next($request);
    }
}
