<?php

declare(strict_types=1);

namespace App\Modules\Forms;

use App\Support\Exceptions\ApiException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Rate limits whose check and count happen as one step: a cache lock is held around
 * "too many? → count", so a burst of parallel requests can't all see the old count and all pass
 * (the file cache has no atomic increment). The lock is short and always released.
 *
 * Keys for personal values (phones, e-mails) are keyed hashes made with FORMS_LIMITER_KEY,
 * never APP_KEY and never the value itself.
 */
final class Limiter
{
    public const KEY_MIN_LENGTH = 32;

    /** Seconds to wait for the lock before giving up with 503 (a stuck lock must not open the gate). */
    private const LOCK_WAIT = 2;

    /** Counts one attempt, or throws 429 (with Retry-After) when $max is already reached. */
    public static function hit(string $key, int $max, int $seconds): void
    {
        // Already over the limit: refuse without waiting for the lock (a refusal needs no atomicity;
        // the locked re-check below still stops the count from going over).
        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw self::tooMany(max(1, RateLimiter::availableIn($key)));
        }
        $retry = self::locked($key, static function () use ($key, $max, $seconds): ?int {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return max(1, RateLimiter::availableIn($key));
            }
            RateLimiter::hit($key, $seconds);

            return null;
        });
        if ($retry !== null) {
            throw self::tooMany($retry);
        }
    }

    /** Gives back one attempt counted by hit() (the request it was counted for did not go through). */
    public static function refund(string $key, int $seconds): void
    {
        self::locked($key, static function () use ($key, $seconds): null {
            if (RateLimiter::attempts($key) > 0) {
                RateLimiter::decrement($key, $seconds);
            }

            return null;
        });
    }

    /** The secret for limiter keys (FORMS_LIMITER_KEY, at least 32 characters, not APP_KEY), or null. */
    public static function secret(): ?string
    {
        $key = (string) config('site.forms.limiter_key', '');

        return strlen($key) >= self::KEY_MIN_LENGTH && ! Secrets::weak($key) && ! Secrets::reused($key, 'limiter') ? $key : null;
    }

    /** A keyed hash of a personal value, so the value itself never reaches the cache. */
    public static function digest(string $value): string
    {
        $secret = self::secret() ?? throw Intake::notAvailable();

        return hash_hmac('sha256', $value, $secret);
    }

    public static function tooMany(int $retry): ApiException
    {
        return new ApiException(429, 'Too many requests. Please wait and try again.', 'RATE_LIMITED',
            headers: ['Retry-After' => (string) $retry]);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private static function locked(string $key, callable $callback): mixed
    {
        try {
            // Short, jittered retries (Laravel's default is a fixed 250 ms): a burst from one client
            // must not hold PHP workers asleep.
            return Cache::lock('limiter-lock:'.sha1($key), 10)
                ->betweenBlockedAttemptsSleepFor(random_int(5, 25))
                ->block(self::LOCK_WAIT, $callback);
        } catch (LockTimeoutException) {
            throw new ApiException(503, 'Busy. Please try again in a moment.', 'UNAVAILABLE', headers: ['Retry-After' => '5']);
        }
    }
}
