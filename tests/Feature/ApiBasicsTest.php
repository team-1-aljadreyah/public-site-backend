<?php

declare(strict_types=1);

use App\Http\Middleware\RequireBuildToken;
use App\Modules\Forms\FormGuard;
use App\Support\Cms\CmsModel;

it('reports health without details, sets no cookies, and is not cacheable or indexable', function () {
    $response = $this->getJson('/api/v1/health');

    $response->assertOk()->assertExactJson(['ok' => true]);
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->getCookies())->toBe([]);
});

it('answers unknown paths with 401 without the token (no route mapping), 404 with it', function () {
    config(['site.build_token' => TEST_BUILD_TOKEN]);

    $this->getJson('/api/v1/nothing-here')
        ->assertStatus(401)
        ->assertExactJson(['message' => 'A valid build token is required.', 'code' => 'UNAUTHENTICATED']);
    $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN])->getJson('/api/v1/nothing-here')
        ->assertNotFound()
        ->assertExactJson(['message' => 'Not found.', 'code' => 'NOT_FOUND']);
});

it('refuses every write method: the API is read-only', function (string $method) {
    $this->json($method, '/api/v1/health', ['x' => 1])
        ->assertStatus(405)
        ->assertJson(['code' => 'METHOD_NOT_ALLOWED']);
})->with(['POST', 'PUT', 'PATCH', 'DELETE']);

it('sends no CORS headers: no browser ever calls this API', function () {
    $response = $this->withHeaders(['Origin' => 'https://example.gov.iq'])->getJson('/api/v1/health');
    expect($response->headers->has('Access-Control-Allow-Origin'))->toBeFalse();

    $preflight = $this->call('OPTIONS', '/api/v1/health', server: [
        'HTTP_ORIGIN' => 'https://example.gov.iq',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
    ]);
    expect($preflight->headers->has('Access-Control-Allow-Origin'))->toBeFalse()
        ->and($preflight->headers->has('Access-Control-Allow-Methods'))->toBeFalse();
});

it('never lets a CMS model save or delete', function () {
    $model = new class extends CmsModel
    {
        protected $table = 'tags';
    };

    expect(fn () => $model->forceFill(['id' => 'tag_x'])->save())
        ->toThrow(LogicException::class, 'read-only');
    expect(cms()->table('tags')->count())->toBe(0);

    cms()->table('tags')->insert(['id' => 'tag_y']);
    $existing = $model->newQuery()->find('tag_y');
    expect(fn () => $existing->delete())->toThrow(LogicException::class);
    expect(cms()->table('tags')->count())->toBe(1);
});

it('exposes only GET routes, plus POST on exactly the form paths', function () {
    $routes = collect(app('router')->getRoutes()->getRoutes())
        ->map(fn ($r) => implode('|', $r->methods()).' '.$r->uri());
    $posts = $routes->filter(fn (string $r) => ! str_starts_with($r, 'GET|HEAD '))->values()->all();

    expect($routes->all())->toContain('GET|HEAD api/v1/public/content/{slug}')
        ->and($posts)->toBe(array_map(fn (string $p) => "POST {$p}", FormGuard::PATHS));
});

const TOKEN_ONLY_PATHS = ['public/settings', 'public/menus', 'public/homepage', 'public/content', 'public/content/some-slug',
    'public/announcements', 'public/videos', 'public/people', 'public/committees', 'public/albums', 'public/downloads',
    'public/programme', 'public/faq', 'public/citizen-page', 'public/info-pages', 'public/info-pages/about',
    'public/sitemap.xml', 'public/robots.txt'];

it('requires the build token on every endpoint except health', function (string $path) {
    config(['site.build_token' => TEST_BUILD_TOKEN]);

    $this->getJson("/api/v1/{$path}")
        ->assertStatus(401)
        ->assertExactJson(['message' => 'A valid build token is required.', 'code' => 'UNAUTHENTICATED']);
    $this->withHeaders(['X-Build-Token' => 'wrong'])->getJson("/api/v1/{$path}")->assertStatus(401);

    expect($this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN])->getJson("/api/v1/{$path}")->status())
        ->toBeIn([200, 404]); // 404 = valid request for something that doesn't exist
})->with(TOKEN_ONLY_PATHS);

