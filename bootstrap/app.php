<?php

declare(strict_types=1);

use App\Http\Middleware\BuildToken;
use App\Http\Middleware\GuardRequests;
use App\Http\Middleware\JsonUtf8;
use App\Http\Middleware\SecurityHeaders;
use App\Support\Exceptions\ApiException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Middleware\ValidatePathEncoding;
use Illuminate\Http\Middleware\ValidatePostSize;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// Errors use the same shape as the CMS API: { message, code, errors? }. Never a trace, path, SQL or version.
$error = static fn (int $status, string $message, string $code, ?array $errors = null, array $headers = []): JsonResponse => response()->json(
    array_filter(['message' => $message, 'code' => $code, 'errors' => $errors], static fn ($v) => $v !== null),
    $status,
    $headers,
);

$httpCodes = [400 => 'BAD_REQUEST', 401 => 'UNAUTHENTICATED', 403 => 'FORBIDDEN', 404 => 'NOT_FOUND',
    405 => 'METHOD_NOT_ALLOWED', 413 => 'TOO_LARGE', 414 => 'TOO_LARGE', 429 => 'RATE_LIMITED', 503 => 'UNAVAILABLE'];

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Trusted proxies: only the list in TRUSTED_PROXIES (config/trustedproxy.php), empty by default.
        // Global, outermost first: headers go on every response (errors included), then the build
        // token is checked, then one limit + GET/HEAD-only gate for everything without the token.
        // The whole global stack, in order. Ours run right after TrustProxies (so the client IP is
        // known) and BEFORE HandleCors: a CORS preflight is counted by the limit and gets the headers.
        $middleware->use([
            ValidatePathEncoding::class,
            InvokeDeferredCallbacks::class,
            TrustProxies::class,
            SecurityHeaders::class, JsonUtf8::class, BuildToken::class, GuardRequests::class,
            HandleCors::class,
            PreventRequestsDuringMaintenance::class,
            ValidatePostSize::class,
            TrimStrings::class,
            ConvertEmptyStringsToNull::class,
        ]);
        // The api group is stateless: no session, no cookies. Endpoints other than /health require
        // the token (RequireBuildToken, routes/api.php).
    })
    ->withExceptions(function (Exceptions $exceptions) use ($error, $httpCodes): void {
        $exceptions->shouldRenderJsonWhen(static fn (): bool => true);

        // Expected answers (401, 404, 429…) are not errors worth logging.
        $exceptions->dontReport([ApiException::class]);

        $exceptions->render(static fn (ApiException $e) => $error($e->status, $e->getMessage(), $e->errorCode, $e->errors, $e->headers));

        $exceptions->render(static function (ValidationException $e) use ($error) {
            $errors = [];
            foreach ($e->errors() as $field => $messages) {
                $errors[$field] = $messages[0] ?? 'invalid';
            }

            return $error(422, 'Validation failed.', 'VALIDATION', $errors);
        });

        $exceptions->render(static fn (ModelNotFoundException|NotFoundHttpException $e) => $error(404, 'Not found.', 'NOT_FOUND'));

        $exceptions->render(static fn (MethodNotAllowedHttpException $e) => $error(405, 'This API is read-only.', 'METHOD_NOT_ALLOWED', null, ['Allow' => 'GET, HEAD']));

        // Any other HTTP error (400 bad request/host, 413, …): our shape, a fixed message, never details.
        $exceptions->render(static function (HttpExceptionInterface $e) use ($error, $httpCodes) {
            $status = $e->getStatusCode();

            return $error($status, $status >= 500 ? 'Server error.' : 'Bad request.', $httpCodes[$status] ?? ($status >= 500 ? 'SERVER_ERROR' : 'BAD_REQUEST'));
        });

        // Everything else is a 500 with no details. Laravel's debug page only when APP_DEBUG is on,
        // which config/app.php never allows in production.
        $exceptions->render(static function (Throwable $e) use ($error) {
            return config('app.debug') ? null : $error(500, 'Server error.', 'SERVER_ERROR');
        });
    })->create();
