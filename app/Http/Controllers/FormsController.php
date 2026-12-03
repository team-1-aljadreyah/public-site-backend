<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Modules\Forms\FormGuard;
use App\Modules\Forms\FormRules;
use App\Modules\Forms\Intake;
use App\Modules\Forms\Turnstile;
use App\Support\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The public forms (docs/backend.md §5, docs/forms-design.md). Called from visitors' browsers.
 * Order: available? → origin, size, per-IP limit → fields → Turnstile → per-phone/e-mail limit →
 * forward to the CMS intake. Nothing is stored here; the answer is the CMS's reference number.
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
        $this->human($request, 'contact', $errors);
        $this->guard->limitValue('contact-email', $fields['email'], 3, 86400);

        return $this->received($this->intake->send('contact', $fields));
    }

    public function petition(Request $request): JsonResponse
    {
        $this->available(true);
        $this->guard->check($request, 'petition', FormGuard::MAX_PETITION_BYTES);
        [$fields, $errors] = FormRules::petition($request);
        $this->human($request, 'petition', $errors);
        $this->guard->limitValue('petition-phone', (string) $fields['phone'], 2, 86400);
        $files = $fields['files'];
        unset($fields['files']);

        return $this->received($this->intake->send('petition', $fields, $files));
    }

    /** Double opt-in: the CMS sends the confirmation e-mail. Same answer whatever the address's state. */
    public function subscribe(Request $request): JsonResponse
    {
        $this->available(true);
        $this->guard->check($request, 'newsletter', FormGuard::MAX_JSON_BYTES);
        [$fields, $errors] = FormRules::subscribe($request);
        $this->human($request, 'newsletter', $errors);
        $this->guard->limitValue('newsletter-email', $fields['email'], 1, 600);
        $this->intake->send('newsletter', ['action' => 'subscribe', ...$fields]);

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

    /** 503 until the CMS intake (and, for forms people fill in, Turnstile) is configured. */
    private function available(bool $turnstile): void
    {
        if (! Intake::configured() || FormGuard::origins() === [] || ($turnstile && Turnstile::enabled() && Turnstile::secret() === null)) {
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
        $reference = Intake::reference($answer['reference'] ?? null)
            ?? throw new ApiException(502, 'Could not send right now. Please try again later.', 'INTAKE_FAILED');

        return response()->json(['reference' => $reference, 'received' => now()->utc()->format('Y-m-d\TH:i:s\Z')], 201);
    }
}
