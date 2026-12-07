<?php

declare(strict_types=1);

/*
| The public forms: browser → this API → CMS intake (option A). Nothing is stored here.
| Turnstile and the CMS are faked; every forwarded request's HMAC signature is checked.
*/

use App\Http\Middleware\BuildToken;
use App\Modules\Forms\FormGuard;
use App\Modules\Forms\FormRules;
use App\Modules\Forms\Intake;
use App\Modules\Forms\Limiter;
use App\Modules\Forms\Turnstile;
use App\Support\Exceptions\ApiException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;

const FORMS_ORIGIN = 'https://mp.ama8.uk';
const INTAKE_KEY = 'intake-test-key-0123456789abcdefghijklmnop';

beforeEach(function () {
    config([
        'site.forms.intake_url' => 'https://cms.example.test',
        'site.forms.intake_key' => INTAKE_KEY,
        'site.forms.limiter_key' => 'limiter-test-key-abcdefghijklmnopqrstuvwxyz0123',
        'site.forms.turnstile_secret' => 'turnstile-secret',
        'site.forms.origins' => FORMS_ORIGIN,
        'cache.default' => 'array',
    ]);
    RateLimiter::clear('x');
});

/** Turnstile answers for an action/hostname; the CMS answers with $intake. */
function fakeForms(array $intake = ['reference' => 'P-2026-000124'], int $status = 201, string $action = '', string $hostname = 'mp.ama8.uk', bool $success = true): void
{
    Http::fake(function (ClientRequest $request) use ($intake, $status, $action, $hostname, $success) {
        if ($request->url() === Turnstile::VERIFY_URL) {
            parse_str($request->body(), $form);
            $expected = $action !== '' ? $action : 'any';

            return Http::response(['success' => $success && ($form['response'] ?? '') === 'ok-token', 'hostname' => $hostname,
                'action' => $expected === 'any' ? test()->turnstileAction : $expected]);
        }

        return Http::response($intake, $status);
    });
}

function contactBody(array $override = []): array
{
    return array_merge(['name' => 'سارة أحمد', 'email' => 'Sara@Example.com', 'phone' => '+964 770 123 4567', 'subject' => 'general',
        'message' => 'رسالة تجريبية طويلة بما يكفي للاختبار.', 'agree' => true, 'turnstile' => 'ok-token'], $override);
}

function petitionBody(array $override = []): array
{
    return array_merge(['name' => 'Ali Hasan', 'phone' => '07701234567', 'governorate' => 'basra', 'kind' => 'complaint', 'subject' => 'Water supply',
        'text' => str_repeat('نص المناشدة ', 5), 'agree' => 'true', 'turnstile' => 'ok-token'], $override);
}

function postForm($test, string $path, array $body, array $headers = []): TestResponse
{
    return $test->withHeaders(['Origin' => FORMS_ORIGIN, ...$headers])->postJson("/api/v1/public/{$path}", $body);
}

function postPetition($test, array $body, array $files = [], ?string $origin = FORMS_ORIGIN): TestResponse
{
    $server = ['CONTENT_LENGTH' => '2048', 'HTTP_ACCEPT' => 'application/json'] + ($origin !== null ? ['HTTP_ORIGIN' => $origin] : []);

    return $test->call('POST', '/api/v1/public/petitions', $body, [], $files === [] ? [] : ['files' => $files], $server);
}

function pdf(string $name = 'a.pdf', string $extra = ''): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n{$extra}\n%%EOF\n");
}

function png(string $name = 'p.png'): UploadedFile
{
    return UploadedFile::fake()->image($name, 10, 10);
}

/** Recomputes the HMAC like the CMS will, and checks it. */
function assertSigned(ClientRequest $request, string $payload): void
{
    $ts = (int) $request->header('X-Intake-Timestamp')[0];
    $nonce = $request->header('X-Intake-Nonce')[0];
    $path = (string) parse_url($request->url(), PHP_URL_PATH);

    expect($request->header('X-Intake-Signature')[0])->toBe(Intake::signature(INTAKE_KEY, $ts, $nonce, $path, $payload))
        ->and(abs($ts - time()))->toBeLessThan(5)
        ->and($nonce)->toMatch('/^[a-f0-9]{32}$/');
}

// ---------------------------------------------------------------- not connected yet

it('answers 503 "not available yet" until the CMS intake is configured', function (string $what) {
    config([$what => '']);

    foreach (['contact-messages', 'newsletter/subscribe'] as $path) {
        postForm($this, $path, contactBody())->assertStatus(503)->assertJson(['code' => 'NOT_AVAILABLE', 'message' => 'Not available yet.']);
    }
    postPetition($this, petitionBody())->assertStatus(503);
})->with(['site.forms.intake_url', 'site.forms.intake_key', 'site.forms.turnstile_secret']);

it('refuses a short intake key or a non-https intake URL (fails closed)', function (string $key, string $value) {
    config([$key => $value]);
    Http::fake();

    postForm($this, 'contact-messages', contactBody())->assertStatus(503);
    Http::assertNothingSent();
})->with([
    'short key' => ['site.forms.intake_key', 'short-key'],
    'http url' => ['site.forms.intake_url', 'http://cms.example.test'],
    'url with query' => ['site.forms.intake_url', 'https://cms.example.test/?x=1'],
]);

// ---------------------------------------------------------------- CORS and origin

