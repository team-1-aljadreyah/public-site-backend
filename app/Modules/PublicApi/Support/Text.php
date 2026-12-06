<?php

declare(strict_types=1);

namespace App\Modules\PublicApi\Support;

use Illuminate\Support\Carbon;

/**
 * Output helpers shared by every endpoint.
 *
 * Localized text ("L") is always { ar: string, en: string|null, ku: string|null, syr: string|null }.
 * Arabic is the original and always a string; another language is null when it isn't approved
 * (or is empty), and the site then shows Arabic with a "translation coming" notice.
 */
final class Text
{
    public const LANGS = ['ar', 'en', 'ku', 'syr'];

    /**
     * @param  array<string, mixed>  $byLang  lang => value (missing / '' / null = not available)
     * @return array{ar: string, en: ?string, ku: ?string, syr: ?string}
     */
    public static function l(array $byLang): array
    {
        $out = [];
        foreach (self::LANGS as $lang) {
            $value = $byLang[$lang] ?? null;
            $value = is_string($value) ? trim($value) : null;
            $out[$lang] = $lang === 'ar' ? (string) $value : (($value === null || $value === '') ? null : $value);
        }

        return $out;
    }

    /** Columns named {prefix}_ar, {prefix}_en, ... on one row. */
    public static function fromColumns(object $row, string $prefix): array
    {
        $byLang = [];
        foreach (self::LANGS as $lang) {
            $byLang[$lang] = $row->{"{$prefix}_{$lang}"} ?? null;
        }

        return self::l($byLang);
    }

    /**
     * Free-form CMS value that may be a plain Arabic string or a { lang: string } object.
     * Anything else, or an empty Arabic value, is null.
     */
    public static function loose(mixed $value): ?array
    {
        if (is_string($value) || is_numeric($value)) {
            $value = ['ar' => (string) $value];
        }
        if (! is_array($value)) {
            return null;
        }
        $l = self::l($value);

        return $l['ar'] === '' ? null : $l;
    }

    /**
     * CMS timestamp (UTC 'Y-m-d H:i:s', also 'Y-m-d' or with 'T'/'Z') → ISO 8601 UTC 'YYYY-MM-DDTHH:MM:SSZ'.
     * Anything else (a typo, "2026-02-30", free text) is null: a bad CMS value never fails a request or a build.
     */
    public static function iso(?string $value): ?string
    {
        if ($value === null || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,6})?)?)?Z?$/', trim($value), $m)
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            || (int) ($m[4] ?? 0) > 23 || (int) ($m[5] ?? 0) > 59 || (int) ($m[6] ?? 0) > 59) {
            return null;
        }
        try {
            return Carbon::parse(trim($value), 'UTC')->utc()->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return null;
        }
    }

    /** CMS date-only value → 'YYYY-MM-DD', or null when it isn't a real date. */
    public static function date(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', substr($value, 0, 10), $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        // A longer value (a date column read with its time) must be a valid timestamp as a whole.
        return strlen($value) === 10 || self::iso($value) !== null ? substr($value, 0, 10) : null;
    }

    /** Decode a JSON column; anything invalid becomes $default. */
    public static function json(?string $value, mixed $default = null): mixed
    {
        if ($value === null || $value === '') {
            return $default;
        }
        $decoded = json_decode($value, true);

        return $decoded ?? $default;
    }
}
