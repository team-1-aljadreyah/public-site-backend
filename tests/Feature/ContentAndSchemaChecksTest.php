<?php

declare(strict_types=1);

use App\Modules\ContentFiles\ContentFiles;
use App\Modules\Deploy\ChangeFingerprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

function tempContent(): string
{
    $dir = storage_path('framework/testing/content-'.uniqid());
    File::copyDirectory(base_path('content'), $dir);
    config(['site.content_path' => $dir]);

    return $dir;
}

afterEach(function () {
    File::deleteDirectories(storage_path('framework/testing'));
});

it('ships content files that pass their own checks', function () {
    $this->artisan('site:check-content')->assertSuccessful();
});

it('reports broken content files with file and field', function () {
    $dir = tempContent();
    File::put("{$dir}/settings.json", json_encode(['staffEmailUrl' => 'javascript:alert(1)']));
    File::put("{$dir}/downloads.json", json_encode(['categories' => [], 'topics' => [], 'files' => [
        ['id' => 'a', 'title' => ['ar' => 'x'], 'category' => 'c', 'topic' => 't', 'type' => 'exe', 'size' => '1 KB', 'date' => '2026-01-01', 'url' => 'https://example.gov.iq/a.pdf'],
        ['id' => 'a', 'title' => ['ar' => 'y'], 'category' => 'c', 'topic' => 't', 'type' => 'pdf', 'size' => '1 KB', 'date' => '2026-01-01', 'url' => 'https://example.gov.iq/b.pdf'],
    ]]));
    File::put("{$dir}/albums.json", '{ not json');
    File::put("{$dir}/redirects.json", '{"redirects":[]}');   // moved to the CMS
    File::put("{$dir}/pages/faq.json", json_encode(['title' => ['ar' => 'x'], 'body' => ['ar' => ['type' => 'doc', 'content' => []]]]));

    $problems = app(ContentFiles::class)->problems();

    expect(implode("\n", $problems))
        ->toContain('content/settings.json: The staffEmailUrl must be a plain https:// URL.')
        ->toContain('content/downloads.json: The selected files.0.type is invalid.')
        ->toContain('content/downloads.json: duplicate id or slug "a".')
        ->toContain('content/albums.json: invalid JSON')
        ->toContain('content/redirects.json: unknown file')
        ->toContain('content/pages/faq.json: the CMS manages this page; remove the file.');
    $this->artisan('site:check-content')->assertFailed();
});

it('changes the rebuild fingerprint when a content file changes', function () {
    $dir = tempContent();
    $now = Carbon::parse('2026-12-01 09:00:00', 'UTC');
    $before = app(ChangeFingerprint::class)->compute($now);

    File::put("{$dir}/settings.json", json_encode(['staffEmailUrl' => 'https://mail.example.gov.iq']));

    expect(app(ChangeFingerprint::class)->compute($now))->not->toBe($before);
});

it('confirms the CMS schema still has every column we read, and names what is missing', function () {
    $this->artisan('site:check-cms-schema')->assertSuccessful();

    cms()->getSchemaBuilder()->table('people', fn ($t) => $t->dropColumn('approved_snapshot_json'));
    cms()->getSchemaBuilder()->drop('media_captions');

    $this->artisan('site:check-cms-schema')
        ->expectsOutputToContain('people.approved_snapshot_json')
        ->expectsOutputToContain('media_captions')
        ->assertFailed();
});

it('prints column-level read-only grants that never touch private CMS tables or columns', function () {
    $this->artisan('site:grants-sql')
        ->expectsOutputToContain('GRANT SELECT (`id`, `code`, `approved_snapshot_json`) ON `cms_government`.`people`')
        ->expectsOutputToContain('GRANT SELECT (`id`, `kind`, `art`, `visibility`, `updated_at`) ON `cms_government`.`media_assets`')
        ->expectsOutputToContain('WITH MAX_USER_CONNECTIONS 5;')
        ->doesntExpectOutputToContain('petitions')
        ->doesntExpectOutputToContain('`users`')
        ->doesntExpectOutputToContain('`tags`')
        ->doesntExpectOutputToContain('`menus`')
        // Storage keys are never granted; only the public-media view reads them, for public files only.
        ->doesntExpectOutputToContain('`object_key`, ')
        ->doesntExpectOutputToContain('`object_key`) ON')
        ->doesntExpectOutputToContain('`email`')
        ->doesntExpectOutputToContain('sms_outbox')
        ->doesntExpectOutputToContain('audit_logs')
        ->doesntExpectOutputToContain('return_note')
        ->doesntExpectOutputToContain('CHANGE_ME')
        ->doesntExpectOutputToContain('INSERT')
        ->doesntExpectOutputToContain('UPDATE')
        ->assertSuccessful();
});

it('generates a different strong password each time, or takes one of at least 16 characters', function () {
    $password = function (array $options = []): string {
        Artisan::call('site:grants-sql', $options);
        preg_match("/IDENTIFIED BY '([^']+)'/", Artisan::output(), $m);

        return $m[1] ?? '';
    };

    $a = $password();
    $b = $password();
    expect(strlen($a))->toBe(32)->and($a)->not->toBe($b);
    expect($password(['--password' => 'a-chosen-password-123']))->toBe('a-chosen-password-123');

    $this->artisan('site:grants-sql', ['--password' => 'short'])->assertFailed();
    $this->artisan('site:grants-sql', ['--user' => "x'; DROP USER root; --"])->assertFailed();
    $this->artisan('site:grants-sql', ['--require-ssl' => true])->expectsOutputToContain(' REQUIRE SSL WITH MAX_USER_CONNECTIONS 5;')->assertSuccessful();
});
