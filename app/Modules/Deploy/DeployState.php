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
            return $state;
        }

        $state->built = is_string($data['built'] ?? null) ? $data['built'] : null;
        $state->pending = is_array($data['pending'] ?? null) ? $data['pending'] : null;
        $state->attempts = (int) ($data['attempts'] ?? 0);
        $state->nextAttemptAt = isset($data['nextAttemptAt']) ? (int) $data['nextAttemptAt'] : null;
        $state->lastError = is_string($data['lastError'] ?? null) ? $data['lastError'] : null;
        $state->lastSentAt = isset($data['lastSentAt']) ? (int) $data['lastSentAt'] : null;

        return $state;
    }

    public function save(): void
    {
        $file = (string) config('site.deploy.state_file', 'deploy-state.json');

        Storage::disk('local')->put($file, (string) json_encode([
            'built' => $this->built,
            'pending' => $this->pending,
            'attempts' => $this->attempts,
            'nextAttemptAt' => $this->nextAttemptAt,
            'lastError' => $this->lastError,
            'lastSentAt' => $this->lastSentAt,
        ], JSON_PRETTY_PRINT));
    }
}
