<?php

declare(strict_types=1);

namespace App\Modules\PublicApi;

use App\Modules\PublicApi\Support\Text;

/**
 * Content records → the API shapes (docs/backend.md §3.1/§3.2), following the CMS contract's
 * ContentItem, filtered to what is public: no status, author, workflow, comments or drafts.
 */
final class ContentPresenter
{
    /**
     * @param  array<string, mixed>  $videos  playable videos by media id (VideoRepository)
     * @return array<string, mixed>
     */
    public static function summary(array $r, array $videos): array
    {
        return [
            'id' => $r['id'],
            'slug' => $r['slug'],
            'type' => $r['type'],
            'section' => $r['section'],
            'publishAt' => $r['date'],
            'updated' => $r['updated'],
            'categoryId' => $r['categoryId'],
            'tags' => $r['tags'],
            'noindex' => $r['noindex'],
            'art' => $r['art'],
            'cover' => $r['image'],
            // The album after the cover (CMS C100), in order; [] until the CMS stores albums and the media view exists.
            'photos' => $r['photos'],
            'texts' => self::texts($r, false),
            // The languages the item is available in (Arabic always): the site shows it only in these.
            'languages' => $r['languages'],
            'fields' => (object) $r['fields'],
            'files' => $r['files'],
            'video' => $r['videoId'] !== null ? ($videos[$r['videoId']] ?? null) : null,
            'people' => array_map(static fn (array $p): array => ['personId' => $p['id'], 'role' => $p['role']], $r['people']),
        ];
    }

    /** @return array<string, mixed> */
    public static function full(array $r, ?array $video): array
    {
        return [
            ...self::summary($r, $video !== null ? [$r['videoId'] => $video] : []),
            'texts' => self::texts($r, true),
        ];
    }

    /**
     * { ar: Texts, en: Texts|null, ku: …, syr: … }: a language is null when it isn't public.
     *
     * @return array<string, array<string, mixed>|null>
     */
    public static function texts(array $r, bool $withBody): array
    {
        $out = [];
        foreach (Text::LANGS as $lang) {
            $t = $r['texts'][$lang] ?? null;
            if ($t === null) {
                $out[$lang] = null;

                continue;
            }
            $slug = is_string($t['seoSlug'] ?? null) && mb_strlen($t['seoSlug']) <= 120
                && preg_match('/^[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*$/u', $t['seoSlug']) ? $t['seoSlug'] : null;
            $out[$lang] = [
                'title' => trim((string) $t['title']),
                'summary' => trim((string) $t['summary']),
                'seo' => ['slug' => $slug, 'title' => trim((string) $t['seoTitle']), 'description' => trim((string) $t['seoDescription'])],
            ] + ($withBody ? ['body' => $t['body']] : []);
        }

        return $out;
    }
}
