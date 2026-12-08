<?php

declare(strict_types=1);

namespace App\Modules\PublicApi\Support;

/**
 * WebVTT → cues. The CMS already validated these files on upload (WebVttValidator);
 * this parser follows the same rules and simply skips anything it can't read.
 */
final class Vtt
{
    private const TIME = '/^(?:(\d{1,2}):)?([0-5]\d):([0-5]\d)\.(\d{3})\z/';

    /** At most this many cues per caption file, and only this many bytes read (bounded work per video). */
    public const MAX_CUES = 5000;

    /** A little above the CMS upload cap (cms.media.max_vtt_kb, 200 KB). */
    public const MAX_BYTES = 256 * 1024;

    /** @return list<array{from: float, to: float, text: string}> */
    public static function cues(string $raw): array
    {
        // Cut on a character boundary (a cut Arabic letter would be invalid UTF-8 in the JSON answer).
        $raw = mb_strcut($raw, 0, self::MAX_BYTES, 'UTF-8');
        $raw = str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw;
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $raw));
        if (! preg_match('/^WEBVTT/', $lines[0] ?? '')) {
            return [];
        }

        $cues = [];
        $block = [];
        foreach ([...array_slice($lines, 1), ''] as $line) {
            if (trim($line) !== '') {
                $block[] = $line;

                continue;
            }
            if ($block !== []) {
                $cue = self::cue($block);
                if ($cue !== null) {
                    $cues[] = $cue;
                    if (count($cues) >= self::MAX_CUES) {
                        break;
                    }
                }
                $block = [];
            }
        }

        return $cues;
    }

    private static function cue(array $block): ?array
    {
        if (preg_match('/^(NOTE|STYLE|REGION)\b/', $block[0])) {
            return null;
        }
        $timing = str_contains($block[0], '-->') ? 0 : (str_contains($block[1] ?? '', '-->') ? 1 : null);
        if ($timing === null) {
            return null;
        }

        [$left, $right] = explode('-->', $block[$timing], 2);
        $from = self::time($left);
        $to = self::time(preg_split('/\s+/', trim($right))[0] ?? '');
        $text = self::plain(implode("\n", array_slice($block, $timing + 1)));

        if ($from === null || $to === null || $to <= $from || $text === '') {
            return null;
        }

        return ['from' => $from, 'to' => $to, 'text' => $text];
    }

    /**
     * Cue text as plain text only: tags removed, entities decoded (then tags removed again, so an
     * encoded "&lt;b&gt;" can't come back as a tag), control characters and invalid UTF-8 dropped.
     * Control characters go BEFORE each strip_tags (removing them afterwards could join "<", TAB,
     * "img" back into a tag), and any "<" or ">" still left at the end is removed: cue text never
     * carries markup.
     */
    public static function plain(string $text): string
    {
        $text = self::controls(mb_scrub($text, 'UTF-8'));
        $text = self::controls(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = strip_tags($text);

        return trim(str_replace(['<', '>'], '', $text));
    }

    private static function controls(string $text): string
    {
        return (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F\x{200E}\x{200F}]/u', '', $text);
    }

    private static function time(string $value): ?float
    {
        if (! preg_match(self::TIME, trim($value), $m)) {
            return null;
        }

        return ((int) ($m[1] ?: 0)) * 3600 + ((int) $m[2]) * 60 + (int) $m[3] + ((int) $m[4]) / 1000;
    }
}
