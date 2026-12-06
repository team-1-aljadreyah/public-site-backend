<?php

declare(strict_types=1);

namespace App\Modules\Forms;

use App\Modules\PublicApi\Support\Safe;
use App\Support\Exceptions\ApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Forwards a checked submission to the CMS intake (docs/intake-contract.md, option A). Nothing is
 * stored here: the request is built in memory, petition files are streamed from PHP's upload temp
 * files (deleted by PHP when the request ends). Each request is signed with HMAC-SHA256 over a
 * timestamp, a one-time nonce, the method, the path and the payload's hash, so it can't be replayed
 * or altered. No retries (a retry could file the same petition twice).
 */
final class Intake
{
    public const KINDS = ['petition', 'contact', 'newsletter'];

    public const KEY_MIN_LENGTH = 32;

    /** The configured intake base URL (https, no query), or null. */
    public static function baseUrl(): ?string
    {
        $url = Safe::httpsUrl(rtrim(trim((string) config('site.forms.intake_url', '')), '/'));

        return $url !== null && ! str_contains($url, '?') && ! str_contains($url, '#') ? $url : null;
    }

    public static function key(): ?string
    {
        $key = (string) config('site.forms.intake_key', '');

        // Long, not a repeated pattern, and used for nothing else (not APP_KEY, the build token, …).
        return strlen($key) >= self::KEY_MIN_LENGTH && ! Secrets::weak($key) && ! Secrets::reused($key, 'intake') ? $key : null;
    }

    public static function configured(): bool
    {
        return self::baseUrl() !== null && self::key() !== null;
    }

    /** "v1=<hex>" over "v1\n{timestamp}\n{nonce}\nPOST\n{path}\n{sha256(payload)}". */
    public static function signature(string $key, int $timestamp, string $nonce, string $path, string $payload): string
    {
        return 'v1='.hash_hmac('sha256', "v1\n{$timestamp}\n{$nonce}\nPOST\n{$path}\n".hash('sha256', $payload), $key);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  list<array{file: UploadedFile, name: string, mime: string, size: int}>  $files
     * @param  ?string  $idempotencyKey  the site's Idempotency-Key, passed on inside the signed payload
     * @param  bool  $quiet  any CMS answer below 500 counts as done (newsletter sign-up: the visitor
     *                       must not learn whether an address is already subscribed or limited)
     * @return array<string, mixed> the CMS's JSON answer (2xx; [] for a quiet non-2xx answer)
     */
    public function send(string $kind, array $fields, array $files = [], ?string $idempotencyKey = null, bool $quiet = false): array
    {
        $base = self::baseUrl();
        $key = self::key();
        if ($base === null || $key === null || ! in_array($kind, self::KINDS, true)) {
            throw self::notAvailable();
        }
        $url = "{$base}/internal/intake/{$kind}";
        $path = (string) parse_url($url, PHP_URL_PATH);

        $manifest = [];
        foreach ($files as $i => $f) {
            $manifest[] = ['part' => "file{$i}", 'name' => $f['name'], 'mime' => $f['mime'], 'size' => $f['size'],
                'sha256' => (string) hash_file('sha256', (string) $f['file']->getRealPath())];
        }
        $payload = (string) json_encode(
            ['kind' => $kind, 'submittedAt' => now()->utc()->format('Y-m-d\TH:i:s\Z'), 'fields' => $fields]
                + ($files !== [] ? ['files' => $manifest] : [])
                + ($idempotencyKey !== null ? ['idempotencyKey' => $idempotencyKey] : []),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        $timestamp = now()->getTimestamp();
        $nonce = bin2hex(random_bytes(16)); // 128 bits from the OS CSPRNG, new for every request

        $request = Http::withHeaders([
            'X-Intake-Timestamp' => (string) $timestamp,
            'X-Intake-Nonce' => $nonce,
            'X-Intake-Signature' => self::signature($key, $timestamp, $nonce, $path, $payload),
            'Accept' => 'application/json',
        ])->timeout($files !== [] ? 60 : 15)->connectTimeout(5)->withOptions(['allow_redirects' => false]);

        try {
            if ($files === []) {
                $response = $request->withBody($payload, 'application/json')->post($url);
            } else {
                $request = $request->attach('payload', $payload, 'payload.json', ['Content-Type' => 'application/json']);
                foreach ($files as $i => $f) {
                    $stream = fopen((string) $f['file']->getRealPath(), 'rb');
                    if ($stream === false) {
                        throw self::failed($kind, 0);
                    }
                    $request = $request->attach("file{$i}", $stream, $f['name'], ['Content-Type' => $f['mime']]);
                }
                $response = $request->post($url);
            }
        } catch (ConnectionException) {
            throw self::failed($kind, 0);
        }

        return $this->answer($kind, $response, $quiet);
    }

    /** @return array<string, mixed> */
    private function answer(string $kind, Response $response, bool $quiet): array
    {
        $status = $response->status();
        if ($status >= 200 && $status < 300) {
            $json = $response->json();

            return is_array($json) ? $json : [];
        }
        if ($quiet && $status < 500) {
            // The visitor still gets 202, but someone must see it: a 401/403 means the CMS rejected
            // our signature (a rotated key, clock skew) and real sign-ups are being lost.
            Log::warning('Form intake answered without success (the visitor was told "pending").', [
                'kind' => $kind, 'status' => $status,
                ...(in_array($status, [401, 403], true) ? ['hint' => 'signature or intake key rejected'] : []),
            ]);

            return [];
        }
        if ($status === 422) {
            // Pass on only field => code pairs we know; never the CMS's messages.
            $errors = [];
            foreach ((array) ($response->json('errors') ?? []) as $field => $code) {
                if (is_string($field) && preg_match('/^[a-z][A-Za-z]{0,30}$/', $field) && is_string($code)
                    && in_array($code, ['required', 'badPhone', 'badEmail', 'tooShort', 'tooLong', 'invalid', 'tooMany', 'tooBig', 'badType', 'duplicate'], true)) {
                    $errors[$field] = $code;
                }
            }
            if ($errors !== []) {
                throw ApiException::validation('Validation failed.', $errors);
            }
        }
        if ($status === 429) {
            $retry = min(3600, max(1, (int) $response->header('Retry-After')));

            throw new ApiException(429, 'Too many requests. Please wait and try again.', 'RATE_LIMITED', headers: ['Retry-After' => (string) $retry]);
        }

        throw self::failed($kind, $status);
    }

    public static function notAvailable(): ApiException
    {
        return new ApiException(503, 'Not available yet.', 'NOT_AVAILABLE', headers: ['Retry-After' => '3600']);
    }

    private static function failed(string $kind, int $status): ApiException
    {
        // The status only: never the payload, the answer, the URL or the key.
        Log::warning('Form intake failed.', ['kind' => $kind, 'status' => $status]);

        return new ApiException(502, 'Could not send right now. Please try again later.', 'INTAKE_FAILED');
    }

    public static function reference(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Z]{1,3}-\d{4}-\d{1,9}$/', $value) ? $value : null;
    }
}
