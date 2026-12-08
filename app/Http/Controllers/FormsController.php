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
        $this->available();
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
        $this->available();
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

    /** 503 until the CMS intake, the limiter key and Turnstile (when on) are configured. */
    private function available(): void
    {
        if (! Intake::configured() || FormGuard::origins() === []
            || Limiter::secret() === null || (Turnstile::enabled() && Turnstile::secret() === null)) {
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
