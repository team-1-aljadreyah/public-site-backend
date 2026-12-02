<?php

declare(strict_types=1);

namespace App\Modules\ContentFiles;

use App\Modules\PublicApi\CmsExtrasRepository;
use App\Modules\PublicApi\Support\Safe;
use App\Support\Exceptions\ApiException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use JsonException;

/**
 * Content the CMS doesn't manage lives as JSON files in the repo (content/).
 * Changing them = a pull request, reviewed like code. See docs/content-files.md.
 *
 * Shapes follow the public site's current types (project-minsiter- src/features/*\/data.ts)
 * and will be adjusted to the agreed contract (site repo docs/backend.md).
 */
final class ContentFiles
{
    /** Localized text: Arabic required, other languages optional (null = not translated). */
    private const L = ['ar' => 'required|string', 'en' => 'nullable|string', 'ku' => 'nullable|string', 'syr' => 'nullable|string'];

    private const SLUG = 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    public function path(string $relative = ''): string
    {
        $base = rtrim((string) config('site.content_path'), '/');

        return $relative === '' ? $base : $base.'/'.ltrim($relative, '/');
    }

    /** Every JSON file under content/, relative paths, sorted. */
    public function all(): array
    {
        if (! File::isDirectory($this->path())) {
            return [];
        }

        $files = [];
        foreach (File::allFiles($this->path()) as $file) {
            if (strtolower($file->getExtension()) === 'json') {
                $files[] = str_replace('\\', '/', $file->getRelativePathname());
            }
        }
        sort($files);

        return $files;
    }

    /** Files bigger than this are refused (a content file is a few KB). */
    public const MAX_BYTES = 2 * 1024 * 1024;

    /**
     * Read one file for serving. It is validated again here, so a file that slipped past
     * site:check-content (no CI, a hand edit on the server) fails the build instead of reaching the site.
     *
     * @return array<mixed>
     */
    public function read(string $relative): array
    {
        $data = $this->decode($relative);
        $problems = $this->problemsFor($relative, $data);
        if ($problems !== []) {
            Log::error('Content file refused: it does not pass its checks.', ['file' => "content/{$relative}", 'problems' => array_slice($problems, 0, 20)]);

            throw new \RuntimeException("content/{$relative} is invalid.");
        }

        return $data;
    }

