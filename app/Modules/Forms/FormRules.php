<?php

declare(strict_types=1);

namespace App\Modules\Forms;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * Checks of the public forms (docs/forms-design.md §3). Each returns [clean values, errors], where
 * errors is field => code (required, badPhone, badEmail, tooShort, tooLong, invalid, unknown,
 * tooMany, tooBig, badType). All text is plain text: trimmed, control characters removed.
 */
final class FormRules
{
    public const GOVERNORATES = ['baghdad', 'basra', 'nineveh', 'erbil', 'najaf', 'karbala', 'babil', 'anbar', 'diyala', 'kirkuk',
        'salahaddin', 'wasit', 'dhiqar', 'maysan', 'muthanna', 'qadisiyah', 'duhok', 'sulaymaniyah', 'halabja'];

    public const PETITION_KINDS = ['request', 'appeal', 'complaint', 'suggestion'];

    public const CONTACT_SUBJECTS = ['general', 'media', 'suggestion', 'complaint'];

    public const LANGS = ['ar', 'en', 'ku', 'syr'];

    public const MAX_FILES = 5;

    public const MAX_FILE_BYTES = 5 * 1024 * 1024;

    public const MAX_TOTAL_BYTES = 15 * 1024 * 1024;

    /** Real file types (by their bytes) → extension. */
    public const FILE_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** @return array{0: array<string, mixed>, 1: array<string, string>} */
    public static function contact(Request $request): array
    {
        $in = $request->all();
        $errors = self::unknown($in, ['name', 'email', 'phone', 'subject', 'message', 'agree', 'turnstile']);
        $out = [
            'name' => self::name($in['name'] ?? null, $errors),
            'email' => self::email($in['email'] ?? null, $errors),
            'phone' => self::blank($in['phone'] ?? null) ? null : self::phone($in['phone'], $errors),
            'subject' => self::oneOf('subject', $in['subject'] ?? null, self::CONTACT_SUBJECTS, $errors),
            'message' => self::text('message', $in['message'] ?? null, 20, 3000, $errors, true),
        ];
        self::agree($in['agree'] ?? null, $errors);

        return [$out, $errors];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, string>} */
    public static function petition(Request $request): array
    {
        $in = $request->except('files');
        $errors = self::unknown($in, ['name', 'phone', 'governorate', 'kind', 'subject', 'text', 'agree', 'turnstile']);
        $out = [
            'name' => self::name($in['name'] ?? null, $errors),
            'phone' => self::phone($in['phone'] ?? null, $errors),
            'governorate' => self::oneOf('governorate', $in['governorate'] ?? null, self::GOVERNORATES, $errors),
            'kind' => self::oneOf('kind', $in['kind'] ?? null, self::PETITION_KINDS, $errors),
            'subject' => self::text('subject', $in['subject'] ?? null, 5, 200, $errors, false),
            'text' => self::text('text', $in['text'] ?? null, 30, 3000, $errors, true),
        ];
        self::agree($in['agree'] ?? null, $errors);
        $out['files'] = self::files($request, $errors);

        return [$out, $errors];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, string>} */
    public static function subscribe(Request $request): array
    {
        $in = $request->all();
        $errors = self::unknown($in, ['email', 'lang', 'turnstile']);
        $lang = $in['lang'] ?? 'ar';
        if (! is_string($lang) || ! in_array($lang, self::LANGS, true)) {
            $errors['lang'] = 'invalid';
        }

        return [['email' => self::email($in['email'] ?? null, $errors), 'lang' => is_string($lang) ? $lang : 'ar'], $errors];
    }

    /** confirm / unsubscribe: the token from the CMS's e-mail link. */
    public static function token(Request $request): array
    {
        $in = $request->all();
        $errors = self::unknown($in, ['token']);
        $token = $in['token'] ?? null;
        if (self::blank($token)) {
            $errors['token'] = 'required';
        } elseif (! is_string($token) || ! preg_match('/^[A-Za-z0-9_-]{16,256}$/', $token)) {
            $errors['token'] = 'invalid';
        }

        return [['token' => is_string($token) ? $token : ''], $errors];
    }

    /** The Turnstile token (checked with Cloudflare afterwards). */
    public static function turnstile(Request $request, array &$errors): ?string
    {
        $t = $request->input('turnstile');
        if (! is_string($t) || trim($t) === '') {
            $errors['turnstile'] = 'required';

            return null;
        }

        return strlen($t) <= 4096 ? $t : null;
    }

