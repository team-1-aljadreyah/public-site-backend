<?php

declare(strict_types=1);

namespace App\Providers;

use App\Modules\Cms\CmsFeatures;
use App\Modules\PublicApi\ContentRepository;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One load of the visible content per request (several endpoints' helpers share it).
        $this->app->scoped(ContentRepository::class);
        // Which CMS schema (v1 / v2) we're reading, checked once per request.
        $this->app->scoped(CmsFeatures::class);
    }

    public function boot(): void
    {
        // Rate limiting lives in App\Http\Middleware\GuardRequests (global, before routing).
    }
}
