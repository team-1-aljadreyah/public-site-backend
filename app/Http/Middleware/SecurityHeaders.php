<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // This API never redirects (an open redirect needs only one 3xx with a Location). Whatever
        // would have answered 3xx — a framework default, a future route, a bug — answers 404 instead.
        if ($response->isRedirection()) {
            $response = new JsonResponse(['message' => 'Not found.', 'code' => 'NOT_FOUND'], 404);
        }

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        // The API is for the site build, not for search engines.
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        // JSON only: nothing may load, run or frame. HSTS: https only, for a year.
        $response->headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
        $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');
        // Don't advertise the PHP version (also off in public/.htaccess and expose_php).
        $response->headers->remove('X-Powered-By');
        if (! app()->runningUnitTests()) {
            header_remove('X-Powered-By');
        }

        // Builds must always see the latest published state, so nothing in between may cache it.
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
