<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Modules\Forms\FormGuard;
use App\Modules\Forms\FormRules;
use App\Modules\Forms\Idempotency;
use App\Modules\Forms\Intake;
use App\Modules\Forms\Limiter;
use App\Modules\Forms\Turnstile;
use App\Support\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * The public forms (docs/backend.md §5, docs/forms-design.md). Called from visitors' browsers.
 * Order: available? → origin, size, per-IP limit → fields → Turnstile → resubmit (Idempotency-Key)? →
 * per-phone/e-mail limit (value + IP, kept only if the CMS accepted it) → forward to the CMS intake.
 * Nothing is stored here; the answer is the CMS's reference number.
 */
final class FormsController extends Controller
{
    public function __construct(
        private readonly FormGuard $guard,
        private readonly Turnstile $turnstile,
        private readonly Intake $intake,
    ) {}

    public function contact(Request $request): JsonResponse
    {
        $this->available(true);
        $this->guard->check($request, 'contact', FormGuard::MAX_JSON_BYTES);
        [$fields, $errors] = FormRules::contact($request);
        $key = Idempotency::key($request);
        $this->human($request, 'contact', $errors);

        return $this->received(Idempotency::once('contact', $key, Idempotency::submission('contact', $fields), fn (): array => $this->guard->withValueLimit(
            $request, 'contact-email', $fields['email'], 3, 86400,
            fn (): array => $this->intake->send('contact', $fields, [], $key),
        )));
    }

    public function petition(Request $request): JsonResponse
    {
        $this->available(true);
        $this->guard->check($request, 'petition', FormGuard::MAX_PETITION_BYTES);
        [$fields, $errors] = FormRules::petition($request);
        $key = Idempotency::key($request);
        $this->human($request, 'petition', $errors);
        $files = $fields['files'];
        unset($fields['files']);

        return $this->received(Idempotency::once('petition', $key, Idempotency::submission('petition', $fields, $files), fn (): array => $this->guard->withValueLimit(
            $request, 'petition-phone', (string) $fields['phone'], 2, 86400,
            fn (): array => $this->intake->send('petition', $fields, $files, $key),
        )));
    }

    /**
     * Double opt-in: the CMS sends the confirmation e-mail. Always 202 "pending" once the form is
     * valid and the CMS answered below 500 (also its 422 duplicate and 429), so nobody can learn
     * whether an address is subscribed. Only a CMS failure (5xx, unreachable) is 502.
     */
    /** Confirmation e-mails to one address, from any client: [max, seconds]. */
    public const ADDRESS_LIMITS = [[1, 600], [3, 86400]];

    public function subscribe(Request $request): JsonResponse
    {
        $this->available(true);
        $this->guard->check($request, 'newsletter', FormGuard::MAX_JSON_BYTES);
        [$fields, $errors] = FormRules::subscribe($request);
        $this->human($request, 'newsletter', $errors);
        try {
            // Per address and client, and per address alone (from any number of IPs): one confirmation
            // e-mail per 10 minutes and 3 a day, also while Turnstile is off. The address's owner already
            // has a valid link from the last one, so refusing more loses nothing.
            $this->guard->withValueLimit($request, 'newsletter-email', $fields['email'], 1, 600,
                fn (): array => $this->guard->withGlobalValueLimit('newsletter-address', $fields['email'], self::ADDRESS_LIMITS,
                    fn (): array => $this->intake->send('newsletter', ['action' => 'subscribe', ...$fields], quiet: true)));
        } catch (ApiException $e) {
            // Our own per-address limit says the same as success: the address was already asked recently.
            if ($e->status !== 429) {
                throw $e;
            }
        }

        return response()->json(['status' => 'pending'], 202);
    }

    /** From the CMS e-mail's link (the site's page posts the token here). No Turnstile: the token is the proof. */
    public function confirm(Request $request): JsonResponse
    {
        return $this->link($request, 'confirm', 'confirmed');
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        return $this->link($request, 'unsubscribe', 'unsubscribed');
    }

    private function link(Request $request, string $action, string $status): JsonResponse
    {
        $this->available(false);
        $this->guard->check($request, 'newsletter-link', FormGuard::MAX_JSON_BYTES);
        [$fields, $errors] = FormRules::token($request);
        if ($errors !== []) {
            throw ApiException::validation('Validation failed.', $errors);
        }
        $this->intake->send('newsletter', ['action' => $action, 'token' => $fields['token']]);

        return response()->json(['status' => $status]);
    }

    /** 503 until the CMS intake (and, for forms people fill in, the limiter key and Turnstile) is configured. */
    private function available(bool $turnstile): void
    {
        if (! Intake::configured() || FormGuard::origins() === []
            || ($turnstile && (Limiter::secret() === null || (Turnstile::enabled() && Turnstile::secret() === null)))) {
            throw Intake::notAvailable();
        }
    }

    /** Field errors and the Turnstile token first (422), then Turnstile itself (unless switched off). */
    private function human(Request $request, string $action, array $errors): void
    {
        if (! Turnstile::enabled()) {
            // A token the site still sends is accepted and ignored.
            if ($errors !== []) {
                throw ApiException::validation('Validation failed.', $errors);
            }

            return;
        }
        $token = FormRules::turnstile($request, $errors);
        if ($errors !== []) {
            throw ApiException::validation('Validation failed.', $errors);
        }
        if ($token === null || ! $this->turnstile->verify($token, $action, (string) $request->ip())) {
            throw ApiException::validation('Validation failed.', ['turnstile' => 'captcha']);
        }
    }

    private function received(array $answer): JsonResponse
    {
        $reference = Intake::reference($answer['reference'] ?? null);
        if ($reference === null) {
            // The CMS accepted it (2xx) but gave no usable reference: it is filed, so say so (202),
            // never "failed", which would make the visitor send it again.
            Log::warning('Form intake accepted a submission without a valid reference.');

            return response()->json(['status' => 'received', 'received' => now()->utc()->format('Y-m-d\TH:i:s\Z')], 202);
        }

        return response()->json(['reference' => $reference, 'received' => now()->utc()->format('Y-m-d\TH:i:s\Z')], 201);
    }
}
