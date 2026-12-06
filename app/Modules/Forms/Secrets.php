<?php

declare(strict_types=1);

namespace App\Modules\Forms;

/**
 * Each secret has one job. A key that is also used for something else (APP_KEY or one of its
 * previous keys, the build token, the deploy hook, the CMS database password, or another form
 * secret) is refused, so leaking or rotating one never weakens another.
 *
 * Values are compared in every form they could be pasted in: trimmed, and for a "base64:" value
 * (APP_KEY) also its base64 text and its decoded bytes; for the deploy hook also its token (the
 * last part of the URL, which is the secret).
 */
final class Secrets
{
    /** @return array<string, list<string>> name => the forms of its configured value (empty ones left out) */
    public static function all(): array
    {
        $hook = trim((string) config('site.deploy.hook_url', ''));
        $named = [
            'app' => [(string) config('app.key', '')],
            'app-previous' => array_map('strval', array_filter((array) config('app.previous_keys', []), 'is_scalar')),
            'build' => [(string) config('site.build_token', '')],
            'deploy' => [$hook, basename((string) parse_url($hook, PHP_URL_PATH))],
            'cms-db' => [(string) config('database.connections.cms.password', '')],
            'intake' => [(string) config('site.forms.intake_key', '')],
            'limiter' => [(string) config('site.forms.limiter_key', '')],
            'turnstile' => [(string) config('site.forms.turnstile_secret', '')],
        ];

        $out = [];
        foreach ($named as $name => $values) {
            $forms = [];
            foreach ($values as $value) {
                array_push($forms, ...self::forms($value));
            }
            if ($forms !== []) {
                $out[$name] = array_values(array_unique($forms));
            }
        }

        return $out;
    }

    /** True when $value, in any of its forms, is also configured as another secret than $name. */
    public static function reused(string $value, string $name): bool
    {
        $mine = self::forms($value);
        foreach (self::all() as $other => $forms) {
            if ($other === $name) {
                continue;
            }
            foreach ($forms as $theirs) {
                foreach ($mine as $form) {
                    if (hash_equals($theirs, $form)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** Too weak to be a key: one repeated character, or fewer than 10 different characters. */
    public static function weak(string $value): bool
    {
        return count(array_unique(str_split(trim($value)))) < 10;
    }

    /**
     * The ways one secret can be written: trimmed, and for base64 also the text and decoded bytes.
     * Very short forms (under 8 bytes) are left out so they can't match by accident.
     *
     * @return list<string>
     */
    private static function forms(string $value): array
    {
        $value = trim($value);
        $forms = [$value];
        $body = str_starts_with($value, 'base64:') ? substr($value, 7) : $value;
        $forms[] = $body;
        $decoded = base64_decode($body, true);
        if (is_string($decoded) && $decoded !== '' && preg_match('#^[A-Za-z0-9+/]+={0,2}\z#', $body)) {
            $forms[] = $decoded;
        }

        return array_values(array_unique(array_filter($forms, static fn (string $f): bool => strlen($f) >= 8)));
    }
}
