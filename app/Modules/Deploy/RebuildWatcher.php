<?php

declare(strict_types=1);

namespace App\Modules\Deploy;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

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

    public function tick(CarbonInterface $now, bool $force = false): string
    {
        $state = DeployState::load();
        $current = $this->fingerprint->compute($now);
        $t = $now->getTimestamp();
        $day = $now->copy()->utc()->format('Y-m-d');
        // An operator's --force passes the daily cap; a corrupt state file forces a build but not past the cap.
        $operatorForce = $force;
        if ($state->corrupt) {
            Log::warning('Deploy state file was corrupt; rebuilding to be safe.');
            $force = true;
        }

        // First run on a new server: remember the current state, don't rebuild for nothing.
        if ($state->built === null && ! $force) {
            $state->built = $current;
            $state->save();

            return self::INITIALIZED;
        }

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

                return self::WAITING;
            }

            $quietFor = $t - (int) $state->pending['lastChange'];
            $waitingFor = $t - (int) $state->pending['firstSeen'];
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
            return self::UNCONFIGURED; // stays pending until the hook URL is set
        }

        $cap = max(1, (int) config('site.deploy.max_per_day', 48));
        if (! $operatorForce && $state->sentOn($day) >= $cap) {
            if ($state->pending === null || $state->pending['hash'] !== $current) {
                $state->pending = ['hash' => $current, 'firstSeen' => $state->pending['firstSeen'] ?? $t, 'lastChange' => $t];
            }
            $state->save();
            Log::warning('Daily cap on site rebuilds reached; the change waits for tomorrow (UTC).', ['cap' => $cap]);

            return self::CAPPED;
        }

        $state->sentToday = $state->sentOn($day) + 1; // counted when called, so failures count too
        $state->sentDay = $day;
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

        $state->attempts++;
        $state->nextAttemptAt = $t + 60 * min(30, 2 ** $state->attempts);
        $state->lastError = $result['error'];
        $state->save();

        Log::warning('Site rebuild trigger failed; will retry.', [
            'attempts' => $state->attempts,
            'error' => $result['error'],
        ]);

        return self::FAILED;
    }
}