it('allows CORS from the site only, without credentials, and only on the form paths', function () {
    $preflight = fn (string $path, string $origin) => $this->call('OPTIONS', "/api/v1/public/{$path}", [], [], [], [
        'HTTP_ORIGIN' => $origin, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type']);

    $ok = $preflight('petitions', FORMS_ORIGIN);
    expect($ok->headers->get('Access-Control-Allow-Origin'))->toBe(FORMS_ORIGIN)
        ->and($ok->headers->get('Access-Control-Allow-Credentials'))->toBeNull()
        ->and(strtoupper((string) $ok->headers->get('Access-Control-Allow-Methods')))->toBe('POST');

    // Another site never gets its own origin back (with one allowed origin the CORS package always
    // sends that one, which the browser rejects for anyone else; the server checks Origin too).
    expect($preflight('petitions', 'https://evil.example')->headers->get('Access-Control-Allow-Origin'))->not->toBe('https://evil.example')
        ->and($preflight('petitions', 'https://mp.ama8.uk.evil.example')->headers->get('Access-Control-Allow-Origin'))->not->toBe('https://mp.ama8.uk.evil.example')
        ->and($preflight('content', FORMS_ORIGIN)->headers->get('Access-Control-Allow-Origin'))->toBeNull()
        ->and($preflight('settings', FORMS_ORIGIN)->headers->get('Access-Control-Allow-Origin'))->toBeNull();
});

it('checks the Origin on the server too (403 for other sites or none)', function (?string $origin) {
    fakeForms();
    $this->turnstileAction = 'contact';

    $this->withHeaders($origin !== null ? ['Origin' => $origin] : [])->postJson('/api/v1/public/contact-messages', contactBody())
        ->assertStatus(403)->assertJson(['code' => 'FORBIDDEN']);
    Http::assertNothingSent();
})->with(['other site' => 'https://evil.example', 'http' => 'http://mp.ama8.uk', 'none' => null, 'null origin' => 'null']);

it('takes the allowed origins from the environment (final domain later)', function () {
    config(['site.forms.origins' => 'https://mp.ama8.uk, https://www.example.gov.iq ,http://bad.example,javascript:x']);

    expect(FormGuard::origins())->toBe(['https://mp.ama8.uk', 'https://www.example.gov.iq'])
        ->and(FormGuard::hostnames())->toBe(['mp.ama8.uk', 'www.example.gov.iq']);
});

it('keeps every other path read-only', function () {
    config(['site.build_token' => TEST_BUILD_TOKEN]);
    $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN, 'Origin' => FORMS_ORIGIN])->postJson('/api/v1/public/content', [])->assertStatus(405);
    $this->withHeaders(['Origin' => FORMS_ORIGIN])->putJson('/api/v1/public/petitions', [])->assertStatus(405);
    $this->withHeaders(['Origin' => FORMS_ORIGIN])->deleteJson('/api/v1/public/contact-messages')->assertStatus(405);
});

// ---------------------------------------------------------------- validation (422: field → code)

it('validates the contact form with the site\'s error codes', function (array $override, string $field, string $code) {
    Http::fake();

    postForm($this, 'contact-messages', contactBody($override))->assertStatus(422)
        ->assertJson(['code' => 'VALIDATION'])->assertJsonPath("errors.{$field}", $code);
    Http::assertNothingSent(); // not even Turnstile
})->with([
    'no name' => [['name' => ''], 'name', 'required'],
    'name too long' => [['name' => str_repeat('a', 101)], 'name', 'tooLong'],
    'name with markup' => [['name' => '<b>x</b>'], 'name', 'invalid'],
    'no email' => [['email' => null], 'email', 'required'],
    'bad email' => [['email' => 'not-an-email'], 'email', 'badEmail'],
    'IDN look-alike email' => [['email' => 'a@exаmple.com'], 'email', 'badEmail'],
    'bad phone' => [['phone' => '12345'], 'phone', 'badPhone'],
    'landline' => [['phone' => '0712345678'], 'phone', 'badPhone'],
    'unknown subject' => [['subject' => 'استفسار عام'], 'subject', 'invalid'],
    'short message' => [['message' => 'short'], 'message', 'tooShort'],
    'long message' => [['message' => str_repeat('x', 3001)], 'message', 'tooLong'],
    'not agreed' => [['agree' => false], 'agree', 'required'],
    'no turnstile' => [['turnstile' => ''], 'turnstile', 'required'],
    'unknown field (never echoed)' => [['isAdmin' => true], '_unknown', 'unknown'],
    'array instead of text' => [['message' => ['x']], 'message', 'required'],
]);

it('validates the petition form with the site\'s error codes', function (array $override, string $field, string $code) {
    Http::fake();

    postPetition($this, petitionBody($override))->assertStatus(422)->assertJsonPath("errors.{$field}", $code);
    Http::assertNothingSent();
})->with([
    'no phone' => [['phone' => ''], 'phone', 'required'],
    'bad phone' => [['phone' => '0770123'], 'phone', 'badPhone'],
    'governorate as a label' => [['governorate' => 'البصرة'], 'governorate', 'invalid'],
    'no governorate' => [['governorate' => ''], 'governorate', 'required'],
    'unknown kind' => [['kind' => 'other'], 'kind', 'invalid'],
    'text too short' => [['text' => str_repeat('x', 29)], 'text', 'tooShort'],
    'text too long' => [['text' => str_repeat('x', 3001)], 'text', 'tooLong'],
    'subject too short' => [['subject' => 'abc'], 'subject', 'tooShort'],
    'not agreed' => [['agree' => 'no'], 'agree', 'required'],
]);

it('accepts Iraqi mobiles in the usual forms, normalised to 07XXXXXXXXX', function (string $in) {
    expect(FormRules::normalisePhone($in))->toBe('07701234567');
})->with(['07701234567', '+9647701234567', '009647701234567', '0770 123 4567', '0770-123-4567', '٠٧٧٠١٢٣٤٥٦٧']);

