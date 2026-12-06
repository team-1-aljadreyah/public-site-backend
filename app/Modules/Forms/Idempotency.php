<?php

declare(strict_types=1);

namespace App\Modules\Forms;

use App\Support\Exceptions\ApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Resubmits of the same petition or message (a double click, a retry after a slow answer) file it
 * once. The site sends an `Idempotency-Key` header (a random id made once per filled-in form, e.g.
 * crypto.randomUUID()); it is optional, and without it nothing changes.
 *
 * - First request with a key: forwarded once; the CMS's reference number is remembered for a day
 *   under a keyed hash of (form, key). Only the reference is kept, never the form's content.
 * - Same key again: the same reference, nothing forwarded.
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
     * @param  callable(): array<string, mixed>  $send  forwards the form; returns the CMS's answer
     * @return array<string, mixed>
     */
    public static function once(string $form, ?string $key, callable $send): array
    {
        if ($key === null) {
            return $send();
        }
        $id = 'idem:'.$form.':'.Limiter::digest($form."\n".$key);
        if (is_string($reference = Cache::get($id))) {
            return ['reference' => $reference];
        }

        $lock = Cache::lock($id.':lock', self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new ApiException(409, 'This form is already being sent. Please wait a moment.', 'IN_PROGRESS', headers: ['Retry-After' => '10']);
        }
        try {
            if (is_string($reference = Cache::get($id))) {
                return ['reference' => $reference];
            }
            $answer = $send();
            if (is_string($reference = Intake::reference($answer['reference'] ?? null))) {
                Cache::put($id, $reference, self::REMEMBER_SECONDS);
            }

            return $answer;
        } finally {
            $lock->release();
        }
    }
}
