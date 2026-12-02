# Content files (`content/`)

Content the CMS doesn't manage. Edited by pull request, checked by `php artisan site:check-content`
(also in CI), validated again whenever it is served, and picked up by the rebuild watcher once deployed.

Since the CMS's v2 upgrade (2026-12-01) the CMS manages settings, SEO defaults, redirects, the social
accounts (its "social" menu), the government programme and four fixed pages (citizen affairs, FAQ,
For the Media, accessibility). Those files were removed from here; `site:check-content` reports any
that come back (`seo.json`, `redirects.json`, `programme.json`, `pages/{citizen-affairs,faq,media-kit,accessibility}.json`).

**Localized text** (`L` below): `{ "ar": "...", "en": "..." | null, "ku": "..." | null, "syr": "..." | null }`.
Arabic is required; `null` means "not translated yet" (the site shows Arabic with a notice).

| File | Shape |
|---|---|
| `settings.json` | `staffEmailUrl: https \| null` (not in the CMS); `biographyPersonCode: "P-…" \| null` (the person whose approved CMS record is the biography page) |
| `albums.json` | `albums: [{ slug, title: L, date: YYYY-MM-DD, photos: [{ src: https, width, height, alt: L, caption: L \| null, credit: L \| null }] }]` |
| `downloads.json` | `categories: [{ key, label: L }]`, `topics: [{ key, label: L }]`, `files: [{ id, title: L, category, topic, type: pdf\|docx\|xlsx, size, date: YYYY-MM-DD, url: https }]` |
| `pages/<key>.json` | Fixed pages the CMS doesn't have yet (about, structure, gov-links, privacy…; `biography` comes from the CMS): `title: L`, `body: { ar: Tiptap doc, en: … \| null, … }`, optional `items: [{ id, … }]`. Fields per page to be agreed. |

Rules: ids/slugs/keys are lowercase kebab-case and unique in their list; URLs must be plain
`https://host/…` (no `http:`, no `user@host`, no `//host`); restricted or secret documents never go in
`downloads.json` (it is public by definition); files are at most 2 MB.

Example `downloads.json` entry (sample content only):

```json
{
    "id": "annual-report-2025",
    "title": { "ar": "التقرير السنوي ٢٠٢٥", "en": "Annual report 2025", "ku": null, "syr": null },
    "category": "reports",
    "topic": "administration",
    "type": "pdf",
    "size": "2.4 MB",
    "date": "2026-01-15",
    "url": "https://media.example.gov.iq/files/annual-report-2025.pdf"
}
```