it('checks petition files by their bytes: count, size and type', function (array $files, string $code) {
    Http::fake();

    postPetition($this, petitionBody(), $files)->assertStatus(422)->assertJsonPath('errors.files', $code);
    Http::assertNothingSent();
})->with([
    'six files' => [fn () => array_map(fn ($i) => pdf("f{$i}.pdf"), range(1, 6)), 'tooMany'],
    'over 5 MB' => [fn () => [UploadedFile::fake()->createWithContent('big.pdf', '%PDF-1.4'.str_repeat('a', 5 * 1024 * 1024))], 'tooBig'],
    'exe named .pdf' => [fn () => [UploadedFile::fake()->createWithContent('x.pdf', "MZ\x90\x00 this is not a pdf")], 'badType'],
    'html named .png' => [fn () => [UploadedFile::fake()->createWithContent('x.png', '<html><script>alert(1)</script></html>')], 'badType'],
    'svg image' => [fn () => [UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>')], 'badType'],
    'pdf with javascript' => [fn () => [pdf('js.pdf', '<< /OpenAction << /S /JavaScript /JS (app.alert(1)) >> >>')], 'badType'],
    'pdf with embedded file' => [fn () => [pdf('emb.pdf', '<< /Type /EmbeddedFile >>')], 'badType'],
    'pdf with launch action' => [fn () => [pdf('l.pdf', '<< /S /Launch /F (cmd.exe) >>')], 'badType'],
]);

it('refuses oversized requests before reading them', function () {
    Http::fake();

    postForm($this, 'contact-messages', contactBody(['message' => str_repeat('x', 40000)]))->assertStatus(413)->assertJson(['code' => 'TOO_LARGE']);
    Http::assertNothingSent();
});

// ---------------------------------------------------------------- Turnstile

it('refuses a failed, foreign or wrong-action Turnstile token', function (bool $success, string $hostname, string $action) {
    fakeForms(action: $action, hostname: $hostname, success: $success);
    $this->turnstileAction = 'contact';

    postForm($this, 'contact-messages', contactBody())->assertStatus(422)->assertJsonPath('errors.turnstile', 'captcha');
    Http::assertSentCount(1); // Turnstile only; nothing forwarded
})->with([
    'failed' => [false, 'mp.ama8.uk', 'contact'],
    'other site' => [true, 'evil.example', 'contact'],
    'token made for another form' => [true, 'mp.ama8.uk', 'newsletter'],
]);

it('fails closed when Turnstile cannot be reached', function () {
    Http::fake([Turnstile::VERIFY_URL => Http::response('down', 500), '*' => Http::response(['reference' => 'C-2026-000001'], 201)]);

    postForm($this, 'contact-messages', contactBody())->assertStatus(503)->assertJson(['code' => 'UNAVAILABLE']);
    Http::assertSentCount(1);
});

// ---------------------------------------------------------------- forwarding (signed, nothing kept)

it('forwards a contact message, signed, and returns the CMS reference number', function () {
    fakeForms(['reference' => 'C-2026-000042', 'internal' => 'never shown']);
    $this->turnstileAction = 'contact';

    postForm($this, 'contact-messages', contactBody())->assertStatus(201)
        ->assertJsonPath('reference', 'C-2026-000042')->assertJsonMissingPath('internal')
        ->assertJsonStructure(['reference', 'received']);

    Http::assertSent(function (ClientRequest $r) {
        if ($r->url() !== 'https://cms.example.test/internal/intake/contact') {
            return false;
        }
        assertSigned($r, $r->body());
        $payload = json_decode($r->body(), true);
        expect($payload['kind'])->toBe('contact')
            ->and($payload['fields'])->toBe(['name' => 'سارة أحمد', 'email' => 'sara@example.com', 'phone' => '07701234567',
                'subject' => 'general', 'message' => 'رسالة تجريبية طويلة بما يكفي للاختبار.'])
            ->and($r->body())->not->toContain('ok-token')->not->toContain('127.0.0.1');

        return true;
    });
});

it('streams petition files to the CMS with their hashes in the signed payload', function () {
    fakeForms(['reference' => 'P-2026-000124']);
    $this->turnstileAction = 'petition';
    $a = pdf('محضر.pdf');
    $b = png('صورة ../../etc/passwd.png');

    postPetition($this, petitionBody(), [$a, $b])->assertStatus(201)->assertJsonPath('reference', 'P-2026-000124');

    Http::assertSent(function (ClientRequest $r) use ($a, $b) {
        if (! str_ends_with($r->url(), '/internal/intake/petition')) {
            return false;
        }
        $parts = collect($r->data())->keyBy('name');
        $payload = (string) $parts['payload']['contents'];
        assertSigned($r, $payload);
        $json = json_decode($payload, true);
        expect($json['fields']['phone'])->toBe('07701234567')
            ->and($json['files'])->toHaveCount(2)
            ->and($json['files'][0])->toMatchArray(['part' => 'file0', 'name' => 'محضر.pdf', 'mime' => 'application/pdf', 'sha256' => hash_file('sha256', $a->getRealPath())])
            ->and($json['files'][1]['name'])->toBe('passwd.png') // no path from the client's file name
            ->and($json['files'][1]['sha256'])->toBe(hash_file('sha256', $b->getRealPath()))
            ->and($parts->keys()->all())->toBe(['payload', 'file0', 'file1']);

        return true;
    });
});

it('passes on only known field codes from the CMS, and hides everything else', function (int $status, array $answer, int $expected, ?array $errors) {
    fakeForms($answer, $status);
    $this->turnstileAction = 'contact';
    Log::spy();

    $response = postForm($this, 'contact-messages', contactBody())->assertStatus($expected);
    if ($errors !== null) {
        $response->assertExactJson(['message' => 'Validation failed.', 'code' => 'VALIDATION', 'errors' => $errors]);
    } else {
        expect($response->getContent())->not->toContain('SQLSTATE')->not->toContain('cms.example.test')->not->toContain('trace');
    }
})->with([
    'cms 422' => [422, ['message' => 'x', 'errors' => ['email' => 'badEmail', 'phone' => '<script>', 'weird field!' => 'required']], 422, ['email' => 'badEmail']],
    'cms 500' => [500, ['message' => 'SQLSTATE[42S02] trace at /var/www'], 502, null],
    // The CMS has it (2xx): "received" (202), never "failed", so the visitor doesn't send it twice.
    'cms 2xx without a reference' => [201, ['ok' => true], 202, null],
    'cms bad reference' => [201, ['reference' => '<img src=x>'], 202, null],
    'cms redirect' => [302, [], 502, null],
]);

it('logs a failed forward without any personal data', function () {
    fakeForms(['message' => 'down'], 500);
    $this->turnstileAction = 'contact';
    Log::spy();

    postForm($this, 'contact-messages', contactBody())->assertStatus(502);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $ctx) => $ctx === ['kind' => 'contact', 'status' => 500])->once();
});

