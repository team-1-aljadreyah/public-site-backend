<?php

declare(strict_types=1);

use App\Http\Controllers\HealthController;
use App\Http\Controllers\PublicApiController as P;
use App\Http\Middleware\BuildToken;
use App\Http\Middleware\RequireBuildToken;
use App\Support\Exceptions\ApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// Read-only API for the public website's static build. GET only. Contract: docs/backend.md.
// Every request first passes BuildToken + GuardRequests (global, bootstrap/app.php).

// Open, but under the low per-IP limit.
Route::get('/health', HealthController::class);

// Only the site's build (valid X-Build-Token).
Route::middleware(RequireBuildToken::class)->group(function (): void {
    Route::get('/site', [P::class, 'site']);
    Route::get('/homepage', [P::class, 'homepage']);
    Route::get('/content', [P::class, 'contentIndex']);
    Route::get('/content/{slug}', [P::class, 'contentShow'])->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*');
    Route::get('/videos', [P::class, 'videos']);
    Route::get('/people', [P::class, 'people']);
    Route::get('/committees', [P::class, 'committees']);

    Route::get('/programme', [P::class, 'programme']);

    // From content/ JSON files (not in the CMS).
    Route::get('/{name}', [P::class, 'file'])->whereIn('name', ['albums', 'downloads']);
    // CMS info pages (v2) and content/pages/*.json.
    Route::get('/pages', [P::class, 'pages']);
    Route::get('/pages/{key}', [P::class, 'page'])->where('key', '[a-z0-9]+(?:-[a-z0-9]+)*');
});

// Unknown paths: 404 for the build, 401 for everyone else (so the route list can't be mapped).
Route::fallback(static fn (Request $request) => BuildToken::isBuild($request)
    ? throw new NotFoundHttpException
    : throw new ApiException(401, 'A valid build token is required.', 'UNAUTHENTICATED'));
