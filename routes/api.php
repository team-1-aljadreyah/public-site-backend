<?php

declare(strict_types=1);

use App\Http\Controllers\FormsController as F;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\PublicApiController as P;
use App\Http\Middleware\BuildToken;
use App\Http\Middleware\RequireBuildToken;
use App\Support\Exceptions\ApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// The public site's API. Contract: docs/backend.md, docs/openapi.yaml.
// Every request first passes BuildToken + GuardRequests (global, bootstrap/app.php).

// Open, but under the low per-IP limit.
Route::get('/health', HealthController::class);

Route::prefix('public')->group(function (): void {
    // Read endpoints: only the site's build (valid X-Build-Token). GET only.
    Route::middleware(RequireBuildToken::class)->group(function (): void {
        Route::get('/content', [P::class, 'contentIndex']);
        Route::get('/content/{slug}', [P::class, 'contentShow'])->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*');
        Route::get('/announcements', [P::class, 'announcements']);
        Route::get('/videos', [P::class, 'videos']);
        Route::get('/homepage', [P::class, 'homepage']);
        Route::get('/menus', [P::class, 'menus']);
        Route::get('/settings', [P::class, 'settings']);
        Route::get('/committees', [P::class, 'committees']);
        Route::get('/programme', [P::class, 'programme']);
        Route::get('/faq', [P::class, 'faq']);
        Route::get('/citizen-page', [P::class, 'citizenPage']);
        Route::get('/info-pages', [P::class, 'infoPages']);
        Route::get('/info-pages/{page}', [P::class, 'infoPage'])->where('page', '[a-z0-9]+(?:-[a-z0-9]+)*');
        // Not in his list, used by the site: people named in items, and content/ JSON files.
        Route::get('/people', [P::class, 'people']);
        Route::get('/{name}', [P::class, 'file'])->whereIn('name', ['albums', 'downloads']);
        // Pre-built SEO files cloned verbatim by the Cloudflare Pages build (never built on frontend).
        Route::get('/sitemap.xml', [P::class, 'sitemapXml']);
        Route::get('/robots.txt', [P::class, 'robotsTxt']);
    });

    // Forms: called by visitors' browsers (no build token). CORS for the site's origins only
    // (config/cors.php), Turnstile, per-IP limits; forwarded to the CMS intake, nothing stored here.
    Route::post('/contact-messages', [F::class, 'contact']);
    Route::post('/petitions', [F::class, 'petition']);
    Route::post('/newsletter/subscribe', [F::class, 'subscribe']);
    Route::post('/newsletter/confirm', [F::class, 'confirm']);
    Route::post('/newsletter/unsubscribe', [F::class, 'unsubscribe']);
});

// Unknown paths: 404 for the build, 401 for everyone else (so the route list can't be mapped).
Route::fallback(static fn (Request $request) => BuildToken::isBuild($request)
    ? throw new NotFoundHttpException
    : throw new ApiException(401, 'A valid build token is required.', 'UNAUTHENTICATED'));