// ---------------------------------------------------------------- limits

it('limits petitions per phone: 2 a day', function () {
    fakeForms(['reference' => 'P-2026-000001']);
    $this->turnstileAction = 'petition';

    postPetition($this, petitionBody())->assertStatus(201);
    postPetition($this, petitionBody(['phone' => '+964 770 123 4567']))->assertStatus(201);
    postPetition($this, petitionBody())->assertStatus(429)->assertHeader('Retry-After');
});

it('limits petitions per IP: 3 an hour', function () {
    fakeForms(['reference' => 'P-2026-000001']);
    $this->turnstileAction = 'petition';

    foreach (['07801234561', '07801234562', '07801234563'] as $phone) {
        postPetition($this, petitionBody(['phone' => $phone]))->assertStatus(201);
    }
    postPetition($this, petitionBody(['phone' => '07901234567']))->assertStatus(429)->assertJson(['code' => 'RATE_LIMITED']);
});

it('limits sign-ups per e-mail address, without telling the visitor (same 202, nothing forwarded)', function () {
    fakeForms(['status' => 'pending'], 202);
    $this->turnstileAction = 'newsletter';

    postForm($this, 'newsletter/subscribe', ['email' => 'a@example.com', 'turnstile' => 'ok-token'])->assertStatus(202)->assertExactJson(['status' => 'pending']);
    postForm($this, 'newsletter/subscribe', ['email' => 'A@example.com', 'turnstile' => 'ok-token'])->assertStatus(202)->assertExactJson(['status' => 'pending']);

    Http::assertSentCount(3); // Turnstile twice, the CMS once
});

// ---------------------------------------------------------------- newsletter

it('subscribes with double opt-in: the same answer whatever the address\'s state', function () {
    fakeForms(['status' => 'already-subscribed', 'id' => 'sub_1'], 202);
    $this->turnstileAction = 'newsletter';

    postForm($this, 'newsletter/subscribe', ['email' => 'a@example.com', 'lang' => 'en', 'turnstile' => 'ok-token'])
        ->assertStatus(202)->assertExactJson(['status' => 'pending']);

    Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), '/internal/intake/newsletter')
        && json_decode($r->body(), true)['fields'] === ['action' => 'subscribe', 'email' => 'a@example.com', 'lang' => 'en']);
});

it('forwards confirm and unsubscribe tokens to the CMS (no Turnstile)', function (string $action, string $status) {
    Http::fake(['*' => Http::response(['ok' => true], 200)]);
    $token = str_repeat('aB3_-', 8);

    postForm($this, "newsletter/{$action}", ['token' => $token])->assertOk()->assertExactJson(['status' => $status]);
    postForm($this, "newsletter/{$action}", ['token' => '../../x'])->assertStatus(422)->assertJsonPath('errors.token', 'invalid');

    Http::assertSentCount(1);
    Http::assertSent(fn (ClientRequest $r) => json_decode($r->body(), true)['fields'] === ['action' => $action, 'token' => $token]);
})->with([['confirm', 'confirmed'], ['unsubscribe', 'unsubscribed']]);

it('passes on an invalid or expired newsletter token as a field error', function () {
    Http::fake(['*' => Http::response(['errors' => ['token' => 'invalid']], 422)]);

    postForm($this, 'newsletter/confirm', ['token' => str_repeat('a', 32)])->assertStatus(422)->assertJsonPath('errors.token', 'invalid');
});

// ---------------------------------------------------------------- nothing kept

it('stores nothing: no database writes, no files kept', function () {
    fakeForms(['reference' => 'P-2026-000002']);
    $this->turnstileAction = 'petition';
    $writes = 0;
    DB::listen(function ($q) use (&$writes) {
        $writes += preg_match('/^\s*(insert|update|delete|create|replace)/i', $q->sql) ? 1 : 0;
    });
    $before = collect(File::allFiles(storage_path()))->map->getPathname()->sort()->values()->all();

    postPetition($this, petitionBody(), [pdf()])->assertStatus(201);

    expect($writes)->toBe(0)
        ->and(collect(File::allFiles(storage_path()))->map->getPathname()->sort()->values()->all())->toBe($before);
});

// ---------------------------------------------------------------- Turnstile switched off

