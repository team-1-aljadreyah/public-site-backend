<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Tests\Support\CmsSchema;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature', 'Integration');

/*
| Helpers that write sample rows straight into the in-memory CMS tables.
| Tests only: the app itself never writes to the CMS database.
| Sample content only, never real government or citizen data.
*/

/** Sample build token for tests only (48 chars). */
const TEST_BUILD_TOKEN = 'b6f1c0e2a9d84f7e9c3b5a1d2e4f6a8b0c2d4e6f8a1b3c5d';

const EMPTY_DOC = '{"type":"doc","content":[{"type":"paragraph"}]}';

/** True when the suite runs against the original CMS schema (CMS_TEST_SCHEMA=v1). */
function cmsV1(): bool
{
    return CmsSchema::version() === 'v1';
}

/** True below the live CMS schema (v1 or v2): the C100/C101 columns and the media view are missing. */
function cmsBelowV3(): bool
{
    return CmsSchema::version() !== 'v3';
}

function cms(): Connection
{
    return DB::connection('cms');
}

function ts(CarbonInterface $at): string
{
    return $at->copy()->utc()->format('Y-m-d H:i:s');
}

/**
 * @param  array<string, mixed>  $overrides
 */
function cmsContent(string $id, CarbonInterface $now, array $overrides = []): void
{
    if (! cms()->table('categories')->where('id', 'cat_news')->exists()) {
        cms()->table('categories')->insert(['id' => 'cat_news', 'sort_order' => 0, 'active' => true]);
    }

    cms()->table('content_items')->insert(array_merge([
        'id' => $id,
        'type' => 'news',
        'status' => 'published',
        'category_id' => 'cat_news',
        'publish_at' => ts($now->copy()->subDay()),
        'expire_at' => null,
        'created_at' => ts($now->copy()->subDays(2)),
        'updated_at' => ts($now->copy()->subDay()),
    ], $overrides));

    cms()->table('content_translations')->insert([
        'content_id' => $id,
        'content_type' => $overrides['type'] ?? 'news',
        'lang' => 'ar',
        'status' => $overrides['status'] ?? 'published',
        'title' => 'خبر تجريبي',
        'summary' => '',
        'body_json' => EMPTY_DOC,
        'updated_at' => ts($now->copy()->subDay()),
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function cmsTranslation(string $contentId, string $lang, CarbonInterface $now, array $overrides = []): void
{
    cms()->table('content_translations')->insert(array_merge([
        'content_id' => $contentId,
        'content_type' => 'news',
        'lang' => $lang,
        'status' => 'approved',
        'title' => 'Sample item',
        'summary' => '',
        'body_json' => EMPTY_DOC,
        'published_at' => ts($now->copy()->subHour()),
        'updated_at' => ts($now->copy()->subHour()),
    ], $overrides));
}

/** One PDF stream object with a correct /Length (unless $dict sets its own). */
function pdfStream(int $n, string $dict, string $data, string $eol = "\n", string $before = "\n"): string
{
    $length = str_contains($dict, '/Length') ? '' : '/Length '.strlen($data).' ';

    return "{$n} 0 obj << {$length}{$dict} >>\nstream{$eol}{$data}{$before}endstream endobj";
}