    /**
     * Decode one file without checking it.
     *
     * @return array<mixed>
     */
    private function decode(string $relative): array
    {
        $full = $this->path($relative);
        if (! File::isFile($full)) {
            throw ApiException::notFound('Content file');
        }
        if (File::size($full) > self::MAX_BYTES) {
            throw new \RuntimeException("content/{$relative}: larger than ".(self::MAX_BYTES / 1024 / 1024).' MB.');
        }

        try {
            $data = json_decode(File::get($full), true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new \RuntimeException("content/{$relative}: invalid JSON ({$e->getMessage()})", previous: $e);
        }

        return is_array($data) ? $data : [];
    }

    /** sha1 of every file's bytes, so the rebuild watcher notices edits. */
    public function fingerprint(): array
    {
        $out = [];
        foreach ($this->all() as $relative) {
            $out[$relative] = sha1_file($this->path($relative)) ?: '';
        }

        return $out;
    }

    /**
     * Check every known file against its rules.
     *
     * @return list<string> problems, empty when everything is fine
     */
    public function problems(): array
    {
        $problems = [];
        $rules = $this->rules();

        foreach ($this->all() as $relative) {
            try {
                $data = $this->decode($relative);
            } catch (\RuntimeException $e) {
                $problems[] = $e->getMessage();

                continue;
            }
            array_push($problems, ...$this->problemsFor($relative, $data));
        }

        foreach (array_keys($rules) as $expected) {
            if ($expected !== 'pages/*' && ! in_array($expected, $this->all(), true)) {
                $problems[] = "content/{$expected}: missing file.";
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private function problemsFor(string $relative, array $data): array
    {
        $rules = $this->rules();
        $key = preg_match('#^pages/[a-z0-9]+(?:-[a-z0-9]+)*\.json$#', $relative) ? 'pages/*' : $relative;
        if (! isset($rules[$key])) {
            return ["content/{$relative}: unknown file (add rules in ContentFiles::rules())."];
        }

        $problems = [];
        if ($key === 'pages/*' && preg_match('#^pages/(.+)\.json$#', $relative, $m) && (array_key_exists($m[1], CmsExtrasRepository::INFO_PAGES) || $m[1] === 'biography')) {
            $problems[] = "content/{$relative}: the CMS manages this page; remove the file.";
        }
        foreach (Validator::make($data, $rules[$key])->errors()->all() as $message) {
            $problems[] = "content/{$relative}: {$message}";
        }
        foreach ($this->duplicateIds($relative, $data) as $dup) {
            $problems[] = "content/{$relative}: duplicate id or slug \"{$dup}\".";
        }

        return $problems;
    }

    /** @return array<string, array<string, mixed>> */
    private function rules(): array
    {
        $l = static function (string $prefix, bool $required = true): array {
            $out = [$prefix => ($required ? 'required' : 'nullable').'|array'];
            foreach (self::L as $lang => $rule) {
                $out["{$prefix}.{$lang}"] = $required ? $rule : str_replace('required', 'required_with:'.$prefix, $rule);
            }

            return $out;
        };
        // Same strict checks as the API's output (App\Modules\PublicApi\Support\Safe).
        $https = static function (string $attribute, mixed $value, \Closure $fail): void {
            if ($value !== null && Safe::httpsUrl($value) !== $value) {
                $fail("The {$attribute} must be a plain https:// URL.");
            }
        };
        $doc = static function (string $attribute, mixed $value, \Closure $fail): void {
            if ($value !== null && (! is_array($value) || ($value['type'] ?? null) !== 'doc' || ! is_array($value['content'] ?? null))) {
                $fail("The {$attribute} must be a Tiptap document ({\"type\":\"doc\",\"content\":[…]}).");
            }
        };

        return [
            // Only what the CMS doesn't have. Settings, SEO, redirects and social accounts come from the CMS.
            'settings.json' => [
                'staffEmailUrl' => ['nullable', 'string', $https],
                // The person whose approved CMS record is the biography page (their CMS code, e.g. P-AB12CD).
                'biographyPersonCode' => ['nullable', 'string', 'regex:/^P-[A-Z0-9]{1,20}$/'],
            ],
            'albums.json' => [
                'albums' => 'present|array',
                'albums.*.slug' => ['required', 'string', self::SLUG],
                ...$l('albums.*.title'),
                'albums.*.date' => 'required|date_format:Y-m-d',
                'albums.*.photos' => 'present|array',
                'albums.*.photos.*.src' => ['required', 'string', $https],
                'albums.*.photos.*.width' => 'required|integer|min:1',
                'albums.*.photos.*.height' => 'required|integer|min:1',
                ...$l('albums.*.photos.*.alt'),
                ...$l('albums.*.photos.*.caption', false),
                ...$l('albums.*.photos.*.credit', false),
            ],
            'downloads.json' => [
                'categories' => 'present|array',
                'categories.*.key' => ['required', 'string', self::SLUG],
                ...$l('categories.*.label'),
                'topics' => 'present|array',
                'topics.*.key' => ['required', 'string', self::SLUG],
                ...$l('topics.*.label'),
                'files' => 'present|array',
                'files.*.id' => ['required', 'string', self::SLUG],
                ...$l('files.*.title'),
                'files.*.category' => 'required|string',
                'files.*.topic' => 'required|string',
                'files.*.type' => 'required|in:pdf,docx,xlsx',
                'files.*.size' => 'required|string|max:32',
                'files.*.date' => 'required|date_format:Y-m-d',
                'files.*.url' => ['required', 'string', $https],
            ],
            'pages/*' => [
                ...$l('title'),
                'body' => 'required|array',
                'body.ar' => ['required', 'array', $doc],
                'body.en' => ['nullable', 'array', $doc],
                'body.ku' => ['nullable', 'array', $doc],
                'body.syr' => ['nullable', 'array', $doc],
                'items' => 'sometimes|array',
                'items.*.id' => ['required', 'string', self::SLUG],
            ],
        ];
    }

    /** @return list<string> */
    private function duplicateIds(string $relative, array $data): array
    {
        $lists = match (true) {
            $relative === 'albums.json' => [array_column($data['albums'] ?? [], 'slug')],
            $relative === 'downloads.json' => [array_column($data['files'] ?? [], 'id'), array_column($data['categories'] ?? [], 'key'), array_column($data['topics'] ?? [], 'key')],
            str_starts_with($relative, 'pages/') => [array_column($data['items'] ?? [], 'id')],
            default => [],
        };

        $dups = [];
        foreach ($lists as $values) {
            foreach (array_count_values(array_map('strval', $values)) as $value => $count) {
                if ($count > 1) {
                    $dups[] = (string) $value;
                }
            }
        }

        return $dups;
    }
}
