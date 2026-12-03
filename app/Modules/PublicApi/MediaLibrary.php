<?php

declare(strict_types=1);

namespace App\Modules\PublicApi;

use App\Modules\Cms\CmsFeatures;
use App\Modules\Cms\CmsTables;
use App\Modules\Cms\PublicVisibility as V;
use App\Modules\PublicApi\Support\Safe;

/**
 * Media library ids (`m_…`) → public URLs, through the public_site_media view only (public, non-video
 * files; never a private file's location). The URL is SITE_MEDIA_BASE_URL (the CMS's public storage
 * address, its AWS_URL) + the storage key. Off (everything null) until both exist.
 * Memoised per request; prefetch() loads many ids in one query.
 */
final class MediaLibrary
{
    /** @var array<string, object|null> */
    private array $rows = [];

    public function __construct(private readonly CmsFeatures $features) {}

    /** The validated public base URL (https, plain host, no trailing slash), or null. */
    public static function baseUrl(): ?string
    {
        $url = Safe::httpsUrl(rtrim(trim((string) config('site.media_base_url', '')), '/'));

        return $url !== null && ! str_contains($url, '?') && ! str_contains($url, '#') ? $url : null;
    }

    /** @param  list<mixed>  $ids */
    public function prefetch(array $ids): void
    {
        $ids = array_values(array_unique(array_filter($ids, fn ($id): bool => is_string($id) && self::isId($id) && ! array_key_exists($id, $this->rows))));
        if ($ids === [] || ! $this->features->mediaLibrary()) {
            return;
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($chunk as $id) {
                $this->rows[$id] = null;
            }
            foreach (V::db()->table(CmsTables::MEDIA_VIEW)->whereIn('id', $chunk)->get(['id', 'kind', 'storage_key', 'width', 'height', 'name', 'size']) as $row) {
                $this->rows[$row->id] = $row;
            }
        }
    }

    /** @return array{src: string, width: ?int, height: ?int}|null an image of the library */
    public function image(mixed $id): ?array
    {
        $row = $this->row($id);
        if ($row === null || $row->kind !== 'image' || ($src = $this->url($row->storage_key)) === null) {
            return null;
        }

        return ['src' => $src, 'width' => self::pixels($row->width), 'height' => self::pixels($row->height)];
    }

    /** @return array{name: string, kind: string, size: ?string, url: string}|null a downloadable file (image or document) */
    public function file(mixed $id): ?array
    {
        $row = $this->row($id);
        if ($row === null || ($url = $this->url($row->storage_key)) === null) {
            return null;
        }

        return [
            'name' => mb_substr(basename((string) $row->name), 0, 255),
            'kind' => Safe::name($row->kind) ?? 'file',
            'size' => is_string($row->size) ? mb_substr($row->size, 0, 32) : null,
            'url' => $url,
        ];
    }

    public static function isId(string $value): bool
    {
        return preg_match('/^m_[a-z0-9]{1,60}$/', $value) === 1;
    }

    private function row(mixed $id): ?object
    {
        if (! is_string($id) || ! self::isId($id)) {
            return null;
        }
        $this->prefetch([$id]);

        return $this->rows[$id] ?? null;
    }

    /** base + key, each key segment URL-encoded; refuses odd keys (.., //, backslashes, control characters). */
    private function url(mixed $key): ?string
    {
        $base = self::baseUrl();
        if ($base === null || ! is_string($key) || ! preg_match('#^public/[A-Za-z0-9._\-/]{1,400}$#', $key)
            || str_contains($key, '..') || str_contains($key, '//')) {
            return null;
        }

        return $base.'/'.implode('/', array_map('rawurlencode', explode('/', $key)));
    }

    private static function pixels(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 && (int) $value <= 20000 ? (int) $value : null;
    }
}