it('works without Turnstile when it is switched off, and keeps every other gate', function () {
    config(['site.forms.turnstile_enabled' => false, 'site.forms.turnstile_secret' => '']);
    Http::fake(['*' => Http::response(['reference' => 'C-2026-000007'], 201)]);

    // No token needed; one the site still sends is ignored. Turnstile is never called.
    postForm($this, 'contact-messages', contactBody(['turnstile' => null]))->assertStatus(201)->assertJsonPath('reference', 'C-2026-000007');
    postForm($this, 'contact-messages', contactBody(['email' => 'b@example.com']))->assertStatus(201);
    Http::assertNotSent(fn (ClientRequest $r) => $r->url() === Turnstile::VERIFY_URL);

    // Still: field checks, origin check, per-e-mail and per-IP limits.
    postForm($this, 'contact-messages', contactBody(['email' => 'bad']))->assertStatus(422)->assertJsonPath('errors.email', 'badEmail');
    $this->withHeaders(['Origin' => 'https://evil.example'])->postJson('/api/v1/public/contact-messages', contactBody())->assertStatus(403);
    foreach (range(1, 3) as $i) {
        postForm($this, 'contact-messages', contactBody(['email' => "c{$i}@example.com"]));
    }
    postForm($this, 'contact-messages', contactBody(['email' => 'd@example.com']))->assertStatus(429);
});

it('keeps Turnstile on when the switch is missing (fails safe)', function () {
    config(['site.forms.turnstile_enabled' => null]);

    expect(Turnstile::enabled())->toBeTrue();
    postForm($this, 'contact-messages', contactBody(['turnstile' => '']))->assertStatus(422)->assertJsonPath('errors.turnstile', 'required');
});

// ---------------------------------------------------------------- security audit fixes (2026-12-06)

function fromIp($test, string $ip)
{
    return $test->withServerVariables(['REMOTE_ADDR' => $ip]);
}

it('keys the per-phone limit on phone + IP: someone else typing a citizen\'s phone can\'t lock the citizen out', function () {
    fakeForms();
    $this->turnstileAction = 'petition';

    // An attacker uses up the phone's quota from their own IP…
    fromIp($this, '203.0.113.9');
    postPetition($this, petitionBody())->assertStatus(201);
    postPetition($this, petitionBody())->assertStatus(201);
    postPetition($this, petitionBody())->assertStatus(429)->assertJson(['code' => 'RATE_LIMITED']);

    // …and the citizen, from their own IP, can still send.
    fromIp($this, '198.51.100.7');
    postPetition($this, petitionBody())->assertStatus(201);
});

it('charges the per-e-mail limit only when the CMS accepted the message', function () {
    $intakeAnswers = [502, 502, 201, 201, 201];
    Http::fake(function (ClientRequest $request) use (&$intakeAnswers) {
        if ($request->url() === Turnstile::VERIFY_URL) {
            return Http::response(['success' => true, 'hostname' => 'mp.ama8.uk', 'action' => 'contact']);
        }

        return Http::response(['reference' => 'C-2026-000009'], array_shift($intakeAnswers));
    });

    $codes = [];
    foreach (range(1, 5) as $i) {
        $codes[] = postForm($this, 'contact-messages', contactBody())->status();
    }

    // Two failed forwards cost nothing: three messages still went through (the limit is 3 a day).
    expect($codes)->toBe([502, 502, 201, 201, 201]);
    $key = 'form:contact-email:'.Limiter::digest("sara@example.com\n127.0.0.1");
    expect(RateLimiter::attempts($key))->toBe(3)
        ->and(RateLimiter::tooManyAttempts($key, 3))->toBeTrue();
});

it('keeps Turnstile on by default, even when the setting is missing from .env', function () {
    $old = getenv('FORMS_TURNSTILE_ENABLED');
    putenv('FORMS_TURNSTILE_ENABLED');
    unset($_ENV['FORMS_TURNSTILE_ENABLED'], $_SERVER['FORMS_TURNSTILE_ENABLED']);
    try {
        expect((require base_path('config/site.php'))['forms']['turnstile_enabled'])->toBeTrue();
    } finally {
        if ($old !== false) {
            putenv("FORMS_TURNSTILE_ENABLED={$old}");
        }
    }
    config(['site.forms.turnstile_enabled' => true, 'site.forms.turnstile_secret' => null]);
    postForm($this, 'contact-messages', contactBody())->assertStatus(503);
});

it('answers newsletter sign-up 202 for every CMS answer below 500, so nobody learns who is subscribed', function (int $status, array $body) {
    fakeForms($body, $status);
    $this->turnstileAction = 'newsletter';

    postForm($this, 'newsletter/subscribe', ['email' => 'known@example.com', 'turnstile' => 'ok-token'])
        ->assertStatus(202)->assertExactJson(['status' => 'pending'])->assertHeaderMissing('Retry-After');
})->with([
    'new address' => [202, ['status' => 'pending']],
    'already subscribed (422 duplicate)' => [422, ['errors' => ['email' => 'duplicate']]],
    'CMS limit (429)' => [429, []],
    'other refusal (400)' => [400, []],
    'not found (404)' => [404, []],
]);

it('answers newsletter sign-up 502 only when the CMS itself fails', function () {
    fakeForms(['message' => 'boom'], 500);
    $this->turnstileAction = 'newsletter';

    postForm($this, 'newsletter/subscribe', ['email' => 'a@example.com', 'turnstile' => 'ok-token'])->assertStatus(502);
});

