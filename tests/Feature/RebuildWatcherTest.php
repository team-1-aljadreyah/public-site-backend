<?php

declare(strict_types=1);

use App\Modules\Deploy\DeployHook;
use App\Modules\Deploy\DeployState;
use App\Modules\Deploy\RebuildWatcher as W;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

const HOOK = 'https://api.cloudflare.com/client/v4/pages/webhooks/deploy_hooks/secret-test-token';

beforeEach(function () {
    Storage::fake('local');
    $this->now = Carbon::parse('2026-12-01 09:00:00', 'UTC');
    $this->tick = fn (int $plusSeconds = 0, bool $force = false) => app(W::class)
        ->tick($this->now->copy()->addSeconds($plusSeconds), $force);
    cmsContent('c_one', $this->now);
});

it('remembers the current state on the first run without rebuilding', function () {
    Http::fake();

    expect(($this->tick)())->toBe(W::INITIALIZED)
        ->and(($this->tick)(60))->toBe(W::IDLE);
    Http::assertNothingSent();
});

it('waits for 60 quiet seconds, then sends one rebuild', function () {
    config(['site.deploy.hook_url' => HOOK]);
    Http::fake([HOOK => Http::response(['success' => true])]);
    ($this->tick)();

    // Editor-in-chief edits a published item (the CMS sends no hook for this).
    cms()->table('content_items')->where('id', 'c_one')->update(['updated_at' => ts($this->now)]);

    expect(($this->tick)(5))->toBe(W::WAITING)
        ->and(($this->tick)(64))->toBe(W::WAITING)   // 59 s quiet
        ->and(($this->tick)(65))->toBe(W::SENT)      // 60 s quiet
        ->and(($this->tick)(125))->toBe(W::IDLE);

    Http::assertSentCount(1);
});

it('restarts the wait while edits keep coming, but never waits longer than the maximum', function () {
    config(['site.deploy.hook_url' => HOOK, 'site.deploy.max_wait_seconds' => 300]);
    Http::fake([HOOK => Http::response()]);
    ($this->tick)();

    $statuses = [];
    foreach ([10, 50, 90, 130, 170, 210, 250, 290, 330] as $i => $second) {
        cms()->table('content_items')->where('id', 'c_one')->update(['updated_at' => "2026-12-01 10:00:{$i}0"]);
        ($this->tick)($second);           // the change is seen
        $statuses[] = ($this->tick)($second + 30); // 30 s later: still not quiet
    }

    expect($statuses)->toContain(W::SENT);
    Http::assertSentCount(1);
});

it('never loses a change made while a build was being triggered', function () {
    config(['site.deploy.hook_url' => HOOK]);
    Http::fake([HOOK => Http::response()]);
    ($this->tick)();

    cmsContent('c_two', $this->now);
    ($this->tick)(1);
    expect(($this->tick)(61))->toBe(W::SENT);

    // A second publish right after (the CMS would mark this one "coalesced" and drop it).
    cmsContent('c_three', $this->now);
    expect(($this->tick)(62))->toBe(W::WAITING)
        ->and(($this->tick)(122))->toBe(W::SENT);

    Http::assertSentCount(2);
});

it('rebuilds when time alone changes what is visible', function () {
    config(['site.deploy.hook_url' => HOOK]);
    Http::fake([HOOK => Http::response()]);
    cmsContent('c_ending', $this->now, ['expire_at' => ts($this->now->copy()->addMinutes(5))]);
    ($this->tick)();

    expect(($this->tick)(240))->toBe(W::IDLE)
        ->and(($this->tick)(301))->toBe(W::WAITING)   // expire_at passed, no row changed
        ->and(($this->tick)(361))->toBe(W::SENT);
});

it('notices approved translations dropping back to draft, and people approvals', function () {
    config(['site.deploy.hook_url' => HOOK]);
    Http::fake([HOOK => Http::response()]);
    cmsTranslation('c_one', 'en', $this->now);
    ($this->tick)();

    cms()->table('content_translations')->where('content_id', 'c_one')->where('lang', 'en')->update(['status' => 'draft']);
    expect(($this->tick)(1))->toBe(W::WAITING)
        ->and(($this->tick)(61))->toBe(W::SENT);

    // Draft edits to a person are not public…
    cms()->table('people')->insert(['id' => 'p_1', 'code' => 'P-1', 'kind' => 'minister', 'status' => 'draft']);
    expect(($this->tick)(70))->toBe(W::IDLE);
    // …approval is.
    cms()->table('people')->where('id', 'p_1')->update(['status' => 'approved', 'approved_snapshot_json' => '{"name":{"ar":"اسم"}}']);
    expect(($this->tick)(80))->toBe(W::WAITING);
});

