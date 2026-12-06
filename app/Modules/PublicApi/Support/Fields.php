<?php

declare(strict_types=1);

namespace App\Modules\PublicApi\Support;

/**
 * Normalises content_items.fields_json, which the CMS accepts free-form (no per-type schema).
 * The CMS has been seen storing plain Arabic strings (e.g. { "place": "بغداد" }), so every text
 * value may be a string or a { lang: text } object. Several key spellings are accepted; anything
 * unknown is dropped, anything unreadable becomes null. Never fails a build.
 */
final class Fields
{
    public const DOC_KINDS = ['decision', 'directive', 'circular'];

    public const LEVELS = ['urgent', 'important', 'general'];

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function for(string $type, array $raw, ?string $expireAt): array
    {
        return match ($type) {
            'visit' => [
                'place' => Text::loose(self::first($raw, ['place', 'location'])),
                'party' => Text::loose(self::first($raw, ['party', 'with', 'counterpart'])),
            ],
            'decision' => [
                'doc' => [
                    'no' => self::stringOrNull(self::first($raw, ['docNo', 'no', 'number', 'doc_no'])
                        ?? (is_array($raw['doc'] ?? null) ? ($raw['doc']['no'] ?? null) : null)),
                    // Not a CMS field yet (its contract has docNo and issued only): null until it is.
                    'kind' => self::oneOf(self::first($raw, ['docKind', 'kind', 'doc_kind'])
                        ?? (is_array($raw['doc'] ?? null) ? ($raw['doc']['kind'] ?? null) : null), self::DOC_KINDS),
                    // The CMS contract's `issued` (YYYY-MM-DD).
                    'issued' => self::dateOnly(self::first($raw, ['issued', 'issuedAt', 'date'])),
                ],
            ],
            'announcement' => [
                'level' => self::oneOf(self::first($raw, ['level', 'importance']), self::LEVELS) ?? 'general',
                // The CMS's real end is expire_at (the item disappears then); fall back to a field.
                'until' => Text::iso($expireAt) ?? self::dateOrNull(self::first($raw, ['until', 'endDate', 'end'])),
            ],
            default => [],
        };
    }

    private static function first(array $raw, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $raw) && $raw[$key] !== null && $raw[$key] !== '') {
                return $raw[$key];
            }
        }

        return null;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return (is_string($value) || is_numeric($value)) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    private static function oneOf(mixed $value, array $allowed): ?string
    {
        $value = is_string($value) ? strtolower(trim($value)) : null;

        return in_array($value, $allowed, true) ? $value : null;
    }

    private static function dateOnly(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $m) && checkdate((int) substr($m[1], 5, 2), (int) substr($m[1], 8, 2), (int) substr($m[1], 0, 4))
            ? $m[1] : null;
    }

    /** 'YYYY-MM-DD' (a real date) as is, a timestamp as ISO UTC, anything else null. Never throws. */
    private static function dateOrNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);
        if (strlen($value) === 10) {
            return self::dateOnly($value);
        }

        return Text::iso($value);
    }
}
