<?php

declare(strict_types=1);

use App\Modules\Forms\FormGuard;

/*
| CORS only for the public forms (the browser posts them); never for the read endpoints, which only
| the site's build calls. Exact origins from FORMS_ALLOWED_ORIGINS, POST only, no cookies or
| credentials. The Origin is also checked on the server (FormGuard), not only by the browser.
*/

return [
    'paths' => FormGuard::PATHS,
    'allowed_methods' => ['POST'],
    // Read from the environment here: config/site.php isn't loaded yet when this file is.
    'allowed_origins' => FormGuard::parseOrigins((string) env('FORMS_ALLOWED_ORIGINS', 'https://mp.ama8.uk')),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Content-Type', 'Idempotency-Key'],
    'exposed_headers' => ['Retry-After'],
    'max_age' => 600,
    'supports_credentials' => false,
];
