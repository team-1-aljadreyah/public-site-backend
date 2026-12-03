<?php

declare(strict_types=1);

/*
| The public forms: browser → this API → CMS intake (option A). Nothing is stored here.
| Turnstile and the CMS are faked; every forwarded request's HMAC signature is checked.
*/

use App\Modules\Forms\FormGuard;
use App\Modules\Forms\FormRules;
use App\Modules\Forms\Intake;
use App\Modules\Forms\Turnstile;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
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
    'unknown field' => [['isAdmin' => true], 'isAdmin', 'unknown'],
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
    'cms 2xx without a reference' => [201, ['ok' => true], 502, null],
    'cms bad reference' => [201, ['reference' => '<img src=x>'], 502, null],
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

it('limits sign-ups per e-mail address', function () {
    fakeForms(['status' => 'pending'], 202);
    $this->turnstileAction = 'newsletter';

    postForm($this, 'newsletter/subscribe', ['email' => 'a@example.com', 'turnstile' => 'ok-token'])->assertStatus(202);
    postForm($this, 'newsletter/subscribe', ['email' => 'A@example.com', 'turnstile' => 'ok-token'])->assertStatus(429);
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