it('checks and counts a limit in one locked step: parallel requests never get past it', function () {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Needs pcntl.');
    }
    $dir = storage_path('framework/testing/race-'.bin2hex(random_bytes(4)));
    File::ensureDirectoryExists($dir);
    config(['cache.default' => 'file', 'cache.stores.file.path' => $dir.'/cache', 'cache.stores.file.lock_path' => $dir.'/cache']);
    app('cache')->forgetDriver('file');
    app()->forgetInstance(Illuminate\Cache\RateLimiter::class);
    RateLimiter::clearResolvedInstances();
    $key = 'race:'.bin2hex(random_bytes(4));

    // 12 processes hit the same limit (3) at the same moment, on the file cache.
    $children = [];
    foreach (range(1, 12) as $i) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            usleep(20000);
            try {
                Limiter::hit($key, 3, 60);
                $result = 'ok';
            } catch (ApiException $e) {
                $result = (string) $e->status;
            }
            file_put_contents("{$dir}/child-{$i}", $result);
            posix_kill(posix_getpid(), SIGKILL); // leave without running the parent's shutdown code
        }
        $children[] = $pid;
    }
    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
    }

    $results = array_map(fn (string $f): string => (string) file_get_contents($f), glob("{$dir}/child-*"));
    File::deleteDirectory($dir);

    expect($results)->toHaveCount(12)
        ->and(array_count_values($results)['ok'] ?? 0)->toBe(3)
        ->and(array_count_values($results)['429'] ?? 0)->toBe(9);
});

it('refuses PDFs whose active content is hidden or can\'t be inspected', function (string $body) {
    $path = tempnam(sys_get_temp_dir(), 'pdf');
    file_put_contents($path, "%PDF-1.7\n".$body."\n%%EOF\n");
    try {
        expect(FormRules::inertPdf((string) file_get_contents($path)))->toBeFalse();
    } finally {
        unlink($path);
    }
})->with([
    'escaped /JavaScript (#61)' => ['1 0 obj << /S /J#61vaScript /JS (app.alert(1)) >> endobj'],
    'escaped /Launch (#4C)' => ['1 0 obj << /S /#4Caunch /F (cmd.exe) >> endobj'],
    'open action' => ['1 0 obj << /Type /Catalog /OpenAction 2 0 R >> endobj'],
    'link (/URI)' => ['1 0 obj << /S /URI /URI (https://evil.example) >> endobj'],
    'form submit' => ['1 0 obj << /S /SubmitForm /F (https://evil.example) >> endobj'],
    'remote go-to' => ['1 0 obj << /S /GoToR /F (other.pdf) >> endobj'],
    'import data' => ['1 0 obj << /S /ImportData /F (x.fdf) >> endobj'],
    'embedded go-to' => ['1 0 obj << /S /GoToE >> endobj'],
    'object stream' => ["1 0 obj << /Type /ObjStm /N 1 /First 4 /Length 3 >>\nstream\nabc\nendstream endobj"],
    'escaped object stream' => ["1 0 obj << /Type /Obj#53tm /N 1 /First 4 /Length 3 >>\nstream\nabc\nendstream endobj"],
    'encrypted' => ['trailer << /Encrypt 5 0 R >>'],
    'script inside a compressed stream' => [pdfStream(1, '/Filter /FlateDecode', gzcompress('<< /S /JavaScript /JS (app.alert(1)) >>'))],
    'filter we can\'t read (LZW)' => ["1 0 obj << /Length 3 /Filter /LZWDecode >>\nstream\nabc\nendstream endobj"],
    'filter chain with ASCII85' => ["1 0 obj << /Length 3 /Filter [/ASCII85Decode /FlateDecode] >>\nstream\nabc\nendstream endobj"],
    'broken compressed stream' => ["1 0 obj << /Length 3 /Filter /FlateDecode >>\nstream\nnot-zlib\nendstream endobj"],
    'stream with no end' => ["1 0 obj << /Length 3 /Filter /FlateDecode >>\nstream\nabc"],
]);

it('accepts plain PDFs, compressed page text and pictures', function () {
    $pdf = "%PDF-1.7\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n"
        .pdfStream(4, '/Filter /FlateDecode', gzcompress('BT /F1 12 Tf (Hello) Tj ET'))."\n"
        .pdfStream(5, '/Type /XObject /Subtype /Image /Filter /DCTDecode', "\xFF\xD8\xFF\xE0")."\n%%EOF\n";

    expect(FormRules::inertPdf($pdf))->toBeTrue();
});

it('needs its own limiter key: missing, short, weak or reused (APP_KEY, the intake key) means 503', function (?string $key) {
    fakeForms();
    $this->turnstileAction = 'contact';
    config(['site.forms.limiter_key' => $key === 'APP_KEY' ? config('app.key') : ($key === 'INTAKE' ? INTAKE_KEY : $key)]);

    postForm($this, 'contact-messages', contactBody())->assertStatus(503)->assertJson(['code' => 'NOT_AVAILABLE']);
    Http::assertNothingSent();
})->with([
    'missing' => [null],
    'short' => ['short-key'],
    'weak' => [str_repeat('ab', 20)],
    'APP_KEY' => ['APP_KEY'],
    'the intake key' => ['INTAKE'],
]);

it('refuses a weak or reused intake key (the forms stay 503)', function (string $key) {
    $build = 'build-token-for-this-test-0123456789abcdef';
    config(['site.build_token' => $build, 'site.forms.intake_key' => $key === 'BUILD' ? $build : $key]);

    expect(Intake::configured())->toBeFalse();
})->with([
    'one character repeated' => [str_repeat('a', 40)],
    'the build token' => ['BUILD'],
]);

