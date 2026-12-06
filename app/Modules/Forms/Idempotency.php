<?php

declare(strict_types=1);

namespace App\Modules\Forms;

use App\Support\Exceptions\ApiException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;

/**
 * Resubmits of the same petition or message (a double click, a retry after a slow answer) file it
 * once. The site sends an `Idempotency-Key` header (a random id made once per filled-in form, e.g.
 * crypto.randomUUID()); it is optional, and without it nothing changes.
 *
 * - First request with a key: forwarded once; for a day, a keyed hash of (form, key) remembers a
 *   keyed hash of the submission and the CMS's reference. Never the form's content.
 * - Same key, same submission: the same answer, nothing forwarded (also when the CMS accepted it
 *   without a usable reference: then 202 "received", never a second filing).
 * - Same key, different submission: 422 idempotencyKey = reused.
 * - Same key while the first is still being sent: 409 IN_PROGRESS (try again shortly).
 * The key also goes to the CMS inside the signed payload (`idempotencyKey`) so it can refuse a
 * duplicate on its side too (a note for the CMS owner: docs/intake-contract.md).
 */
final class Idempotency
{
    public const HEADER = 'Idempotency-Key';

    public const PATTERN = '/^[A-Za-z0-9-]{16,64}$/';

    public const REMEMBER_SECONDS = 86400;

    /** Seconds a key stays locked while its request is sent (longer than the intake's 60 s timeout). */
    private const LOCK_SECONDS = 90;

    /** The request's key, null if none, 422 if malformed. */
    public static function key(Request $request): ?string
    {
        $key = $request->headers->get(self::HEADER);
        if ($key === null || $key === '') {
            return null;
        }
        if (! preg_match(self::PATTERN, $key)) {
            throw ApiException::validation('Validation failed.', ['idempotencyKey' => 'invalid']);
        }

        return $key;
    }

    /**
     * A keyed hash of what is being sent (the fields and each file's SHA-256), so one key can only
     * ever stand for one submission.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<array{file: UploadedFile}>  $files
     */
    public static function submission(string $form, array $fields, array $files = []): string
    {
        $hashes = array_map(static fn (array $f): string => (string) hash_file('sha256', (string) $f['file']->getRealPath()), $files);

        return Limiter::digest((string) json_encode([$form, $fields, $hashes], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * Sends once per key. What is remembered: the submission's hash and the CMS's reference, or no
     * reference when the CMS accepted it (2xx) without a usable one; a retry is then not sent again.
     * The same key with a different submission is 422 (idempotencyKey: reused).
     *
     * @param  callable(): array<string, mixed>  $send  forwards the form; returns the CMS's 2xx answer
     * @return array<string, mixed> the CMS's answer, or ['reference' => ?string] for a repeat
     */
    public static function once(string $form, ?string $key, string $submission, callable $send): array
    {
        if ($key === null) {
            return $send();
        }
        $id = 'idem:'.$form.':'.Limiter::digest($form."\n".$key);
        if (($seen = self::seen($id, $submission)) !== null) {
            return $seen;
        }

        $lock = Cache::lock($id.':lock', self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new ApiException(409, 'This form is already being sent. Please wait a moment.', 'IN_PROGRESS', headers: ['Retry-After' => '10']);
        }
        try {
            if (($seen = self::seen($id, $submission)) !== null) {
                return $seen;
            }
            $answer = $send(); // returns only on a 2xx answer: the CMS has it
            Cache::put($id, ['submission' => $submission, 'reference' => Intake::reference($answer['reference'] ?? null)], self::REMEMBER_SECONDS);

            return $answer;
        } finally {
            $lock->release();
        }
    }

    /** @return array{reference: ?string}|null the remembered answer, null if this key wasn't used yet */
    private static function seen(string $id, string $submission): ?array
    {
        $stored = Cache::get($id);
        if (! is_array($stored) || ! is_string($stored['submission'] ?? null)) {
            return null;
        }
        if (! hash_equals($stored['submission'], $submission)) {
            throw ApiException::validation('Validation failed.', ['idempotencyKey' => 'reused']);
        }

        return ['reference' => Intake::reference($stored['reference'] ?? null)];
    }
}
