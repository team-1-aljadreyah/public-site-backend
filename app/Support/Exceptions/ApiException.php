<?php

declare(strict_types=1);

namespace App\Support\Exceptions;

use RuntimeException;

/**
 * An error with the same JSON shape as the CMS API:
 * { "message": "...", "code": "NOT_FOUND", "errors"?: { field: code } }
 */
class ApiException extends RuntimeException
{
    /**
     * @param  array<string, string>|null  $errors
     * @param  array<string, string>  $headers  e.g. Retry-After, Allow
     */
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly string $errorCode,
        public readonly ?array $errors = null,
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public static function notFound(string $what = 'Resource'): self
    {
        return new self(404, "{$what} not found.", 'NOT_FOUND');
    }

    /**
     * @param  array<string, string>  $errors
     */
    public static function validation(string $message, array $errors): self
    {
        return new self(422, $message, 'VALIDATION', $errors);
    }
}
