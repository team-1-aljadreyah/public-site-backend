<?php

declare(strict_types=1);

/*
| body_json (Tiptap) → clean HTML (docs/backend.md §2.1). Every hostile input below must come out as
| harmless HTML: only allowlisted tags/attributes, https or site-path links, https pictures, all text
| escaped. Each output is also parsed with a real HTML parser and checked against the allowlist.
*/

use App\Modules\PublicApi\Support\Html;
use Illuminate\Support\Carbon;

beforeEach(function () {
    config(['site.media_base_url' => 'https://media.example.gov.iq']); // pictures: the public media host only
});

function hDoc(array ...$content): array
{
    return ['type' => 'doc', 'content' => $content];
}

function hPara(array ...$content): array
{
    return ['type' => 'paragraph', 'content' => $content];
}

function hTxt(string $text, array $marks = []): array
{
    return ['type' => 'text', 'text' => $text] + ($marks !== [] ? ['marks' => $marks] : []);
}

function hLink(string $href): array
{
    return ['type' => 'link', 'attrs' => ['href' => $href, 'target' => '_blank', 'onclick' => 'x()']];
}

/** Parses the HTML and fails on any tag or attribute outside the allowlist, or an unsafe URL. */
function assertOnlyAllowedHtml(string $html): void
{
    $dom = new DOMDocument;
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8"?><body>'.$html.'</body>', LIBXML_NONET);
    libxml_clear_errors();
    foreach ($dom->getElementsByTagName('body')->item(0)?->getElementsByTagName('*') ?? [] as $el) {
        expect(Html::TAGS)->toContain($el->tagName);
        foreach ($el->attributes as $attr) {
            expect(Html::ATTRIBUTES[$el->tagName] ?? [])->toContain($attr->name);
            if ($attr->name === 'href') {
                expect($attr->value)->toMatch('#^(https://|/(?![/\\\\]))#');
            }
            if ($attr->name === 'src') {
                expect($attr->value)->toStartWith('https://');
            }
            if ($attr->name === 'class') {
                expect($attr->value)->toMatch('/^align-(left|center|right|justify)$/');
            }
        }
    }
}

it('renders the allowed structure', function () {
    $html = Html::fromDoc(hDoc(
        ['type' => 'heading', 'attrs' => ['level' => 2, 'textAlign' => 'right'], 'content' => [hTxt('عنوان')]],
        hPara(hTxt('bold', [['type' => 'bold']]), hTxt(' and '), hTxt('link', [['type' => 'italic'], hLink('https://www.example.gov.iq/a?b=1&c=2')])),
        ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [hPara(hTxt('one'))]]]],
        ['type' => 'orderedList', 'content' => [['type' => 'listItem', 'content' => [hPara(hTxt('two'))]]]],
        ['type' => 'blockquote', 'content' => [hPara(hTxt('q'), ['type' => 'hardBreak'], hTxt('r'))]],
        ['type' => 'horizontalRule'],
        ['type' => 'table', 'content' => [['type' => 'tableRow', 'content' => [
            ['type' => 'tableHeader', 'content' => [hPara(hTxt('h'))]], ['type' => 'tableCell', 'content' => [hPara(hTxt('c'))]],
        ]]]],
        ['type' => 'image', 'attrs' => ['src' => 'https://media.example.gov.iq/public/p.jpg', 'alt' => 'a "quoted" alt']],
        hPara(hTxt('site', [hLink('/news/x')])),
    ));

    expect($html)->toBe('<h2 class="align-right">عنوان</h2>'
        .'<p><strong>bold</strong> and <a href="https://www.example.gov.iq/a?b=1&amp;c=2" rel="noopener noreferrer nofollow"><em>link</em></a></p>'
        .'<ul><li><p>one</p></li></ul><ol><li><p>two</p></li></ol>'
        .'<blockquote><p>q<br>r</p></blockquote><hr>'
        .'<table><tbody><tr><th><p>h</p></th><td><p>c</p></td></tr></tbody></table>'
        .'<img src="https://media.example.gov.iq/public/p.jpg" alt="a &quot;quoted&quot; alt" loading="lazy" decoding="async">'
        .'<p><a href="/news/x">site</a></p>');
    assertOnlyAllowedHtml($html);
});