it('files a resubmitted petition once: same Idempotency-Key, same reference, one forward', function () {
    fakeForms(['reference' => 'P-2026-000777']);
    $this->turnstileAction = 'petition';
    $key = '6f0e2c1a-9b7d-4e3f-8a21-5c4d3b2a1f00';

    $this->withServerVariables(['HTTP_IDEMPOTENCY_KEY' => $key]);
    postPetition($this, petitionBody())->assertStatus(201)->assertJsonPath('reference', 'P-2026-000777');
    postPetition($this, petitionBody())->assertStatus(201)->assertJsonPath('reference', 'P-2026-000777');

    $forwards = collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/internal/intake/'));
    expect($forwards)->toHaveCount(1);
    // The key goes to the CMS inside the signed payload, so it can refuse duplicates too.
    $payload = $forwards->first()[0]->data();
    expect(json_encode($payload))->toContain($key);
});

it('refuses a malformed Idempotency-Key, and answers 409 while the same key is still being sent', function () {
    fakeForms();
    $this->turnstileAction = 'contact';

    postForm($this, 'contact-messages', contactBody(), ['Idempotency-Key' => 'short'])
        ->assertStatus(422)->assertJsonPath('errors.idempotencyKey', 'invalid');

    $key = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
    $lock = Cache::lock('idem:contact:'.Limiter::digest("contact\n{$key}").':lock', 90);
    expect($lock->get())->toBeTrue();
    postForm($this, 'contact-messages', contactBody(), ['Idempotency-Key' => $key])->assertStatus(409)->assertJson(['code' => 'IN_PROGRESS']);
    $lock->release();
    postForm($this, 'contact-messages', contactBody(), ['Idempotency-Key' => $key])->assertStatus(201);
});

it('allows the Idempotency-Key header in CORS', function () {
    expect(config('cors.allowed_headers'))->toContain('Idempotency-Key');
});

// ---------------------------------------------------------------- run 2 (2026-12-06): forms hardening

it('refuses one Idempotency-Key used for a different submission', function () {
    fakeForms(['reference' => 'C-2026-000010']);
    $this->turnstileAction = 'contact';
    $key = 'bbbbbbbb-1111-4222-8333-444444444444';

    postForm($this, 'contact-messages', contactBody(), ['Idempotency-Key' => $key])->assertStatus(201);
    postForm($this, 'contact-messages', contactBody(['message' => 'رسالة أخرى مختلفة تماماً عن الأولى.']), ['Idempotency-Key' => $key])
        ->assertStatus(422)->assertJsonPath('errors.idempotencyKey', 'reused');
    postForm($this, 'contact-messages', contactBody(), ['Idempotency-Key' => $key])
        ->assertStatus(201)->assertJsonPath('reference', 'C-2026-000010');

    expect(collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), '/internal/intake/')))->toHaveCount(1);
});

it('remembers a submission the CMS accepted without a usable reference, and never files it twice', function () {
    fakeForms(['ok' => true]); // 201, no reference
    $this->turnstileAction = 'contact';
    $key = 'cccccccc-1111-4222-8333-444444444444';

    postForm($this, 'contact-messages', contactBody(), ['Idempotency-Key' => $key])->assertStatus(202)->assertJsonPath('status', 'received');
    postForm($this, 'contact-messages', contactBody(), ['Idempotency-Key' => $key])->assertStatus(202)->assertJsonPath('status', 'received');

    expect(collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), '/internal/intake/')))->toHaveCount(1);
});

it('logs a quiet newsletter answer that isn\'t a success, naming a rejected signature', function (int $status, bool $hint) {
    fakeForms(['message' => 'no'], $status);
    $this->turnstileAction = 'newsletter';
    Log::spy();

    postForm($this, 'newsletter/subscribe', ['email' => 'a@example.com', 'turnstile' => 'ok-token'])->assertStatus(202);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c = []) => str_contains($m, 'without success')
        && $c['status'] === $status && ($hint ? $c['hint'] === 'signature or intake key rejected' : ! isset($c['hint'])))->once();
})->with([[401, true], [403, true], [404, false], [422, false]]);

it('never echoes unknown field names in a 422', function () {
    Http::fake();

    $response = postForm($this, 'contact-messages', contactBody(['<script>x</script>' => 1, 'isAdmin' => true]))->assertStatus(422);

    expect($response->json('errors'))->toBe(['_unknown' => 'unknown'])
        ->and($response->getContent())->not->toContain('script')->not->toContain('isAdmin');
});