    /** "+964 770 123 4567", "00964…", Arabic digits → "07701234567", or null. */
    public static function normalisePhone(string $value): ?string
    {
        $v = strtr($value, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);
        $v = preg_replace('/[\s\-().]/u', '', $v) ?? '';
        $v = preg_replace('/^(?:\+964|00964)/', '0', $v) ?? '';

        return preg_match('/^07[3-9]\d{8}$/', $v) ? $v : null;
    }

    private static function name(mixed $v, array &$errors): string
    {
        $v = self::clean($v, false);
        match (true) {
            $v === '' => $errors['name'] = 'required',
            mb_strlen($v) < 2 => $errors['name'] = 'tooShort',
            mb_strlen($v) > 100 => $errors['name'] = 'tooLong',
            ! preg_match("/^[\\p{L}\\p{M}][\\p{L}\\p{M} .'\\-]*$/u", $v) => $errors['name'] = 'invalid',
            default => null,
        };

        return $v;
    }

    private static function email(mixed $v, array &$errors): string
    {
        $v = strtolower(self::clean($v, false));
        if ($v === '') {
            $errors['email'] = 'required';
        } elseif (strlen($v) > 191 || ! preg_match('/^[\x21-\x7e]+$/', $v) || filter_var($v, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'badEmail'; // ASCII only: no look-alike (IDN) addresses
        }

        return $v;
    }

    private static function phone(mixed $v, array &$errors): ?string
    {
        if (self::blank($v)) {
            $errors['phone'] = 'required';

            return null;
        }
        $phone = is_string($v) ? self::normalisePhone($v) : null;
        if ($phone === null) {
            $errors['phone'] = 'badPhone';
        }

        return $phone;
    }

    private static function oneOf(string $field, mixed $v, array $allowed, array &$errors): ?string
    {
        if (self::blank($v)) {
            $errors[$field] = 'required';

            return null;
        }
        if (! is_string($v) || ! in_array($v, $allowed, true)) {
            $errors[$field] = 'invalid';

            return null;
        }

        return $v;
    }

    private static function text(string $field, mixed $v, int $min, int $max, array &$errors, bool $multiline): string
    {
        $v = self::clean($v, $multiline);
        match (true) {
            $v === '' => $errors[$field] = 'required',
            mb_strlen($v) < $min => $errors[$field] = 'tooShort',
            mb_strlen($v) > $max => $errors[$field] = 'tooLong',
            default => null,
        };

        return $v;
    }

    private static function agree(mixed $v, array &$errors): void
    {
        if (! in_array($v, [true, 1, '1', 'true', 'on', 'yes'], true)) {
            $errors['agree'] = 'required';
        }
    }

    /** @return list<array{file: UploadedFile, name: string, mime: string, size: int}> */
    private static function files(Request $request, array &$errors): array
    {
        $files = $request->file('files', []);
        $files = $files instanceof UploadedFile ? [$files] : (is_array($files) ? array_values($files) : []);
        if ($files === []) {
            return [];
        }
        if (count($files) > self::MAX_FILES) {
            $errors['files'] = 'tooMany';

            return [];
        }
        $out = [];
        $total = 0;
        foreach ($files as $i => $file) {
            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                $errors['files'] = $file instanceof UploadedFile && in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'tooBig' : 'badType';

                return [];
            }
            $size = (int) $file->getSize();
            $total += $size;
            if ($size > self::MAX_FILE_BYTES || $total > self::MAX_TOTAL_BYTES) {
                $errors['files'] = 'tooBig';

                return [];
            }
            $mime = self::realType($file->getRealPath());
            if ($mime === null || $size === 0) {
                $errors['files'] = 'badType';

                return [];
            }
            $base = preg_replace('/[^\p{L}\p{N}._ -]/u', '', pathinfo((string) $file->getClientOriginalName(), PATHINFO_FILENAME)) ?? '';
            $base = mb_substr(trim($base, ' .-'), 0, 80);
            $out[] = ['file' => $file, 'name' => ($base !== '' ? $base : 'file-'.($i + 1)).'.'.self::FILE_TYPES[$mime], 'mime' => $mime, 'size' => $size];
        }

        return $out;
    }