it('never lets markup, scripts, handlers, styles or unsafe URLs through', function (array $doc, array $mustNotContain) {
    $html = Html::fromDoc($doc);

    foreach ($mustNotContain as $bad) {
        expect(strtolower($html))->not->toContain(strtolower($bad));
    }
    assertOnlyAllowedHtml($html);
})->with([
    'script in text' => [hDoc(hPara(hTxt('<script>alert(1)</script>'))), ['<script']],
    'tag soup in text (stays visible text)' => [hDoc(hPara(hTxt('"><img src=x onerror=alert(1)>'))), ['<img', '"><']],
    'javascript: link' => [hDoc(hPara(hTxt('x', [hLink('javascript:alert(1)')]))), ['javascript:', '<a']],
    'JaVaScRiPt with spaces' => [hDoc(hPara(hTxt('x', [hLink(" \tJaVaScRiPt:alert(1)")]))), ['javascript', '<a']],
    'entity-encoded javascript' => [hDoc(hPara(hTxt('x', [hLink('&#106;avascript:alert(1)')]))), ['avascript', '<a']],
    'data: link' => [hDoc(hPara(hTxt('x', [hLink('data:text/html;base64,PHNjcmlwdD4=')]))), ['data:', '<a']],
    'vbscript: link' => [hDoc(hPara(hTxt('x', [hLink('vbscript:msgbox(1)')]))), ['vbscript', '<a']],
    'http link' => [hDoc(hPara(hTxt('x', [hLink('http://example.gov.iq')]))), ['<a']],
    'protocol-relative' => [hDoc(hPara(hTxt('x', [hLink('//evil.example/')]))), ['evil', '<a']],
    'backslash host' => [hDoc(hPara(hTxt('x', [hLink('/\\evil.example')]))), ['evil', '<a']],
    'mailto (bodies: https and site paths only)' => [hDoc(hPara(hTxt('x', [hLink('mailto:a@example.gov.iq')]))), ['mailto', '<a']],
    'userinfo host' => [hDoc(hPara(hTxt('x', [hLink('https://good.example@evil.example/')]))), ['evil', '<a']],
    'quote breaking out of href' => [hDoc(hPara(hTxt('x', [hLink('https://example.gov.iq/"onmouseover="alert(1)')]))), ['onmouseover', '<a']],
    'YouTube link' => [hDoc(hPara(hTxt('x', [hLink('https://www.youtube.com/watch?v=1')]))), ['youtube', '<a']],
    'iframe node' => [hDoc(['type' => 'iframe', 'attrs' => ['src' => 'https://evil.example']]), ['iframe', 'evil']],
    'raw html node' => [hDoc(['type' => 'html', 'content' => '<script>alert(1)</script>']), ['script']],
    'video / embed nodes' => [hDoc(['type' => 'youtube', 'attrs' => ['src' => 'https://youtube.com/embed/x']], ['type' => 'embed']), ['youtube', 'embed']],
    'svg node' => [hDoc(['type' => 'svg', 'content' => [hTxt('<svg onload=alert(1)>')]]), ['<svg', 'onload']],
    'style attribute' => [hDoc(['type' => 'paragraph', 'attrs' => ['style' => 'background:url(javascript:x)', 'class' => 'evil', 'id' => 'x'], 'content' => [hTxt('a')]]), ['style', 'evil', 'id=']],
    'textAlign injection' => [hDoc(['type' => 'paragraph', 'attrs' => ['textAlign' => 'center" onclick="x'], 'content' => [hTxt('a')]]), ['onclick', 'class']],
    'heading level injection' => [hDoc(['type' => 'heading', 'attrs' => ['level' => '1><script>'], 'content' => [hTxt('a')]]), ['<script', '<h1']],
    'event handlers on nodes' => [hDoc(['type' => 'paragraph', 'attrs' => ['onclick' => 'alert(1)', 'onmouseover' => 'x'], 'content' => [hTxt('a')]]), ['onclick', 'onmouseover']],
    'image javascript src' => [hDoc(['type' => 'image', 'attrs' => ['src' => 'javascript:alert(1)']]), ['javascript', '<img']],
    'image data src' => [hDoc(['type' => 'image', 'attrs' => ['src' => 'data:image/svg+xml,<svg onload=alert(1)>']]), ['data:', '<img', 'onload']],
    'image http src' => [hDoc(['type' => 'image', 'attrs' => ['src' => 'http://example.gov.iq/a.jpg']]), ['<img']],
    'image site-path src' => [hDoc(['type' => 'image', 'attrs' => ['src' => '/a.jpg']]), ['<img']],
    'image onerror and alt breakout' => [hDoc(['type' => 'image', 'attrs' => ['src' => 'https://media.example.gov.iq/public/a.jpg', 'alt' => '" onerror="alert(1)', 'onerror' => 'alert(1)']]), ['onerror="']],
    'unknown marks' => [hDoc(hPara(hTxt('a', [['type' => 'code'], ['type' => 'highlight', 'attrs' => ['color' => 'red']], ['type' => 'textStyle', 'attrs' => ['style' => 'x']]]))), ['<code', 'style', 'red']],
    'text not a string' => [hDoc(['type' => 'text', 'text' => ['<script>']]), ['script']],
    'not a doc at all' => [['type' => 'script', 'content' => '<script>alert(1)</script>'], ['script']],
    'bidi and control characters stay text' => [hDoc(hPara(hTxt("a\u{202E}b\x00<"))), ['<b']],
]);

it('caps the size of a hostile body', function () {
    $node = hTxt('deep');
    for ($i = 0; $i < 500; $i++) {
        $node = ['type' => 'blockquote', 'content' => [$node]];
    }

    expect(substr_count(Html::fromDoc(hDoc($node)), '<blockquote>'))->toBeLessThanOrEqual(24);
});

it('serves bodies as HTML through the API, in every language', function () {
    config(['site.build_token' => TEST_BUILD_TOKEN]);
    $now = Carbon::parse('2026-12-03 09:00:00', 'UTC');
    Carbon::setTestNow($now);
    cmsContent('c_1', $now);
    cmsTranslation('c_1', 'ar', $now, ['seo_slug' => 'html', 'body_json' => json_encode(hDoc(hPara(hTxt('<b>نص</b>', [hLink('javascript:x')]))))]);
    cmsTranslation('c_1', 'en', $now, ['body_json' => 'not json']);

    $texts = $this->withHeaders(['X-Build-Token' => TEST_BUILD_TOKEN])->getJson('/api/v1/public/content/html')->assertOk()->json('texts');

    expect($texts['ar']['body'])->toBe('<p>&lt;b&gt;نص&lt;/b&gt;</p>')
        ->and($texts['en']['body'])->toBe('<p></p>')
        ->and($texts['ku'])->toBeNull();
    // Lists never carry bodies.
    expect($this->getJson('/api/v1/public/content')->json('items.0.texts.ar'))->not->toHaveKey('body');
    Carbon::setTestNow();
});