it('counts CORS preflights in the visitor limit and gives them the security headers', function () {
    fakeForms();
    config(['site.untrusted_per_minute' => 2]);
    $preflight = fn () => $this->call('OPTIONS', '/api/v1/public/contact-messages', [], [], [], [
        'HTTP_ORIGIN' => FORMS_ORIGIN, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type, idempotency-key',
    ]);

    $first = $preflight()->assertNoContent();
    expect($first->headers->get('Access-Control-Allow-Origin'))->toBe(FORMS_ORIGIN)
        ->and($first->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    $preflight()->assertNoContent();
    $preflight()->assertStatus(429);

    // An OPTIONS that isn't a preflight, or not on a form path, is still refused.
    config(['site.untrusted_per_minute' => 30]);
    $this->call('OPTIONS', '/api/v1/public/settings', [], [], [], ['HTTP_ORIGIN' => FORMS_ORIGIN, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET'])->assertStatus(405);
});

it('refuses a limiter key that is another secret in any written form', function (Closure $reuse) {
    fakeForms();
    $this->turnstileAction = 'contact';
    config(['site.forms.limiter_key' => $reuse()]);

    expect(Limiter::secret())->toBeNull();
    postForm($this, 'contact-messages', contactBody())->assertStatus(503);
})->with([
    'APP_KEY without "base64:"' => [fn () => substr((string) config('app.key'), 7)],
    'APP_KEY with spaces around' => [fn () => '  '.config('app.key').' '],
    'a previous APP_KEY' => [function () {
        config(['app.previous_keys' => ['base64:'.base64_encode('previous-key-0123456789abcdefghij')]]);

        return 'base64:'.base64_encode('previous-key-0123456789abcdefghij');
    }],
    'the deploy hook token' => [function () {
        config(['site.deploy.hook_url' => 'https://api.cloudflare.com/client/v4/pages/webhooks/deploy_hooks/9f8e7d6c-5b4a-3210-fedc-ba9876543210']);

        return '9f8e7d6c-5b4a-3210-fedc-ba9876543210';
    }],
    'the CMS database password' => [function () {
        config(['database.connections.cms.password' => 'cms-db-Passw0rd-xyz-1234567890-QRS']);

        return 'cms-db-Passw0rd-xyz-1234567890-QRS';
    }],
]);

it('applies the same weak and reuse rules to the build token', function (Closure $token, bool $valid) {
    config(['site.build_token' => $token()]);

    expect(BuildToken::configured() !== null)->toBe($valid);
})->with([
    'a good token' => [fn () => 'build-token-7f3a9c1e5b2d8f4a6c0e9b1d3f5a7c9e', true],
    'only 9 different characters' => [fn () => str_repeat('abcdefghi', 4), false],
    'APP_KEY\'s base64 text' => [fn () => substr((string) config('app.key'), 7), false],
    'the intake key' => [fn () => INTAKE_KEY, false],
    'the deploy hook token' => [function () {
        config(['site.deploy.hook_url' => 'https://api.cloudflare.com/client/v4/pages/webhooks/deploy_hooks/9f8e7d6c-5b4a-3210-fedc-ba9876543210']);

        return '9f8e7d6c-5b4a-3210-fedc-ba9876543210';
    }, false],
]);

it('answers the browser preflight on every form route: Idempotency-Key allowed, exact origin, no credentials', function (string $path) {
    $preflight = fn (string $origin) => $this->call('OPTIONS', "/api/v1/public/{$path}", [], [], [], [
        'HTTP_ORIGIN' => $origin, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type, idempotency-key',
    ]);

    $ok = $preflight(FORMS_ORIGIN)->assertNoContent();
    $allowed = array_map('trim', explode(',', strtolower((string) $ok->headers->get('Access-Control-Allow-Headers'))));
    expect($allowed)->toContain('content-type')->toContain('idempotency-key')
        ->and($ok->headers->get('Access-Control-Allow-Origin'))->toBe(FORMS_ORIGIN)
        ->and($ok->headers->get('Access-Control-Allow-Methods'))->toBe('POST')
        ->and($ok->headers->has('Access-Control-Allow-Credentials'))->toBeFalse();

    // Another origin, or one that only looks like it, is never echoed back: the answer names only the
    // site's exact origin (or none), so the browser refuses it. (The server also refuses its POST: 403.)
    foreach (['https://evil.example', 'https://mp.ama8.uk.evil.example', 'http://mp.ama8.uk'] as $other) {
        expect($preflight($other)->headers->get('Access-Control-Allow-Origin'))->toBeIn([null, FORMS_ORIGIN]);
    }
})->with(['contact-messages', 'petitions', 'newsletter/subscribe', 'newsletter/confirm', 'newsletter/unsubscribe']);

it('sends one address at most one confirmation e-mail per 10 minutes and 3 a day, from any number of IPs, with Turnstile off', function () {
    config(['site.forms.turnstile_enabled' => false]);
    fakeForms(['status' => 'pending'], 202);
    $intakeCalls = fn (): int => count(Http::recorded(fn (ClientRequest $r) => str_ends_with($r->url(), '/internal/intake/newsletter')));
    $round = function (int $ipBase) {
        foreach (range(1, 10) as $i) { // ten different clients, the same victim address
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.($ipBase + $i)]);
            postForm($this, 'newsletter/subscribe', ['email' => 'Victim@Example.com'])
                ->assertStatus(202)->assertExactJson(['status' => 'pending']); // never tells the visitor
        }
    };

    $round(0);
    expect($intakeCalls())->toBe(1);

    $this->travel(11)->minutes();
    $round(10);
    $this->travel(11)->minutes();
    $round(20);
    expect($intakeCalls())->toBe(3);

    $this->travel(11)->minutes();
    $round(30);
    expect($intakeCalls())->toBe(3); // the day's 3 are used

    $this->travel(1)->days();
    $round(40);
    expect($intakeCalls())->toBe(4)
        ->and(Http::recorded(fn (ClientRequest $r) => $r->url() === Turnstile::VERIFY_URL))->toBeEmpty();

    // Per client: one IP can't go through many addresses either (5 an hour).
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
    foreach (range(1, 5) as $i) {
        postForm($this, 'newsletter/subscribe', ['email' => "other{$i}@example.com"])->assertStatus(202);
    }
    postForm($this, 'newsletter/subscribe', ['email' => 'other6@example.com'])->assertStatus(429);
});

it('gives the per-address allowance back when the CMS could not be reached', function () {
    config(['site.forms.turnstile_enabled' => false]);
    $answers = [Http::response(['message' => 'down'], 503), Http::response(['status' => 'pending'], 202)];
    Http::fake(function () use (&$answers) {
        return array_shift($answers);
    });
    postForm($this, 'newsletter/subscribe', ['email' => 'retry@example.com'])->assertStatus(502);

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.200']);
    postForm($this, 'newsletter/subscribe', ['email' => 'retry@example.com'])->assertStatus(202);

    expect(Http::recorded(fn (ClientRequest $r) => str_ends_with($r->url(), '/internal/intake/newsletter')))->toHaveCount(2);
});