    /** The type from the file's own bytes (never the name or the browser); PDFs with active content refused. */
    public static function realType(string|false $path): ?string
    {
        if ($path === false || ! is_file($path)) {
            return null;
        }
        $head = (string) file_get_contents($path, false, null, 0, 16);
        $magic = match (true) {
            str_starts_with($head, '%PDF-') => 'application/pdf',
            str_starts_with($head, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($head, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
        $finfo = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if ($magic === null || $finfo !== $magic) {
            return null;
        }
        if ($magic === 'application/pdf' && ! self::inertPdf((string) file_get_contents($path, false, null, 0, self::MAX_FILE_BYTES + 1))) {
            return null;
        }

        return $magic;
    }

    /** PDF names that run something, open something or send something: any of them refuses the file. */
    public const PDF_ACTIVE = ['JavaScript', 'JS', 'Launch', 'EmbeddedFile', 'EmbeddedFiles', 'RichMedia', 'XFA', 'AA',
        'OpenAction', 'URI', 'SubmitForm', 'GoToR', 'GoToE', 'ImportData'];

    /** Stream filters for pictures: their data can't hold PDF objects, so they need no look inside. */
    private const PDF_IMAGE_FILTERS = ['DCTDecode', 'JPXDecode', 'CCITTFaxDecode', 'JBIG2Decode'];

    /** Bytes a FlateDecode stream may inflate to (all streams together), to stay bounded. */
    private const PDF_MAX_INFLATED = 32 * 1024 * 1024;

    /**
     * True only for a PDF we can read through and that has no active content:
     * - names are read with their #xx escapes decoded (/J#61vaScript is /JavaScript);
     * - object streams (/ObjStm) and encrypted files (/Encrypt) are refused: objects inside them
     *   can't be checked without a full PDF parser;
     * - FlateDecode streams are inflated (bounded) and checked too; picture streams are skipped;
     *   any other filter (LZW, ASCII85, ASCIIHex, RunLength, Crypt, …) is refused.
     * - Fail closed for anything we can't read for certain: a stream framed with a bare CR, a
     *   /Filter that is indirect, not a plain name or array, or out of reach of its "obj" header,
     *   /DecodeParms (predictors scramble the decoded text), data in an external file (/F), a direct
     *   /Length that doesn't land on "endstream", and Flate data that doesn't decode completely.
     */
    public static function inertPdf(string $pdf): bool
    {
        if (strlen($pdf) > self::MAX_FILE_BYTES || self::pdfActive($pdf)) {
            return false;
        }
        if (preg_match('#/(ObjStm|Encrypt)(?![A-Za-z0-9])#', self::pdfNames($pdf))) {
            return false;
        }

        // Fail closed: every stream must be framed the standard way, say exactly how it is encoded, and
        // decode completely. Anything this scanner can't read with certainty is refused, never skipped.
        $budget = self::PDF_MAX_INFLATED;
        $offset = 0;
        while (preg_match('/(?<![A-Za-z0-9])stream(?![A-Za-z0-9])/', $pdf, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $at = $m[0][1];
            $start = match (true) {
                substr($pdf, $at + 6, 2) === "\r\n" => $at + 8,
                substr($pdf, $at + 6, 1) === "\n" => $at + 7,
                default => null, // a bare CR or no line end: viewers disagree on where the data starts
            };
            $dict = self::pdfStreamDict($pdf, $at);
            $filters = $dict === null ? null : self::pdfFilters($dict);
            if ($start === null || $dict === null || $filters === null) {
                return false;
            }

            $end = self::pdfStreamEnd($pdf, $dict, $start);
            if ($end === null) {
                return false;
            }
            $data = substr($pdf, $start, $end - $start);
            $offset = (int) strpos($pdf, 'endstream', $end) + 9;

            if (preg_match('#/(F|FFilter|FDecodeParms)(?![A-Za-z0-9])#', $dict)) {
                return false; // the data is kept in another file (/F), with or without /Filter
            }
            if ($filters === [] || array_diff($filters, self::PDF_IMAGE_FILTERS) === []) {
                continue; // plain (already checked with the file) or a picture
            }
            if (($filters !== ['FlateDecode'] && $filters !== ['Fl'])
                || preg_match('#/(DecodeParms|DP|FDecodeParms|FFilter|F)(?![A-Za-z0-9])#', $dict)) {
                return false; // another filter, a predictor (rows that hide text), or data kept in another file
            }
            $inflated = self::inflate($data, $budget);
            if ($inflated === null) {
                return false;
            }
            $budget -= strlen($inflated);
            if (self::pdfActive($inflated)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The stream's own dictionary ("N G obj << … >>" right before "stream"), names decoded; null if it
     * can't be found for certain. Only the text after the previous object (its "endobj"/"endstream", or
     * the start of the file) is read, and it must hold exactly one "N G obj": a second one would be
     * inside a string or a comment, and the dictionary read after it would be the wrong one.
     */
    private static function pdfStreamDict(string $pdf, int $streamAt): ?string
    {
        $from = max(0, $streamAt - 4096);
        $head = substr($pdf, $from, $streamAt - $from);
        $ends = array_filter([strrpos($head, 'endobj'), strrpos($head, 'endstream')], static fn ($at): bool => $at !== false);
        if ($ends !== []) {
            $head = substr($head, max($ends));
        } elseif ($from > 0) {
            return null; // the previous object is too far back: we can't tell where this one starts
        }
        if (preg_match_all('/\d+\s+\d+\s+obj(?![A-Za-z0-9])/', $head, $objs, PREG_OFFSET_CAPTURE) !== 1) {
            return null; // no object, or "N G obj" also inside a string or a comment
        }
        $dict = trim(substr($head, $objs[0][0][1] + strlen($objs[0][0][0])));

        return str_starts_with($dict, '<<') && str_ends_with($dict, '>>') ? self::pdfNames($dict) : null;
    }

    /**
     * The stream's filters: [] for none, the names in order, or null when they can't be read for
     * certain (an indirect "/Filter 9 0 R", something that isn't a name, or more than one /Filter).
     *
     * @return list<string>|null
     */
    private static function pdfFilters(string $dict): ?array
    {
        $count = preg_match_all('#/Filter(?![A-Za-z0-9])#', $dict);
        if ($count === 0) {
            return [];
        }
        if ($count !== 1 || ! preg_match('#/Filter(?![A-Za-z0-9])\s*(/[A-Za-z0-9]+|\[(?:\s*/[A-Za-z0-9]+)*\s*\])#', $dict, $f)) {
            return null;
        }
        preg_match_all('#/([A-Za-z0-9]+)#', $f[1], $names);

        return $names[1];
    }

    /** Where the stream's data ends: from a direct /Length (which must land on "endstream"), else at "endstream". */
    private static function pdfStreamEnd(string $pdf, string $dict, int $start): ?int
    {
        if (preg_match('#/Length(?![A-Za-z0-9])\s*(\d+)(\s+\d+\s+R)?#', $dict, $l) && ! isset($l[2])) {
            $end = $start + (int) $l[1];

            return $end <= strlen($pdf) && preg_match('/\A(?:\r\n|\r|\n)?endstream/', substr($pdf, $end, 11)) ? $end : null;
        }
        $end = strpos($pdf, 'endstream', $start);
        if ($end === false) {
            return null; // cut off: can't be checked
        }
        // The end-of-line before "endstream" is not part of the data.
        foreach (["\r\n", "\n", "\r"] as $eol) {
            if ($end - strlen($eol) >= $start && substr($pdf, $end - strlen($eol), strlen($eol)) === $eol) {
                return $end - strlen($eol);
            }
        }

        return $end;
    }

    /** Decodes zlib data completely (to its end marker, with nothing left over) within $budget bytes; else null. */
    private static function inflate(string $data, int $budget): ?string
    {
        $context = inflate_init(ZLIB_ENCODING_DEFLATE);
        if ($context === false || $data === '') {
            return null;
        }
        $out = '';
        foreach (str_split($data, 8192) as $chunk) {
            $part = @inflate_add($context, $chunk, ZLIB_SYNC_FLUSH);
            if ($part === false) {
                return null;
            }
            $out .= $part;
            if (strlen($out) > $budget) {
                return null; // too big to check
            }
            if (inflate_get_status($context) === ZLIB_STREAM_END) {
                break;
            }
        }

        return inflate_get_status($context) === ZLIB_STREAM_END && inflate_get_read_len($context) === strlen($data) ? $out : null;
    }

    private static function pdfActive(string $bytes): bool
    {
        return preg_match('#/('.implode('|', self::PDF_ACTIVE).')(?![A-Za-z0-9])#', self::pdfNames($bytes)) === 1;
    }

    /** #xx escapes in names decoded (PDF 1.2+), so an escaped name reads like its plain spelling. */
    private static function pdfNames(string $bytes): string
    {
        return (string) preg_replace_callback('/#([0-9A-Fa-f]{2})/', static fn (array $m): string => chr((int) hexdec($m[1])), $bytes);
    }

    /** @return array<string, string> */
    private static function unknown(array $in, array $allowed): array
    {
        // One fixed key: field names the visitor made up are never echoed back.
        return array_diff(array_keys($in), $allowed) === [] ? [] : ['_unknown' => 'unknown'];
    }

    private static function clean(mixed $v, bool $multiline): string
    {
        if (! is_string($v) || ! mb_check_encoding($v, 'UTF-8')) {
            return '';
        }
        $v = str_replace(["\r\n", "\r"], "\n", $v);
        // Control and invisible direction characters out (newlines kept in long text).
        $v = preg_replace($multiline ? '/[^\P{C}\n]/u' : '/\p{C}/u', '', $v) ?? '';
        if (! $multiline) {
            $v = preg_replace('/\s+/u', ' ', $v) ?? '';
        }

        return trim($v);
    }

    private static function blank(mixed $v): bool
    {
        return $v === null || (is_string($v) && trim($v) === '');
    }
}
