<?php

declare(strict_types=1);

namespace App\Modules\PublicApi\Support;

use App\Modules\PublicApi\MediaLibrary;

/**
 * Last server-side check before the public site. Nothing from the CMS database or the content
 * files is trusted to be clean (a CMS bug, a hand-edited row or an import could put anything there),
 * so every rich-text body and every link/URL is re-checked here, more strictly than the CMS does.
 *
 * - Tiptap: only allowlisted nodes, marks and attributes survive; everything else is dropped
 *   (unknown nodes with their content, unknown attributes silently). Depth and size are capped.
 * - Links: https://, mailto:, or a site path "/…" that is not "//…" or "/\…" (protocol-relative
 *   tricks). Plain http:// is dropped: the site is https only.
 * - Image sources: a site path, or a file on the CMS's public media host under its public/ prefix
 *   (mediaUrl). Any other https:// picture, including the CMS's logged-in download path for private
 *   files, is dropped.
 * Plain strings are always plain text; the site must render them as text, never as HTML.
 */
final class Safe
{
    private const NODES = ['doc', 'paragraph', 'text', 'heading', 'bulletList', 'orderedList', 'listItem', 'blockquote',
        'horizontalRule', 'hardBreak', 'table', 'tableRow', 'tableHeader', 'tableCell', 'image'];

    private const MARKS = ['bold', 'italic', 'underline', 'link'];

    private const ALIGNS = ['left', 'center', 'right', 'justify'];

    private const MAX_DEPTH = 24;

    private const MAX_NODES = 20000;

    /**
     * A site path ("/news/x"), never "//host" or "/\host". No spaces of any kind (\p{Z}), no control
     * characters, no backslash, no markup quotes; valid UTF-8 (/u) and nothing after a final newline (\z).
     */
    private const SITE_PATH = '#^/(?![/\\\\])[^\s\p{Z}\p{Cc}\p{Cf}<>"\'`\\\\]*\z#u';

    /** https://host[:port][path…], same character rules as SITE_PATH; the port is checked in https(). */
    private const HTTPS = '#^https://[a-z0-9.-]+(?::\d{1,5})?(?:[/?\#][^\s\p{Z}\p{Cc}\p{Cf}<>"\'`\\\\]*)?\z#iu';

    /** YouTube is refused everywhere (decision C22): links, pictures, menus, redirects, videos. */
    private const BLOCKED_HOSTS = '/(^|\.)(youtube\.com|youtu\.be|youtube-nocookie\.com|youtubekids\.com|ytimg\.com|googlevideo\.com)$/i';

    /** True for YouTube, and (fail closed) for any URL whose host can't be read. */
    public static function blockedHost(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return true;
        }

