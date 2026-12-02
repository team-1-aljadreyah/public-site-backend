<?php

declare(strict_types=1);

// No CORS. Only the site's build calls this API, from Cloudflare's build servers, where CORS
// doesn't apply; no browser ever calls it. Without CORS headers, browsers on other sites can't
// read the responses, which is what we want.
return [
    'paths' => [],
    'allowed_methods' => [],
    'allowed_origins' => [],
    'allowed_origins_patterns' => [],
    'allowed_headers' => [],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => false,
];
