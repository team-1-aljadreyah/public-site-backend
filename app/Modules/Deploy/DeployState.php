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

    public static function load(): self
    {
        $state = new self;
        $disk = Storage::disk('local');
        $file = (string) config('site.deploy.state_file', 'deploy-state.json');

        if (! $disk->exists($file)) {
            return $state;
        }

        $data = json_decode((string) $disk->get($file), true);
        if (! is_array($data) || (isset($data['built']) && ! is_string($data['built']))) {
            $state->corrupt = true;

            return $state;
        }

        $state->built = is_string($data['built'] ?? null) ? $data['built'] : null;
        $state->pending = is_array($data['pending'] ?? null) ? $data['pending'] : null;
        $state->attempts = (int) ($data['attempts'] ?? 0);
        $state->nextAttemptAt = isset($data['nextAttemptAt']) ? (int) $data['nextAttemptAt'] : null;
        $state->lastError = is_string($data['lastError'] ?? null) ? $data['lastError'] : null;
        $state->lastSentAt = isset($data['lastSentAt']) ? (int) $data['lastSentAt'] : null;
        $state->sentDay = is_string($data['sentDay'] ?? null) ? $data['sentDay'] : null;
        $state->sentToday = (int) ($data['sentToday'] ?? 0);

        return $state;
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
