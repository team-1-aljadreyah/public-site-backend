<?php

declare(strict_types=1);

namespace App\Providers;

use App\Modules\Cms\CmsFeatures;
use App\Modules\Cms\CmsServer;
use App\Modules\PublicApi\ContentRepository;
use App\Modules\PublicApi\FacebookPages;
use App\Modules\PublicApi\MediaLibrary;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One load of the visible content per request (several endpoints' helpers share it).
        $this->app->scoped(ContentRepository::class);
        // Which CMS schema (v1 / v2) we're reading, checked once per request.
        $this->app->scoped(CmsFeatures::class);
        // Media library ids → public URLs, memoised per request.
        $this->app->scoped(MediaLibrary::class);
        $this->app->scoped(FacebookPages::class);
    }

    public function boot(): void
    {
        // Rate limiting lives in App\Http\Middleware\GuardRequests (global, before routing).

        // The CMS database must be MySQL 8.0+: when the app connects to anything else (e.g. MariaDB),
        // it keeps working but logs a warning naming the server (at most once an hour).
        Event::listen(ConnectionEstablished::class, static function (ConnectionEstablished $event): void {
            if ($event->connectionName === 'cms') {
                app(CmsServer::class)->warnIfUnsupported();
            }
        });
    }
}
