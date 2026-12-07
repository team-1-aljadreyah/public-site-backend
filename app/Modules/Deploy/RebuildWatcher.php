<?php

declare(strict_types=1);

namespace App\Modules\Deploy;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs every minute from cron. Compares what the public site would show now with what was
 * last sent for building, and calls the deploy hook once changes have settled.
 *
 * Unlike the CMS's own coalescing (which drops a trigger that comes within 15 s of another),
 * a change is never lost: the hash that was sent is remembered, and anything different
 * afterwards — even during a running build — starts a new wait and a new build.
 */
final class RebuildWatcher
{
    public const INITIALIZED = 'initialized';

    public const IDLE = 'idle';

    public const WAITING = 'waiting';

    public const BACKOFF = 'backoff';

    public const UNCONFIGURED = 'unconfigured';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    /** The daily cap on hook calls is reached; the change stays pending until the next UTC day. */
    public const CAPPED = 'capped';

    public function __construct(
        private readonly ChangeFingerprint $fingerprint,
        private readonly DeployHook $hook,
    ) {}

    /**
     * @param  (callable(): void)|null  $beforeSend  runs right before the hook is called (the SEO files
     *                                               are written here, so a build never starts with old ones);
     *                                               if it throws, the hook is not called
     */
    public function tick(CarbonInterface $now, bool $force = false, ?callable $beforeSend = null): string
    {
        $state = DeployState::load();
        $current = $this->fingerprint->compute($now);
        $t = $now->getTimestamp();
        $day = $now->copy()->utc()->format('Y-m-d');
        $cap = max(1, (int) config('site.deploy.max_per_day', 48));
        // An operator's --force passes the daily cap; a corrupt state file forces a build but not past the cap.
        $operatorForce = $force;
        if ($state->corrupt) {
            Log::warning('Deploy state file was corrupt; rebuilding to be safe.');
            $state->built = DeployState::UNKNOWN;
            $state->pending = null;
            if (! $state->countKnown) {
                // Today's count is lost: assume the cap is reached, so a broken file can never mean more builds.
                $state->sentDay = $day;
                $state->sentToday = $cap;
                Log::warning('Deploy state file had no readable daily count; treating today\'s cap as reached.');
            }
            $state->corrupt = false;
            $force = true;
        }

        // First run on a new server: remember the current state, don't rebuild for nothing.
        if ($state->built === null && ! $force) {
            $state->built = $current;
            $state->save();

            return self::INITIALIZED;
        }
        // A forced build on a new server: if it fails, the next tick must still see a change.
        $state->built ??= DeployState::UNKNOWN;

        if ($current === $state->built && ! $force) {
            if ($state->pending !== null) { // changed, then changed back before building
                $state->pending = null;
                $state->save();
            }

            return self::IDLE;
        }

        if (! $force) {
            if ($state->pending === null || $state->pending['hash'] !== $current) {
                $state->pending = [
                    'hash' => $current,
                    'firstSeen' => $state->pending['firstSeen'] ?? $t,
                    'lastChange' => $t,
                ];
                $state->save();
                // max_wait is a hard bound: a change before every tick must not postpone the build forever.
                if ($t - $state->pending['firstSeen'] < (int) config('site.deploy.max_wait_seconds', 600)) {
                    return self::WAITING;
                }
            }

            $quietFor = $t - $state->pending['lastChange'];
            $waitingFor = $t - $state->pending['firstSeen'];
            $settled = $quietFor >= (int) config('site.deploy.quiet_seconds', 60)
                || $waitingFor >= (int) config('site.deploy.max_wait_seconds', 600);

            if (! $settled) {
                return self::WAITING;
            }

            if ($state->nextAttemptAt !== null && $state->nextAttemptAt > $t) {
                return self::BACKOFF;
            }
        }

        if (! $this->hook->configured()) {
            $state->save();

            return self::UNCONFIGURED; // stays pending until the hook URL is set
        }

        if (! $operatorForce && $state->sentOn($day) >= $cap) {
            if ($state->pending === null || $state->pending['hash'] !== $current) {
                $state->pending = ['hash' => $current, 'firstSeen' => $state->pending['firstSeen'] ?? $t, 'lastChange' => $t];
            }
            $state->save();
            Log::warning('Daily cap on site rebuilds reached; the change waits for tomorrow (UTC).', ['cap' => $cap]);

            return self::CAPPED;
        }

        if ($beforeSend !== null) {
            try {
                $beforeSend();
            } catch (Throwable $e) {
                return $this->failed($state, $t, 'Preparing the build failed ('.class_basename($e).').');
            }
        }

        // Counted and saved BEFORE the call, with the backoff already set: if the state can't be saved,
        // the hook is not called, so a storage problem can never turn into a build every minute.
        $state->sentToday = $state->sentOn($day) + 1;
        $state->sentDay = $day;
        $state->attempts++;
        $state->nextAttemptAt = $t + self::backoff($state->attempts);
        $state->lastError = 'Hook called; no answer recorded.';
        try {
            $state->save();
        } catch (Throwable) {
            Log::error('Could not save the deploy state; no rebuild was triggered.');

            return self::FAILED;
        }

        $result = $this->hook->send();

        if ($result['ok']) {
            $state->built = $current;
            $state->pending = null;
            $state->attempts = 0;
            $state->nextAttemptAt = null;
            $state->lastError = null;
            $state->lastSentAt = $t;
            $state->save();

            return self::SENT;
        }

        $state->lastError = $result['error'];
        $state->save();
        Log::warning('Site rebuild trigger failed; will retry.', [
            'attempts' => $state->attempts,
            'error' => $result['error'],
        ]);

        return self::FAILED;
    }

    /** Seconds to wait after the n-th failed attempt in a row: 2, 4, 8, 16, then 30 minutes. */
    private static function backoff(int $attempts): int
    {
        return 60 * min(30, 2 ** min($attempts, 5));
    }

    private function failed(DeployState $state, int $t, string $error): string
    {
        $state->attempts++;
        $state->nextAttemptAt = $t + self::backoff($state->attempts);
        $state->lastError = $error;
        $state->save();
        Log::warning('Site rebuild not triggered; will retry.', ['attempts' => $state->attempts, 'error' => $error]);

        return self::FAILED;
    }
}