it('covers every content route with the token check', function () {
    $open = collect(app('router')->getRoutes()->getRoutes())
        ->reject(fn ($r) => in_array(RequireBuildToken::class, $r->gatherMiddleware(), true))
        ->reject(fn ($r) => $r->methods() === ['POST']) // the forms: browser-called, own gates
        ->map(fn ($r) => $r->uri())->values()->all();

    expect($open)->toBe(['api/v1/health', 'api/v1/{fallbackPlaceholder}']);
});

it('fails closed: no token, or one shorter than 32 characters, opens nothing', function (?string $configured) {
    config(['site.build_token' => $configured]);

    $this->withHeaders(['X-Build-Token' => (string) $configured])->getJson('/api/v1/public/settings')->assertStatus(401);
    $this->withHeaders(['X-Build-Token' => ''])->getJson('/api/v1/public/settings')->assertStatus(401);
})->with([
    'not set' => [null],
    'empty' => [''],
    'too short' => ['short-token-123'],
    '31 characters' => [str_repeat('a', 31)],
]);

it('never echoes the token, right or wrong', function () {
    config(['site.build_token' => TEST_BUILD_TOKEN]);

    $wrong = $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN.'x'])->getJson('/api/v1/public/settings');
    $right = $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN])->getJson('/api/v1/public/settings');

    expect($wrong->getContent().json_encode($wrong->headers->all()))->not->toContain(TEST_BUILD_TOKEN)
        ->and($right->getContent().json_encode($right->headers->all()))->not->toContain(TEST_BUILD_TOKEN);
});

it('limits health checks, failed token attempts and unknown paths per IP, all together', function () {
    config(['site.build_token' => TEST_BUILD_TOKEN, 'site.untrusted_per_minute' => 3]);

    $this->getJson('/api/v1/health')->assertOk();
    $this->withHeaders(['X-Build-Token' => 'guess-1'])->getJson('/api/v1/public/content')->assertStatus(401);
    $this->flushHeaders()->getJson('/api/v1/nothing-here')->assertStatus(401);

    $this->getJson('/api/v1/health')->assertStatus(429)->assertJson(['code' => 'RATE_LIMITED']);
    $this->withHeaders(['X-Build-Token' => 'guess-2'])->getJson('/api/v1/public/content')->assertStatus(429);
});

it('never limits the build, even from an IP someone else is flooding', function () {
    config(['site.build_token' => TEST_BUILD_TOKEN, 'site.untrusted_per_minute' => 2]);

    // Someone on the same (shared) IP burns the untrusted limit with guesses…
    foreach (range(1, 5) as $i) {
        $this->withHeaders(['X-Build-Token' => "guess-{$i}"])->getJson('/api/v1/public/settings');
    }
    $this->withHeaders(['X-Build-Token' => 'guess-6'])->getJson('/api/v1/public/settings')->assertStatus(429);

    // …the build still gets everything it asks for.
    foreach (range(1, 20) as $i) {
        $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN])->getJson('/api/v1/public/settings')->assertOk();
    }
});

it('documents exactly the routes that exist in docs/openapi.yaml', function () {
    preg_match_all('#^  (/[^:]*):$#m', (string) file_get_contents(base_path('docs/openapi.yaml')), $m);
    $documented = collect($m[1])->sort()->values()->all();

    $routes = collect(app('router')->getRoutes()->getRoutes())
        ->map(fn ($r) => '/'.preg_replace('#^api/v1/#', '', $r->uri()))
        ->reject(fn ($u) => $u === '/{fallbackPlaceholder}')
        ->flatMap(fn ($u) => $u === '/public/{name}' ? ['/public/albums', '/public/downloads'] : [$u])
        ->sort()->values()->all();

    expect($documented)->toBe($routes);
});
