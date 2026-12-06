<?php

declare(strict_types=1);

namespace App\Modules\Deploy;

use Illuminate\Support\Facades\Storage;

/**
 * What the watcher remembers between cron runs. Kept in a small JSON file
 * (storage/app/private/deploy-state.json) because this app has no database of its own.
 *
 * built        fingerprint of the last state a build was successfully asked for
 * pending      { hash, firstSeen, lastChange } of a change still waiting for quiet
 * attempts     failed hook calls in a row; nextAttemptAt delays the next try
 * sentDay/sentToday  hook calls on that UTC day (the daily cap)
 *
 * Saved atomically (temp file + rename), so a crash never leaves half a file. A file that exists
 * but can't be read (corrupt) sets $corrupt: the watcher then rebuilds instead of treating it as a
 * first run, which would silently drop a pending change.
 */
final class DeployState
{
    public ?string $built = null;

    /** @var array{hash: string, firstSeen: int, lastChange: int}|null */
    public ?array $pending = null;

    public int $attempts = 0;

    public ?int $nextAttemptAt = null;

    public ?string $lastError = null;

    public ?int $lastSentAt = null;

    public ?string $sentDay = null;

    public int $sentToday = 0;

    /** The file existed but was not a valid state. */
    public bool $corrupt = false;

    /**
     * Stands in for "built" when we don't know what the site was last built from (a corrupt file, or
     * a forced build that failed on a new server). It never equals a fingerprint, so the current state
     * always counts as a change and is rebuilt: a pending change is never dropped as a "first run".
     */
    public const UNKNOWN = 'unknown';

    public static function load(): self
    {
        $state = new self;
        $disk = Storage::disk('local');
        $file = (string) config('site.deploy.state_file', 'deploy-state.json');

        if (! $disk->exists($file)) {
            return $state;
        }

        $data = json_decode((string) $disk->get($file), true);
        if (! is_array($data)) {
            return $state->markCorrupt(countKnown: false);
        }

        // The daily count is read first and kept even when the rest is bad: a broken file must not
        // reset the cap. If the count itself is unreadable, RebuildWatcher treats the cap as reached.
        $day = $data['sentDay'] ?? null;
        $count = $data['sentToday'] ?? 0;
        if (! ($day === null || (is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}\z/', $day) === 1))
            || ! is_int($count) || $count < 0) {
            return $state->markCorrupt(countKnown: false);
        }
        $state->sentDay = $day;
        $state->sentToday = $count;

        $pending = $data['pending'] ?? null;
        if ((isset($data['built']) && ! is_string($data['built'])) || ($pending !== null && ! self::validPending($pending))) {
            return $state->markCorrupt(countKnown: true);
        }

        $state->built = is_string($data['built'] ?? null) ? $data['built'] : null;
        $state->pending = $pending;
        $state->attempts = max(0, (int) ($data['attempts'] ?? 0));
        $state->nextAttemptAt = isset($data['nextAttemptAt']) ? (int) $data['nextAttemptAt'] : null;
        $state->lastError = is_string($data['lastError'] ?? null) ? $data['lastError'] : null;
        $state->lastSentAt = isset($data['lastSentAt']) ? (int) $data['lastSentAt'] : null;

        return $state;
    }

    /** False when a corrupt file's daily count could not be read. */
    public bool $countKnown = true;

    private function markCorrupt(bool $countKnown): self
    {
        $this->corrupt = true;
        $this->countKnown = $countKnown;
        if (! $countKnown) {
            $this->sentDay = null;
            $this->sentToday = 0;
        }

        return $this;
    }

    /** { hash: string, firstSeen: int, lastChange: int } and nothing else will do. */
    private static function validPending(mixed $pending): bool
    {
        return is_array($pending) && is_string($pending['hash'] ?? null)
            && is_int($pending['firstSeen'] ?? null) && is_int($pending['lastChange'] ?? null);
    }

    public function save(): void
    {
        $file = (string) config('site.deploy.state_file', 'deploy-state.json');
        $path = Storage::disk('local')->path($file);
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $json = json_encode([
            'built' => $this->built,
            'pending' => $this->pending,
            'attempts' => $this->attempts,
            'nextAttemptAt' => $this->nextAttemptAt,
            'lastError' => $this->lastError,
            'lastSentAt' => $this->lastSentAt,
            'sentDay' => $this->sentDay,
            'sentToday' => $this->sentToday,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

        // Same folder, so rename() is atomic: readers see the old file or the new one, never half.
        $tmp = $dir.DIRECTORY_SEPARATOR.'.'.basename($path).'.'.bin2hex(random_bytes(6)).'.tmp';
        if (file_put_contents($tmp, $json, LOCK_EX) !== strlen($json) || ! rename($tmp, $path)) {
            @unlink($tmp);

            throw new \RuntimeException('Could not save the deploy state.');
        }
    }

    /** Hook calls already made on $day (UTC 'Y-m-d'). */
    public function sentOn(string $day): int
    {
        return $this->sentDay === $day ? $this->sentToday : 0;
    }
}
