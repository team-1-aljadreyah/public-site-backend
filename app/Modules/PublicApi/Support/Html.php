<?php

declare(strict_types=1);

namespace App\Modules\PublicApi\Support;

/**
 * Tiptap body → clean HTML for the site (docs/backend.md §2.1). The document is first cleaned by
 * Safe::doc (node/mark allowlist, depth and size caps); this class then writes the HTML itself:
 * every text and attribute is escaped, nothing from the CMS is copied through as markup.
 *
 * Tags:       p h2 h3 ul ol li blockquote hr br table tbody tr th td strong em u a img
 * Attributes: a[href, rel]  img[src, alt, loading, decoding]  p/h2/h3[class="align-left|center|right|justify"]
 * Links:      https:// or a site path ("/news/x"); never javascript:, data:, mailto:, //host or YouTube.
 * Pictures:   https:// only, never YouTube.
 * No style, no event handlers, no id/class from the CMS, no iframe/script/object/form/svg.
 *
 * Inside tags every attribute is written as name="value": always double-quoted, the value escaped
 * (& < > " ' as entities), and without the characters a browser or the site's own check could read
 * as a space (U+00A0, U+000B, U+000C, U+FEFF, U+2028, U+2029, U+0085, U+200B; Safe::INVISIBLE). So a
 * value can never close its quote or its tag, and a strict tag check on the site always agrees.
 */
final class Html
{
    public const TAGS = ['p', 'h2', 'h3', 'ul', 'ol', 'li', 'blockquote', 'hr', 'br', 'table', 'tbody', 'tr', 'th', 'td', 'strong', 'em', 'u', 'a', 'img'];

    /** @var array<string, list<string>> tag => allowed attributes */
    public const ATTRIBUTES = [
        'a' => ['href', 'rel'],
        'img' => ['src', 'alt', 'loading', 'decoding'],
        'p' => ['class'],
        'h2' => ['class'],
        'h3' => ['class'],
    ];

    private const BLOCK = ['paragraph' => 'p', 'bulletList' => 'ul', 'orderedList' => 'ol', 'listItem' => 'li',
        'blockquote' => 'blockquote', 'table' => 'table', 'tableRow' => 'tr', 'tableHeader' => 'th', 'tableCell' => 'td'];

    private const MARK = ['bold' => 'strong', 'italic' => 'em', 'underline' => 'u'];

    /** Renders any CMS body (raw Tiptap JSON); it is cleaned first. */
    public static function fromDoc(mixed $doc): string
    {
        return self::nodes(Safe::doc($doc)['content']);
    }

    private static function nodes(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            $out .= self::node($node);
        }

        return $out;
    }

    private static function node(array $node): string
    {
        $type = $node['type'];
        $attrs = $node['attrs'] ?? [];
        $inner = static fn (): string => self::nodes($node['content'] ?? []);

        return match ($type) {
            'text' => self::text($node),
            'hardBreak' => '<br>',
            'horizontalRule' => '<hr>',
            'heading' => self::wrap('h'.(($attrs['level'] ?? 2) === 3 ? 3 : 2), $inner(), self::align($attrs)),
            'paragraph' => self::wrap('p', $inner(), self::align($attrs)),
            'image' => self::image($attrs),
            'table' => '<table><tbody>'.$inner().'</tbody></table>',
            default => isset(self::BLOCK[$type]) ? self::wrap(self::BLOCK[$type], $inner()) : '',
        };
    }

    private static function text(array $node): string
    {
        $html = self::e($node['text']);
        $link = null;
        foreach ($node['marks'] ?? [] as $mark) {
            if ($mark['type'] === 'link') {
                $link = $mark['attrs']['href'];
            } elseif (isset(self::MARK[$mark['type']])) {
                $html = self::wrap(self::MARK[$mark['type']], $html);
            }
        }
        $href = self::linkHref($link);
        if ($href === null) {
            return $html;
        }
        // External links never get the opener or the referrer.
        $rel = str_starts_with($href, '/') ? '' : ' rel="noopener noreferrer nofollow"';

        return '<a href="'.self::attr($href).'"'.$rel.'>'.$html.'</a>';
    }

    private static function image(array $attrs): string
    {
        $src = Safe::httpsUrl($attrs['src'] ?? null);

        return $src === null ? '' : '<img src="'.self::attr($src).'" alt="'.self::attr((string) ($attrs['alt'] ?? '')).'" loading="lazy" decoding="async">';
    }

    /** https:// or a site path only (Safe::href also allows mailto:, which bodies don't get). */
    private static function linkHref(mixed $href): ?string
    {
        $href = Safe::href($href);

        return $href !== null && (str_starts_with($href, 'https://') || str_starts_with($href, '/')) ? $href : null;
    }

    private static function align(array $attrs): string
    {
        $a = $attrs['textAlign'] ?? null;

        return in_array($a, ['left', 'center', 'right', 'justify'], true) ? ' class="align-'.$a.'"' : '';
    }

    private static function wrap(string $tag, string $inner, string $attributes = ''): string
    {
        return "<{$tag}{$attributes}>{$inner}</{$tag}>";
    }

    /** An attribute value: invisible/space-like characters out, then escaped (always used inside "…"). */
    private static function attr(string $value): string
    {
        return self::e(Safe::visible($value));
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
