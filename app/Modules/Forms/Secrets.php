<?php

declare(strict_types=1);

namespace App\Modules\Forms;

/**
 * Each secret has one job. A key that is also used for something else (APP_KEY, the build token,
 * or another form secret) is refused, so leaking or rotating one never weakens another.
 */
final class Secrets
{
    /** @return array<string, string> name => configured value (empty ones left out) */
    public static function all(): array
    {
        return array_filter([
            'app' => (string) config('app.key', ''),
            'build' => (string) config('site.build_token', ''),
            'intake' => (string) config('site.forms.intake_key', ''),
            'limiter' => (string) config('site.forms.limiter_key', ''),
            'turnstile' => (string) config('site.forms.turnstile_secret', ''),
        ], static fn (string $v): bool => trim($v) !== '');
    }

    /** True when $value is also configured as another secret than $name. */
    public static function reused(string $value, string $name): bool
    {
        foreach (self::all() as $other => $v) {
            if ($other !== $name && hash_equals($v, $value)) {
                return true;
            }
        }

        return false;
    }

    /** Too weak to be a key: one repeated character, or fewer than 10 different characters. */
    public static function weak(string $value): bool
    {
        return count(array_unique(str_split($value))) < 10;
    }
}