it('forgets a change that was reverted before the build', function () {
    config(['site.deploy.hook_url' => HOOK]);
    Http::fake([HOOK => Http::response()]);
    ($this->tick)();

    cms()->table('content_items')->where('id', 'c_one')->update(['status' => 'withdrawn']);
    expect(($this->tick)(1))->toBe(W::WAITING);
    cms()->table('content_items')->where('id', 'c_one')->update(['status' => 'published']);
    expect(($this->tick)(20))->toBe(W::IDLE)
        ->and(($this->tick)(200))->toBe(W::IDLE);

    Http::assertNothingSent();
});

it('keeps the change pending while the hook is not configured', function () {
    ($this->tick)();
    cmsContent('c_two', $this->now);
    ($this->tick)(1);

    expect(($this->tick)(61))->toBe(W::UNCONFIGURED)
        ->and(DeployState::load()->pending)->not->toBeNull();
});

it('backs off after a failed hook call and never logs the hook URL', function () {
    config(['site.deploy.hook_url' => HOOK]);
    Http::fake([HOOK => Http::sequence()->push('nope', 500)->push('ok', 200)]);
    Log::spy();
    ($this->tick)();
    cmsContent('c_two', $this->now);
    ($this->tick)(1);

    expect(($this->tick)(61))->toBe(W::FAILED)
        ->and(($this->tick)(62))->toBe(W::BACKOFF);

    $state = DeployState::load();
    expect($state->attempts)->toBe(1)
        ->and($state->lastError)->toBe('Deploy hook answered HTTP 500.')
        ->and(json_encode($state))->not->toContain('secret-test-token');

    Log::shouldHaveReceived('warning')->withArgs(
        fn (string $message, array $context) => ! str_contains($message.json_encode($context), 'secret-test-token')
    );

    // Retried once the 2-minute backoff is over.
    expect(($this->tick)(61 + 119))->toBe(W::BACKOFF)
        ->and(($this->tick)(61 + 120))->toBe(W::SENT);
});

it('can be forced from the command line', function () {
    config(['site.deploy.hook_url' => HOOK]);
    Http::fake([HOOK => Http::response()]);

    $this->artisan('site:watch-changes', ['--force' => true])
        ->expectsOutput('Rebuild watcher: sent')
        ->assertSuccessful();
    Http::assertSentCount(1);
});

// Sample ids only; never a real hook.
const FAKE_HOOK_ID = '00000000-1111-2222-3333-444444444444';

it('calls only a real Cloudflare Pages deploy hook; a placeholder or another host is never called', function (string $url) {
    config(['site.deploy.hook_url' => $url]);
    Http::fake();

    $this->artisan('site:watch-changes')->assertSuccessful();
    cmsContent('c_new', $this->now);
    $this->artisan('site:watch-changes', ['--force' => true])
        ->expectsOutputToContain('is not a Cloudflare Pages deploy hook URL')
        ->doesntExpectOutputToContain($url)
        ->assertSuccessful();

    Http::assertNothingSent();
})->with([
    'placeholder' => '<PUT_CLOUDFLARE_PAGES_DEPLOY_HOOK_HERE>',
    'http' => 'http://api.cloudflare.com/client/v4/pages/webhooks/deploy_hooks/'.FAKE_HOOK_ID,
    'other host' => 'https://api.cloudflare.com.evil.example/client/v4/pages/webhooks/deploy_hooks/'.FAKE_HOOK_ID,
    'other path' => 'https://api.cloudflare.com/client/v4/accounts/x/pages/projects/y/deployments',
    'query added' => 'https://api.cloudflare.com/client/v4/pages/webhooks/deploy_hooks/'.FAKE_HOOK_ID.'?x=1',
]);

it('accepts the deploy hook URL in the form Cloudflare gives it', function () {
    expect(DeployHook::valid('https://api.cloudflare.com/client/v4/pages/webhooks/deploy_hooks/'.FAKE_HOOK_ID))->toBeTrue();
});
