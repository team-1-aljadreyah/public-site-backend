<?php

declare(strict_types=1);

return [
    // Languages the public site is built in. Arabic is the original and always present.
    'langs' => ['ar', 'en', 'ku', 'syr'],

    // Date-only fields in the CMS (homepage block windows, committee dates) are office dates.
    'office_timezone' => env('SITE_OFFICE_TIMEZONE', 'Asia/Baghdad'),

    // Canonical public HTTPS base URL used in backend-built sitemap.xml and robots.txt.
    'public_url' => env('SITE_PUBLIC_URL', 'https://mp.ama8.uk'),

    // Set false on staging/preview mirrors so robots.txt emits Disallow: /.
    'robots_allow' => env('SITE_ROBOTS_ALLOW', true) !== false,

    // Directory where php artisan site:build-seo materializes pre-built sitemap.xml and robots.txt.
    'seo_build_path' => env('SITE_SEO_BUILD_PATH', storage_path('app/public-seo')),

    // Folder holding the JSON files for content the CMS does not manage.
    'content_path' => env('SITE_CONTENT_PATH', base_path('content')),

    // Requests per minute per IP without a valid build token: /health, failed token attempts and
    // unknown paths share it. Low on purpose (no visitor ever calls this API).
    'untrusted_per_minute' => (int) env('PUBLIC_API_UNTRUSTED_PER_MINUTE', 30),

    // Required on every endpoint except /health, sent as X-Build-Token by the site's build (never
    // rate-limited). At least 32 characters (`openssl rand -hex 32`); shorter or unset = every
    // protected endpoint answers 401. Same value as the Cloudflare Pages build secret.
    'build_token' => env('PUBLIC_API_BUILD_TOKEN'),

    // Facebook videos (CMS decision C101): only the office's own page(s), comma-separated handles or
    // page ids as in https://www.facebook.com/<page>/videos/<id>. Empty = no Facebook videos.
    'facebook_pages' => env('SITE_FACEBOOK_PAGES', ''),
    // Reel links (https://www.facebook.com/reel/<id>) don't name their page, so their owner can't be
    // checked from the URL. Off by default (safer); turn on only if the team accepts that.
    'facebook_reels' => (bool) env('SITE_FACEBOOK_REELS', false),

    // Hosts (comma-separated) a CMS redirect may send visitors to besides the site's own (public_url).
    // Empty = only the site itself. Any other host's redirect is dropped.
    'redirect_hosts' => env('SITE_REDIRECT_HOSTS', ''),

    // The CMS's public media address (its AWS_URL, e.g. https://media.example.gov.iq). Media library
    // pictures and files are this + their storage key, read from the public_site_media view.
    'media_base_url' => env('SITE_MEDIA_BASE_URL'),

    // Public forms: validated here, forwarded to the CMS intake (option A), nothing stored here.
    // Until intake_url and intake_key are set, the forms answer 503 "Not available yet".
    'forms' => [
        'intake_url' => env('FORMS_INTAKE_URL'),          // https://<cms-api-host> (…/internal/intake/{kind} is added)
        'intake_key' => env('FORMS_INTAKE_KEY'),          // shared HMAC key, at least 32 characters
        // Own secret for the limiter's keyed hashes of phones/e-mails and for Idempotency-Key
        // (never APP_KEY, never another secret). At least 32 characters; unset = forms answer 503.
        'limiter_key' => env('FORMS_LIMITER_KEY'),
        // Cloudflare Turnstile on contact, petitions and newsletter sign-up. On by default (also when
        // the variable is missing or misspelt); only FORMS_TURNSTILE_ENABLED=false switches it off.
        'turnstile_enabled' => env('FORMS_TURNSTILE_ENABLED', true) !== false,
        'turnstile_secret' => env('TURNSTILE_SECRET_KEY'),
        // The site's exact https origins (comma-separated): CORS, the Origin check and Turnstile's hostname.
        'origins' => env('FORMS_ALLOWED_ORIGINS', 'https://mp.ama8.uk'),
    ],

    'deploy' => [
        // Cloudflare Pages deploy hook. Secret: never logged and never returned by the API.
        'hook_url' => env('CLOUDFLARE_PAGES_DEPLOY_HOOK'),
        // Wait until nothing has changed for this long, so a burst of edits makes one build.
        'quiet_seconds' => (int) env('DEPLOY_QUIET_SECONDS', 60),
        // ...but never wait longer than this while edits keep coming.
        'max_wait_seconds' => (int) env('DEPLOY_MAX_WAIT_SECONDS', 600),
        // Seconds; clamped to 1-30 (DeployHook::timeout()).
        'timeout_seconds' => (int) env('DEPLOY_TIMEOUT', 10),
        // At most this many hook calls per UTC day (each is a Cloudflare build); php artisan
        // site:watch-changes --force still works past it.
        'max_per_day' => (int) env('DEPLOY_MAX_PER_DAY', 48),
        // Where the watcher remembers what was last sent (relative to storage/app/private).
        'state_file' => 'deploy-state.json',
    ],
];