        return preg_match(self::BLOCKED_HOSTS, rtrim(strtolower($host), '.')) === 1;
    }

    /**
     * An https URL that passes HTTPS, has a valid port (1-65535) if any, and isn't blocked; the scheme
     * is lowercased ("HTTPS://x" → "https://x") so every later check sees one spelling. Else null.
     */
    private static function https(string $value): ?string
    {
        if (preg_match(self::HTTPS, $value) !== 1) {
            return null;
        }
        $value = 'https://'.substr($value, 8);
        // ASCII host only, checked byte by byte: under /iu, [a-z] also matches the Kelvin sign (U+212A)
        // and the long s (U+017F), which browsers turn into "k" and "s" (www.youtubekids.com).
        $host = parse_url($value, PHP_URL_HOST);
        if (! is_string($host) || preg_match('/^[A-Za-z0-9.-]+\z/', $host) !== 1) {
            return null;
        }
        $port = parse_url($value, PHP_URL_PORT);
        if (preg_match('#^https://[^/?\#]*:\d#', $value) && (! is_int($port) || $port < 1 || $port > 65535)) {
            return null;
        }

        return self::blockedHost($value) ? null : $value;
    }

    /** Characters HTML or a parser may read as space or a line end while a regex doesn't (and BOM / zero-width). */
    public const INVISIBLE = ["\u{00A0}", "\u{000B}", "\u{000C}", "\u{FEFF}", "\u{2028}", "\u{2029}", "\u{0085}", "\u{200B}"];

    /** A public slug: lowercase letters, digits and single inner hyphens, 1–100 characters. */
    public const SLUG = '/^(?=[a-z0-9-]{1,100}\z)[a-z0-9]+(?:-[a-z0-9]+)*\z/';

    public static function slug(mixed $value): ?string
    {
        return is_string($value) && preg_match(self::SLUG, $value) === 1 ? $value : null;
    }

    /**
     * A category or tag slug as the CMS makes it (SlugHelper::slugify: lowercase Unicode letters and
     * digits joined by single hyphens, at most 80 characters, e.g. "أخبار-محلية"). The same safety as
     * SLUG (no "/", ".", "%", spaces, controls or markup), but Arabic, Kurdish and Syriac stay valid.
     */
    public const TAXONOMY_SLUG = '/^(?=.{1,80}\z)[\p{Ll}\p{Lo}\p{Lm}\p{Mn}\p{Mc}\p{Nd}]+(?:-[\p{Ll}\p{Lo}\p{Lm}\p{Mn}\p{Mc}\p{Nd}]+)*\z/u';

    /**
     * Each language's slug if it is valid (TAXONOMY_SLUG), else null for that language.
     *
     * @param  array<string, mixed>  $slugs
     * @return array<string, ?string>
     */
    public static function taxonomySlugs(array $slugs): array
    {
        return array_map(static fn (mixed $s): ?string => is_string($s) && preg_match(self::TAXONOMY_SLUG, $s) === 1 ? $s : null, $slugs);
    }

    /** $value without the INVISIBLE characters (for attribute values and URLs). */
    public static function visible(string $value): string
    {
        return str_replace(self::INVISIBLE, '', $value);
    }

    public static function href(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim(self::visible($value));
        if (preg_match(self::SITE_PATH, $value)) {
            return $value;
        }
        if (stripos($value, 'https://') === 0) {
            return self::https($value);
        }

        return preg_match('#^mailto:[^\s\p{Z}\p{Cc}<>"\'`:/\\\\]+@[^\s\p{Z}\p{Cc}<>"\'`/\\\\]+\z#iu', $value) ? $value : null;
    }

    public static function src(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim(self::visible($value));

        if (preg_match(self::SITE_PATH, $value)) {
            return $value;
        }

        return self::https($value);
    }

    /**
     * A picture or file address the public site may show: https, on the CMS's public media host
     * (SITE_MEDIA_BASE_URL, the CMS's AWS_URL) and under its public/ prefix. Anything else is null:
     * other hosts, the CMS's logged-in download path (/api/v1/media/{id}/download, used for private
     * and restricted files), private/… keys, a "download" or "private" segment, dot segments,
     * double encoding, a query or a fragment. Null for everything while SITE_MEDIA_BASE_URL is unset.
     */
    public static function mediaUrl(mixed $value): ?string
    {
        $url = self::httpsUrl($value);
        $base = MediaLibrary::baseUrl();
        if ($url === null || $base === null || str_contains($url, '?') || str_contains($url, '#')) {
            return null;
        }
        $u = parse_url($url);
        $b = parse_url($base);
        if (! is_array($u) || ! is_array($b)
            || strcasecmp((string) ($u['host'] ?? ''), (string) ($b['host'] ?? '')) !== 0
            || ($u['port'] ?? 443) !== ($b['port'] ?? 443)) {
            return null;
        }
        $prefix = ($b['path'] ?? '').'/public/';
        $path = (string) ($u['path'] ?? '');
        if (! str_starts_with($path, $prefix)) {
            return null;
        }
        $key = rawurldecode(substr($path, strlen($prefix)));
        if ($key === '' || str_contains($key, '%') || str_contains($key, '\\') || preg_match('/[\x00-\x1f\x7f]/', $key) === 1) {
            return null;
        }
        foreach (explode('/', $key) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || in_array(strtolower($segment), ['private', 'download'], true)) {
                return null;
            }
        }

        return $url;
    }

    /** https:// only (external links in settings, people websites), never YouTube. */
    public static function httpsUrl(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        return self::https(trim(self::visible($value)));
    }

    /** A placeholder/key name such as an ArtKind ("podium"), never a URL or markup. */
    public static function name(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[a-z][a-z0-9_-]{0,63}\z/i', $value) ? $value : null;
    }

    /** @return array{type: string, content: list<array>} */
    public static function doc(mixed $doc): array
    {
        $empty = ['type' => 'doc', 'content' => [['type' => 'paragraph']]];
        if (! is_array($doc) || ($doc['type'] ?? 'doc') !== 'doc' || ! is_array($doc['content'] ?? null)) {
            return $empty;
        }

        $budget = self::MAX_NODES;
        $content = self::children($doc['content'], 1, $budget);

        return ['type' => 'doc', 'content' => $content !== [] ? $content : $empty['content']];
    }

    private static function children(array $nodes, int $depth, int &$budget): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if ($budget <= 0) {
                break;
            }
            $clean = is_array($node) ? self::node($node, $depth, $budget) : null;
            if ($clean !== null) {
                $out[] = $clean;
            }
        }

        return $out;
    }

    private static function node(array $node, int $depth, int &$budget): ?array
    {
        $type = $node['type'] ?? null;
        if (! is_string($type) || ! in_array($type, self::NODES, true) || $type === 'doc' || $depth > self::MAX_DEPTH) {
            return null;
        }
        $budget--;
        $out = ['type' => $type];
        $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];

        if ($type === 'text') {
            if (! is_string($node['text'] ?? null) || $node['text'] === '') {
                return null;
            }
            $out['text'] = $node['text'];
            $marks = self::marks($node['marks'] ?? []);
            if ($marks !== []) {
                $out['marks'] = $marks;
            }

            return $out;
        }

        $clean = [];
        if ($type === 'heading') {
            $clean['level'] = ($attrs['level'] ?? 2) === 3 ? 3 : 2;
        }
        if (in_array($type, ['paragraph', 'heading'], true) && in_array($attrs['textAlign'] ?? null, self::ALIGNS, true)) {
            $clean['textAlign'] = $attrs['textAlign'];
        }
        if ($type === 'image') {
            $src = self::src($attrs['src'] ?? null);
            if ($src !== null && ! str_starts_with($src, '/')) {
                $src = self::mediaUrl($src); // https pictures: the public media host only
            }
            if ($src === null) {
                return null;
            }
            $clean['src'] = $src;
            $clean['alt'] = is_string($attrs['alt'] ?? null) ? $attrs['alt'] : '';
        }
        if ($clean !== []) {
            $out['attrs'] = $clean;
        }

        if (! in_array($type, ['image', 'horizontalRule', 'hardBreak'], true) && is_array($node['content'] ?? null)) {
            $out['content'] = self::children($node['content'], $depth + 1, $budget);
        }

        return $out;
    }

    /** Marks read per text node, at most (the editor never puts more than a few on one). */
    private const MAX_MARKS_SCANNED = 32;

    /**
     * At most one mark of each type per text node, as the editor's schema allows: repeated marks
     * would make rendering quadratic (each one wraps the whole text again).
     */
    private static function marks(mixed $marks): array
    {
        $out = [];
        foreach (array_slice(is_array($marks) ? $marks : [], 0, self::MAX_MARKS_SCANNED) as $mark) {
            $type = is_array($mark) ? ($mark['type'] ?? null) : null;
            if (! is_string($type) || ! in_array($type, self::MARKS, true) || isset($out[$type])) {
                continue;
            }
            if ($type !== 'link') {
                $out[$type] = ['type' => $type];

                continue;
            }
            $href = self::href($mark['attrs']['href'] ?? null);
            if ($href !== null) {
                $out['link'] = ['type' => 'link', 'attrs' => ['href' => $href]];
            }
        }

        return array_values($out);
    }
}
