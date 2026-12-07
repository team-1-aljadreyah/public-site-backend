<?php

declare(strict_types=1);

namespace App\Http\Support;

/**
 * Runs in public/index.php before Laravel reads the request: Laravel decodes a JSON body as soon as
 * the request is built (Request::capture), before every middleware, so the per-IP limit and the 32 KiB
 * form cap would come too late (decoding costs about 16x the body size in memory). A JSON body larger
 * than MAX_BYTES is refused here with 413; it is read only up to MAX_BYTES + 1, whatever headers say.
 */
final class EarlyBodyGuard
{
    /** Well above the largest JSON form (FormGuard::MAX_JSON_BYTES, 32 KiB); no read endpoint takes a body. */
    public const MAX_BYTES = 64 * 1024;

    /** True when the body is JSON (as Laravel would see it) and larger than MAX_BYTES. */
    public static function tooLarge(?string $contentType, callable $read): bool
    {
        $type = strtolower((string) $contentType);
        if (! str_contains($type, '/json') && ! str_contains($type, '+json')) {
            return false;
        }

        return strlen((string) $read(self::MAX_BYTES + 1)) > self::MAX_BYTES;
    }

    /** The answer, in the API's error shape, without starting Laravel. */
    public static function refuse(): void
    {
        http_response_code(413);
        header('Content-Type: application/json');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        echo '{"message":"The request is too large.","code":"TOO_LARGE"}';
    }
}
