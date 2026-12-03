<?php

declare(strict_types=1);

namespace App\Modules\Forms;

use App\Support\Exceptions\ApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cloudflare Turnstile, checked on the server (the secret stays in .env, never in the site).
 * Accepts only success, the site's own hostname and the expected action; Cloudflare refuses a
 * token used twice. If Cloudflare can't be reached: refuse (fail closed, 503).
 */
final class Turnstile
{
    public const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /** Off only when FORMS_TURNSTILE_ENABLED=false. */
    public static function enabled(): bool
    {
        return config('site.forms.turnstile_enabled', true) !== false;
    }

    public static function secret(): ?string
    {
        $secret = trim((string) config('site.forms.turnstile_secret', ''));

        return $secret !== '' ? $secret : null;
    }

    /** @return bool true when the token is valid for this action */
    public function verify(string $token, string $action, string $ip): bool
    {
        $secret = self::secret() ?? throw Intake::notAvailable();

        try {
            $response = Http::asForm()->timeout(8)->connectTimeout(4)->withOptions(['allow_redirects' => false])
                ->post(self::VERIFY_URL, ['secret' => $secret, 'response' => $token, 'remoteip' => $ip]);
        } catch (ConnectionException) {
            throw self::unreachable();
        }
        if (! $response->successful() || ! is_array($response->json())) {
            throw self::unreachable();
        }

        return $response->json('success') === true
            && $response->json('action') === $action
            && in_array($response->json('hostname'), FormGuard::hostnames(), true);
    }

    private static function unreachable(): ApiException
    {
        Log::warning('Turnstile could not be reached.');

        return new ApiException(503, 'Could not check the form right now. Please try again later.', 'UNAVAILABLE', headers: ['Retry-After' => '60']);
    }
}
