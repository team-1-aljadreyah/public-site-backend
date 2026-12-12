# Public site API contract

Between the public website (`project-minsiter-`, a static Next.js export on Cloudflare Pages) and this
backend (`public-site-backend`), which reads the CMS. It implements the public site's requirements of
2026-12-03 (read endpoints, forms, rebuild on publish, rules) and follows the shapes of the CMS contract
(`project-minsiter--cms` `docs/backend.md`), filtered to what is public. **Version 3, 2026-12-03**:
every endpoint is under `/api/v1/public/`, bodies are HTML, the forms exist.
Machine-readable: [openapi.yaml](openapi.yaml). Copy both to the site repo and keep them in sync.

The backend reads both CMS database schemas: the original ("v1") and the 2026-12-01 upgrade ("v2").
Where this contract says "v2", the data only exists on a v2 CMS; on v1 the field is empty/`null`/`[]`.
Where it says "not in the CMS yet", the CMS contract has the field but the CMS server doesn't store it
yet; the field is there, empty, and fills in once the CMS stores it.

## 1. How it is used

- **Read at build time.** The Cloudflare Pages build calls the read endpoints (§3) and writes the pages.
  No visitor's browser ever calls a read endpoint.
- **Only the forms** (contact, petitions) are called from the browser (§5). They forward
  each submission to the CMS, which keeps it; this API stores nothing. Until the CMS's intake is
  connected they answer `503 NOT_AVAILABLE` ("Not available yet."); the site should then show the
  form as unavailable.
- **Published only.** Nothing is returned that is a draft, in review, scheduled before its time,
  expired, withdrawn, an unapproved translation, an unapproved person, a draft menu, homepage,
  committee, programme file or page, private media, an internal note, a review comment or a staff name.
- **Rebuilds.** The backend calls the Cloudflare Pages deploy hook when anything public changes, also
  for time-based changes (an item reaching its publish or expiry time, a homepage block's dates).
  Bursts of changes become one build after about a minute, at most one every 10 minutes while editing
  continues. The CMS also calls the same hook on most publishes (§8).

### 1.1 Build settings (Cloudflare Pages → Settings → Variables and secrets)

| Name | Type | Value |
|---|---|---|
| `NEXT_PUBLIC_USE_MOCK` | variable | `true` = sample data (default), `false` = real content from this API |
| `NEXT_PUBLIC_API_URL` | variable | `https://<api-host>/api/v1`. Public: the forms need it in the browser. |
| `PUBLIC_API_BUILD_TOKEN` | **secret** (encrypt) | the same value as the backend's `PUBLIC_API_BUILD_TOKEN` |
| `NEXT_PUBLIC_TURNSTILE_SITE_KEY` | variable | the Turnstile **site** key (public). The secret key is only on this backend. |

How the build calls a read endpoint (build-time code only):

```ts
const res = await fetch(`${process.env.NEXT_PUBLIC_API_URL}/public/content?page=1`, {
  headers: { "X-Build-Token": process.env.PUBLIC_API_BUILD_TOKEN! },   // never NEXT_PUBLIC_
});
if (!res.ok) throw new Error(`API ${res.status}`);                      // fail the build, never partial
```

- `NEXT_PUBLIC_API_URL` and the token are used only when `NEXT_PUBLIC_USE_MOCK=false`. With `true` (or
  missing) the build uses sample data and calls nothing.
- With `false`, a missing URL or token must stop the build with a clear message, never fall back to
  sample data.
- **The token is never `NEXT_PUBLIC_`.** `NEXT_PUBLIC_*` values are written into the public files.
  The token is read with `process.env` only in build-time code (server components,
  `generateStaticParams`); never import the API client into a client component.
- Every read request sends `X-Build-Token: <token>`.
  - Right token: answered, never rate-limited.
  - Missing or wrong token: `401 UNAUTHENTICATED` ("A valid build token is required.") on every read
    endpoint except `/health`.
  - Requests without a valid token (`/health`, failed attempts, unknown paths) share a low per-IP limit
    (30/min), then `429 RATE_LIMITED`. The build itself is never affected.
- Any non-2xx answer or network error must fail the build (no partial site). Fetch each URL once per
  build (a small in-memory cache).

**Why a token although the spec says "no login"** (the backend's decision; tell us if the team disagrees):
it is not a login (no user, no session) but a shared server-to-server secret held by the build only.
`NEXT_PUBLIC_API_URL` becomes public through the forms, so without the token anyone could walk the
whole read API without limits. With it, only the build can, an unexpected bug in the "published only"
filter can't be exploited by outsiders, and the server can keep a strict limit for everyone else.

### 1.2 CORS

- **Read endpoints: none.** No browser calls them, so browsers on any site refuse to read their answers.
- **Forms only:** `https://mp.ama8.uk` (and the final domain when DevOps adds it to
  `FORMS_ALLOWED_ORIGINS`), method `POST`, header `Content-Type`, **no cookies or credentials**
  (`credentials: "omit"`). The server also checks the `Origin` header itself (`403` otherwise).

## 2. Conventions

| | |
|---|---|
| Base URL | `https://<api-host>/api/v1` (= `NEXT_PUBLIC_API_URL`) |
| Format | JSON, UTF-8 (Arabic is not `\u`-escaped) |
| Dates with time | ISO 8601 with the timezone, always UTC: `2026-11-23T09:00:00Z` |
| Dates without time | `YYYY-MM-DD` (office calendar, Asia/Baghdad) |
| Rich text | `body`: **clean HTML** rendered by this API from the CMS's Tiptap JSON, strict allowlist (§2.1). |
| Plain strings | Every other string (titles, summaries, labels, captions, names…) is **plain text**: render it as text, never as HTML. It may contain `<`, `>` or `&`. |
| Links (`href`) | Site paths **without** the `/{lang}` prefix (`/news/some-slug`, `/` for home), or `https://…` (§2.2) |
| Auth | `X-Build-Token` on every read endpoint (all `GET /public/…`); not on `/health` or the forms (§1.1, §5) |
| Rate limit | With the build token: none. Without: 30 requests/minute per IP in total, then `429` with `Retry-After`. |
| Lists | `/public/content`, `/public/announcements` and `/public/videos` are paged: at most 200 per call, `{ …, page, perPage, total, pages }`; ask `?page=2`… until `page === pages`. Unknown query parameters, arrays and non-numbers are `422`. |
| Languages | An item is in a language only if it is **available** in it (§2.4). `?lang=ar\|en\|ku\|syr` gives one language's view (§2.4); anything else for `lang` is `422`. Without `lang`, every language, as before. |

**`L` (localized text):** always all four keys.

```ts
type Lang = "ar" | "en" | "ku" | "syr";
type L = { ar: string; en: string | null; ku: string | null; syr: string | null };
```

Arabic is the original and always a string. Another language is `null` when its translation isn't
approved (or doesn't exist); the site then shows Arabic with its "translation coming" notice. While an
approved translation is being re-edited (CMS v2, status `draft`, `review` or `missing`), the API keeps
returning its last approved text, never the draft. Any other status (withdrawn, expired, rejected, or a
new one) shows nothing (`null`).

**Errors**: the CMS's shape: `{ "message": "...", "code": "...", "errors"?: { "<field>": "<problem>" } }`.
`400 BAD_REQUEST`, `401 UNAUTHENTICATED`, `403 FORBIDDEN`, `404 NOT_FOUND`, `405 METHOD_NOT_ALLOWED`
(`Allow: GET, HEAD`), `413 TOO_LARGE`, `422 VALIDATION`, `429 RATE_LIMITED` (`Retry-After`),
`502 INTAKE_FAILED`, `503 NOT_AVAILABLE` / `UNAVAILABLE` (`Retry-After`), `500 SERVER_ERROR`.
Messages are fixed; never traces, file paths, SQL or versions.

### 2.1 The body (HTML)

The CMS stores each language's body as Tiptap JSON (`body_json`). This API cleans it (allowlist of
nodes, marks and attributes; nesting capped at 24 levels; at most 20 000 nodes) and **writes the HTML
itself**: every text and attribute value is escaped, nothing from the CMS is copied through as markup.
`texts[lang].body` is that HTML string (only on `GET /public/content/{slug}` and file pages).

| Allowed | |
|---|---|
| Tags | `p` `h2` `h3` `ul` `ol` `li` `blockquote` `hr` `br` `table` `tbody` `tr` `th` `td` `strong` `em` `u` `a` `img` |
| `a` | `href` (https:// or a site path, §2.2) and `rel="noopener noreferrer nofollow"` on external links |
| `img` | `src` (a file on the public media host only, §2.2), `alt`, `loading="lazy"`, `decoding="async"` |
| `p`, `h2`, `h3` | `class="align-left \| align-center \| align-right \| align-justify"` (the editor's alignment) |
| Everything else | dropped: `script`, `style`, `iframe`, `object`, `embed`, `svg`, `form`, event handlers (`on…`), `style`/`id`/`class` from the CMS, `javascript:`, `data:`, `vbscript:`, `http:`, `mailto:`, `//host`, `/\host`, YouTube. A bad link keeps its text without the link; a bad picture is dropped; `h1` becomes `h2`. |

The site can insert this HTML as it is (e.g. `dangerouslySetInnerHTML`): it is built from the allowlist
above, and `tests/Feature/HtmlBodyTest.php` feeds it hostile input and parses every result. A
Content-Security-Policy (§8) is still recommended as a second layer. Style the `align-*` classes.

### 2.2 Addresses (enforced by the API)

| Field | Allowed | Otherwise |
|---|---|---|
| Body link `href` | `https://host/…` or a site path `/…` (not `//…` or `/\…`) | the link is dropped, the text stays |
| Body image `src` | `SITE_MEDIA_BASE_URL/public/…` (the CMS's public media host); a site path `/…` in the JSON body | dropped |
| Picture `src` (cover, photos, portraits…), in JSON, HTML and the sitemap | `SITE_MEDIA_BASE_URL/public/…` only: no other host, never the CMS's logged-in `/api/v1/media/{id}/download`, `private/…`, a `private` or `download` segment, dot segments, double encoding, a query or a fragment. All `null` while `SITE_MEDIA_BASE_URL` is unset | `null` |
| File `url` | same rule as pictures; with a `mediaId`, only the public-media view's URL | the file is left out |
| Menu and homepage link `href` | a known section (`/`, `/news`, …), `/news/{slug}` of public content, or `https://host/…` | the item is dropped |
| Social links, people `website`, album and download URLs | `https://host/…` | dropped / `null` |
| Redirects `from` / `to` | `from` a plain site path that isn't `/`, a language root or a real page (petitions, contact, every section, info and content pages), no `*`, `:name` or query; `to` a plain site path or `https://` to the site's own host or `SITE_REDIRECT_HOSTS` (never `//host`, `/\host`, `http://`, `*`, `:name`); status 301 or 302; `from` ≠ `to` | that redirect is dropped |
| Videos | Rumble embed/page links, or the office's own Facebook page (§3.3) | the video is `null` |

`https://host` means a plain host name: `https://user@host`, spaces, quotes and `<>` are refused. Plain
`http://`, `javascript:`, `data:` and every **YouTube** address (`youtube.com`, `youtu.be`,
`youtube-nocookie.com`, `ytimg.com`…) are refused everywhere (spec §4). The site should still check
addresses again before rendering.

### 2.3 Pictures

```ts
type Image = { src: string; width: number | null; height: number | null };   // src: public https URL
```

A CMS picture reference (`art`, a video cover, a portrait, the share image) is one of:

| In the CMS | `art` | the image field |
|---|---|---|
| A drawn placeholder name (`podium, meeting, river, arches, document, lattice`) | the name | `null` |
| An `https://` URL on the public media host under `public/` | `null` | `{ src, width: null, height: null }` (any other URL: `null`) |
| A media library id (`m_…`) | `null` | `{ src, width, height }`: the public file with its real size |

Media library pictures are read through a view of **public** media only (`public_site_media`, never a
private file's location) and the CMS's public media address (`SITE_MEDIA_BASE_URL`, the CMS's
`AWS_URL`). A private, unknown or video id, or a missing view or address, gives `null`. `width`/`height`
can still be `null` for an `https://` picture or an old upload without a size. Render the image when
there is one, else the `art` drawing, else a neutral placeholder.

### 2.4 Languages of an item

An item is **available** in a language when it has a public translation with a title in it:
approved (`status = approved`, published), or, while an approved translation is being re-edited, its
last approved snapshot. A draft or a translation in review never counts, and neither does one whose
title is empty. Arabic, the original, is always available when the item is public.

- Every content item carries `languages: Lang[]` (in `ar, en, ku, syr` order), and `texts[lang]` is
  `null` for every language not in it. Show an item **only** in its `languages`: never an item in
  Arabic on another language's site. Every link to an item (menus, homepage slides and links,
  committee and programme news) carries the same `languages`.
- `?lang=` is accepted by `/public/content`, `/public/announcements`, `/public/videos`,
  `/public/content/{slug}`, `/public/homepage`, `/public/menus`, `/public/committees` and
  `/public/programme`. It must be exactly `ar`, `en`, `ku` or `syr` (no spaces, no other case, not
  empty, not an array), or the answer is `422`.
- With `lang`: lists hold only the items available in it, and `total`/`pages` count only those;
  `/public/content/{slug}?lang=ku` is `404` when the item has no Kurdish; homepage slides and
  content links, menu links (children too) and committee/programme news to items not available in
  it are left out. `/public/videos?lang=` lists only videos with a public title in that language
  (§3.3): today Arabic only.
- Homepage item blocks (ticker, latest news…) are already per language (`items[lang]`), with or
  without `lang`.
- `sitemap.xml` lists each item only under its languages, and its hreflang links only those versions.
- A translation approved or withdrawn in the CMS changes the item's languages: the rebuild watcher
  starts a new build (§1).

## 3. Endpoints

All under `https://<api-host>/api/v1`. Read endpoints need `X-Build-Token`.

| Endpoint | Returns |
|---|---|
| `GET /public/content[?type=&page=&lang=]` | every published item (news, activities, visits, statements, speeches, decisions, announcements, pages), no bodies, newest first, paged |
| `GET /public/content/{slug}[?lang=]` | one item with its HTML bodies; with `lang`, `404` unless it's available in that language |
| `GET /public/announcements[?page=&lang=]` | the announcements on the site now (inside their window), with `fields.level` and `fields.until` |
| `GET /public/videos[?page=&lang=]` | library videos attached to **no** content item, whatever the item's status: a video linked to a draft, scheduled or expired item is never listed here (it comes with its item, only while the item is public), paged |
| `GET /public/homepage[?lang=]` | the homepage blocks, in the CMS's order, resolved per language |
| `GET /public/menus[?lang=]` | the live menus: `main`, `footer`, `social` |
| `GET /public/settings` | identity, contact, languages, maintenance, SEO defaults, redirects, social links (C102), categories, tags |
| `GET /public/committees[?lang=]` | live committees |
| `GET /public/programme[?lang=]` | live programme files, in the CMS's order |
| `GET /public/faq` | the published FAQ |
| `GET /public/citizen-page` | the published citizen affairs page |
| `GET /public/info-pages`, `GET /public/info-pages/{page}` | the other fixed pages: `media-kit`, `accessibility`, `biography`, and pages kept in this repo (`about`, `privacy`…) |
| `GET /public/people` | approved officials named in items (`people[].personId`) and on the biography page |
| `GET /public/albums`, `GET /public/downloads` | photo albums and the downloads center (files in this repo, not in the CMS) |
| `GET /public/sitemap.xml`, `GET /public/robots.txt` | canonical multilingual XML sitemap (`application/xml`) and `robots.txt` (`text/plain`), built completely on the backend so Cloudflare Pages only clones them verbatim |
| `GET /health` | `{ "ok": true }`, or `503 { "ok": false }`. No token. The database check is cached 30 s and runs one at a time (a request that arrives while it runs gets the cached answer, or `503`); the connection gives up after `CMS_DB_CONNECT_TIMEOUT` seconds (default 5). |
| `POST /public/contact-messages`, `/public/petitions` | the forms (§5). No token; CORS. |

Search needs no endpoint (built from `/public/content`).

### 3.1 `GET /public/content` → `{ items: ContentItem[], page, perPage, total, pages }`

```ts
type CmsType = "news" | "activity" | "visit" | "statement" | "speech" | "decision" | "announcement" | "page";
type Section = "news" | "activities" | "visits" | "statements" | "speeches" | "decisions" | "announcements" | "pages";

type ContentItem = {
  id: string;
  slug: string;                    // one per item, same in every language, unique across types (§4)
  type: CmsType;
  section: Section;                // the site's URL segment / list page for that type
  publishAt: string;               // publication time (ISO UTC); lists are newest first
  updated: string;
  categoryId: string;              // → /public/settings categories
  tags: string[];                  // → /public/settings tags
  noindex: boolean;                // v2: keep out of search engines and the sitemap; still shown
  art: string | null;              // placeholder drawing (§2.3)
  cover: Image | null;             // the cover image (§2.3)
  photos: Image[];                 // the album after the cover, in order (CMS C100): public pictures only, at most 30
  texts: Record<Lang, Texts | null>;   // ar always; null for every language not in `languages`
  languages: Lang[];               // the languages the item is available in (§2.4); ar always
  fields: Fields;                  // per type, below
  files: { name: string; kind: string | null; size: string | null; url: string }[];   // public files only (https url); private ones are left out
  video: Video | null;             // §3.3
  people: { personId: string; role: "participant" | "speaker" | "mentioned" }[];   // → /public/people, approved only
};
type Texts = { title: string; summary: string; seo: { slug: string | null; title: string; description: string }; body?: string };
// body (clean HTML, §2.1) only on GET /public/content/{slug}. seo.title/description "" = use the title/summary.

type Fields =
  | { place: L | null; party: L | null }                                                         // visit
  | { doc: { no: string | null; kind: "decision" | "directive" | "circular" | null; issued: string | null } }   // decision; kind not in the CMS yet
  | { level: "urgent" | "important" | "general"; until: string | null }                          // announcement (until = end, ISO UTC)
  | {};
```

`?type=` takes a `CmsType`; `?page=` a page number; `?lang=` a `Lang` (§2.4: only the items available
in it, counted in `total`/`pages`). Anything else: `422`. A decision's attached file is
`files[0]` (name, size, `url`). The CMS stores `url` as `https://<storage>/public/…` for a public file
and as its logged-in `/api/v1/media/{id}/download` path for a private one: only files on the public
media host under `public/` are returned (§2.2). When an entry has a `mediaId`, the public-media view
decides and its URL is used: a file made private after it was attached is left out even if its old
public `url` is still stored. A private file is left out completely (not even its name or size).

### 3.2 `GET /public/content/{slug}` → `ContentItem` with `texts[lang].body`

Unknown slug, an item that isn't public, or (with `?lang=`) an item not available in that language:
`404`. Related items are computed by the site from the list: keep only those whose `languages` include
the page's language.

### 3.3 Videos: `Video`, and `GET /public/videos` → `{ videos: Video[], page, perPage, total, pages }`

```ts
type Cue = { from: number; to: number; text: string };   // seconds; text is plain text
type Video = {
  id: string;                                 // media library id
  title: L;                                   // per language: approved titles only (below); null where none
  description: L;                             // per language, plain text (line breaks kept); null where none (always, today)
  languages: Lang[];                          // the languages it has a title in; the site shows it only in these
  platform: "rumble" | "facebook";
  url: string;                                // rumble: the page (or embed) link; facebook: https://www.facebook.com/…
  embedUrl: string | null;                    // rumble only: https://rumble.com/embed/<id>/
  rumbleId: string | null;
  art: string | null; cover: Image | null;    // the cover (§2.3)
  length: string | null;                      // "m:ss" or "h:mm:ss" (CMS C101); null when unknown
  captions: Record<Lang, Cue[] | null>;       // one track per language, from the CMS's WebVTT
  transcript: L;
};
```

**Titles and languages.** A video is available in the languages it has a public title in:

- **Today** the CMS has one name per video (`media_assets.original_filename`). It is served as the
  Arabic title only, so a named video has `languages: ["ar"]` and an unnamed one `[]`; `description`
  is all `null`.
- **Per-language titles (proposed to the CMS, not in it yet).** A table
  `media_video_translations (media_id, lang, title, description, status)`, one row per video and
  language, `status = 'approved'` when public (like content translations). This API reads it only
  through the view `public_site_video_texts` (approved rows of public videos only; drafts, reviews and
  private videos never reach our database user), created by `php artisan site:grants-sql --schema=v4`
  once the table exists. Then each language counts only with an approved, non-empty title; Arabic
  without an approved Arabic title falls back to the single name. `php artisan site:check-cms-schema`
  says whether the view is there ("Per-language video titles: on" / "not yet"). JSON columns
  (`title_json`) would have no approval status, so a table is proposed. If the CMS names it
  differently, only the view's SQL (`CmsTables::videoTextsViewSql`) changes, not the API.
- `/public/videos?lang=xx`: only videos with a title in `xx` (`total`/`pages` count only those).
  Without `lang`: every video, as before. A video attached to an item comes with the item; filter it
  on `video.languages` if you show it in a language.
- Approving or withdrawing a video translation triggers a rebuild.

- **Rumble**: only when the CMS has verified the embed address. Build the player only from `rumbleId`.
- **Facebook** (spec §4, CMS C101): only videos of the office's own page (`SITE_FACEBOOK_PAGES` on this server only; the CMS's social menu does not widen it):
  `https://www.facebook.com/<office page>/videos/<digits>`, also as the CMS stores it with a title
  segment (`/videos/<title>/<digits>`), tracking query strings or an `m.`/`web.` host; `url` is always
  returned clean as `https://www.facebook.com/<page>/videos/<digits>`. Reel links (`/reel/<digits>`)
  and `/watch/?v=<digits>` are returned only if the backend allows them (`SITE_FACEBOOK_REELS`, off by
  default), because neither address says which page it belongs to. `fb.watch/…` and `/share/v|r/…`
  links are refused: they redirect to content whose page we can't check. The CMS accepts them (§7), so
  such a video is missing here until the editor saves the full `/<page>/videos/<id>` link.
  The site builds Facebook's player itself, after a click, from `url`.
- The CMS's `platform` (default `rumble`, so older Facebook videos may carry it) only decides which
  check runs first; every address is checked by its own rules and a mislabelled one is still served.
- YouTube is never returned.

### 3.4 `GET /public/settings` and `GET /public/menus`

```ts
type Target =
  | { kind: "section"; href: string }                          // "/" for home, "/news", "/programme"…
  | { kind: "content"; href: string; contentSlug: string; languages: Lang[] }   // "/news/{slug}"; dropped if not public (with ?lang: if not available in it)
  | { kind: "category"; href: null; categoryId: string }       // no category pages on the site yet
  | { kind: "url"; href: string };                             // https only, never YouTube

type MenuItem = { id: string; label: L; platform?: Platform; children?: MenuItem[] } & Target;
type Platform = "facebook" | "x" | "instagram" | "tiktok" | "threads" | "telegram";

type Settings = {   // GET /public/settings
  identity: { siteName: L; officeName: L; footer: L; copyright: L };          // v2
  contact: { email: string | null; phone: string | null; address: L };       // v2; formats checked
  languages: { order: Lang[]; enabled: Lang[] };                              // v2; "ar" always enabled
  maintenance: { enabled: boolean; message: string | null; until: string | null };   // v2
  staffEmailUrl: string | null;                                               // not in the CMS: a file in this repo
  seo: { titleTemplate: L; defaultDescription: L; shareImage: Image | null; sitemapExcluded: string[] };   // v2; template placeholders {title} and {site}
  redirects: { from: string; to: string; status: 301 | 302 }[];             // v2 → public/_redirects
  social: { platform: Platform; handle: L; url: string }[];                  // the official accounts (CMS C102), from the live social menu
  categories: { id: string; parentId: string | null; order: number; active: boolean; name: L; slug: L }[]; // active only (and an active parent)
  tags: { id: string; name: L; slug: L }[];                                 // only tags on a public item
};
type Menus = { menus: { main: MenuItem[]; footer: MenuItem[]; social: MenuItem[] } };   // GET /public/menus[?lang=]; live versions; [] until published
```

- An **empty label hides a menu item in that language** (`label[lang]` `null`, or `""` for Arabic);
  never show the Arabic label in another language's menu (CMS C28).
- The CMS server accepts social platforms `facebook, x, instagram, telegram` today; `tiktok` and
  `threads` (C102) appear as soon as it stores them.
- `shareImage`: a media library picture (§2.3), or `null`.

### 3.5 `GET /public/homepage` → `{ blocks: Block[] }`

The live homepage in the CMS's order (CMS C97: `hero, quickCards, ticker, announcements, latestNews,
documents, citizenBand, newsletter`). A disabled block or one outside its dates is left out, and the
`newsletter` block is never sent (2026-12-08: the site has no newsletter any more).

```ts
type Block =
  | { id: string; kind: "hero"; title: L; welcome: L | null; slides: { slug: string; languages: Lang[]; art: string | null; image: Image | null }[] }
  | { id: string; kind: "ticker" | "announcements" | "latestNews" | "documents" | "highlights"; title: L; items: Record<Lang, string[]> }
  | { id: string; kind: "quickCards" | "quickLinks"; title: L; links: ({ id: string; label: L; text: L } & Target)[] }
  | { id: string; kind: "citizenBand"; title: L };
```

- `items` are **per language** (CMS C32/C33): the picked items public in that language, in order, then
  the newest items public in that language of the block's types (and category with its
  sub-categories), at most the block's count; content slugs.
- A block shows in a language only with a title in it (`title[lang]` not `null`; Arabic not `""`).
- With `?lang=`, slides and content links to items not available in that language are left out (§2.4).
- The hero's slide 1 is `title` + `welcome`; slides 2–3 are the two newest news, chosen by the site
  (`slides` is v1 only and `[]` on v2).

### 3.6 `GET /public/people` → `{ people: Person[] }`

```ts
type Person = {
  id: string; code: string;
  kind: "government" | "minister" | "international" | "delegation" | "spokesperson";
  active: boolean; name: L; bio: L;
  positions: { title: L; body: L; start: string; end: string | null }[];   // YYYY-MM-DD; end null = current
  website: string | null; portrait: Image | null;
};
```

Only the version the editor-in-chief approved. Email is never returned.

### 3.7 `GET /public/committees` → `{ committees: Committee[] }`

```ts
type Committee = { id: string; slug: string; status: "active" | "done"; formed: string; art: string | null; image: Image | null;
  name: L; task: L; duties: L[]; members: L[] /* job titles only */;
  news: string[] /* public content slugs */; newsLinks: { slug: string; languages: Lang[] }[] /* the same items, with their languages */ };
// With ?lang=, news and newsLinks keep only items available in that language (§2.4).
```

### 3.8 `GET /public/programme` → `{ files: ProgrammeFile[] }`

```ts
type ProgrammeFile = { id: string; slug: string | null;
  icon: "services" | "digital" | "economy" | "admin" | "health" | "education" | "security" | "energy" | null;
  stage: "planning" | "underway" | "delivered" | null; title: L; goal: L; steps: L[];
  committee: string | null /* a live committee's slug */; news: string[]; newsLinks: { slug: string; languages: Lang[] }[] };
// news/newsLinks as for committees (§3.7), ?lang= too.
```

### 3.9 Fixed pages: `/public/faq`, `/public/citizen-page`, `GET /public/info-pages` → `{ pages: string[] }`, `GET /public/info-pages/{page}`

| Key | From | Shape |
|---|---|---|
| `citizen-affairs` | CMS (v2) | `{ intro: L; channels: { key: "email" \| "hotline" \| "whatsapp" \| "visit"; value: string \| null; note: L }[]; conditions: L[] }`: visible channels only, values checked |
| `faq` | CMS (v2) | `{ items: { id: string \| null; topic: "petitions" \| "media" \| "documents" \| "site"; q: L; a: L }[] }`: in the CMS's order |
| `media-kit` | CMS (v2) | `{ intro: L; usage: L; blocks: { id; title: L; text: L; files: { name; kind; size: string \| null; url }[] }[]; contact: { email; phone; note: L } }`: public files only (at most 6 per block); unresolvable ones left out |
| `accessibility` | CMS (v2) | `{ commitment: L; supports: L[]; limitations: L[]; reviewed: string \| null }` |
| `biography` | CMS (the approved person set in this repo's `settings.json`) | `{ name: L; title: L \| null; portrait: Image \| null; website; bio: L; entries: { title: L; body: L; start; end; startYear: number; endYear: number \| null }[] }`: newest first |
| any other (`about`, `privacy`, `structure`, `gov-links`…) | a file in this repo | `{ title: L; body: Record<Lang, string \| null> /* HTML, §2.1 */; items?: … }` |

`faq` and `citizen-affairs` are served at `/public/faq` and `/public/citizen-page` only (not under
`/public/info-pages`). Every page also has `key` and `source: "cms" | "file"`. Unpublished or unknown: `404`.

### 3.10 `GET /public/albums`, `GET /public/downloads` (files in this repo)

```ts
type Albums = { albums: { slug: string; title: L; date: string; photos: { src: string; width: number; height: number; alt: L; caption: L | null; credit: L | null }[] }[] };
type Downloads = { categories: { key: string; label: L }[]; topics: { key: string; label: L }[];
  files: { id: string; title: L; category: string; topic: string; type: "pdf" | "docx" | "xlsx"; size: string; date: string; url: string }[] };
```

Each content item with `photos` is also an album of the site's photo library (CMS C100).

## 4. Slugs

The CMS keeps an optional SEO slug per language, unique only within a type, in any script. The site
needs one slug per item, the same in every language, unique across types. The backend derives it:

1. the Arabic SEO slug, if it is plain ASCII (`[a-z0-9-]`). **Editors: type the English URL slug in the Arabic SEO field.**
2. else the English SEO slug, if the English translation is public;
3. else the item id (`c_01k…` → `c-01k…`).

Two public items with the same slug: the newer gets `-` + the last six characters of its id. Each
language's own SEO slug is still in `texts[lang].seo.slug`. Note: the CMS's automatic redirects (C79)
assume per-language slugs (`/<lang>/news/<slug in that language>`); the site and the CMS owner should
agree which scheme the URLs use (§7).

## 5. Forms (browser → this API → the CMS)

Called from the visitor's browser with `fetch` (`credentials: "omit"`). No build token. Each submission
is checked here (fields, Turnstile, limits) and forwarded to the CMS's internal intake, which stores it,
encrypts the phone, keeps the files privately and sends the e-mails. **Nothing is stored by this API.**
Details: [forms-design.md](forms-design.md); the CMS side: [intake-contract.md](intake-contract.md).

| Call | Body | Success |
|---|---|---|
| `POST /public/contact-messages` | JSON: `name`, `email`, `phone?`, `subject`, `message`, `agree: true`, `turnstile` | `201 { reference: "C-2026-000124", received }` |
| `POST /public/petitions` | multipart: `name`, `phone`, `governorate`, `kind`, `subject`, `text`, `agree`, `files[]` (0–5), `turnstile` | `201 { reference: "P-2026-000124", received }` |

Contact and petitions: if the CMS accepted the form but gave no usable reference, the answer is
`202 { status: "received", received }` (it is filed: show "received", never "failed", and don't send it again).

**Values are keys, not labels** (the site shows its own labels):

| Field | Keys |
|---|---|
| `governorate` | `baghdad basra nineveh erbil najaf karbala babil anbar diyala kirkuk salahaddin wasit dhiqar maysan muthanna qadisiyah duhok sulaymaniyah halabja` |
| `kind` (petition) | `request` (طلب), `appeal` (مناشدة), `complaint` (شكوى), `suggestion` (مقترح) |
| `subject` (contact) | `general` (استفسار عام), `media` (طلب تغطية إعلامية), `suggestion` (مقترح), `complaint` (شكوى) |
| `lang` | `ar en ku syr` |

**Rules** (422 `errors`: field → code):

| Field | Rule | Codes |
|---|---|---|
| `name` | 2–100 letters, spaces, `.-'` | `required`, `tooShort`, `tooLong`, `invalid` |
| `email` | ASCII address, ≤ 191 | `required`, `badEmail` |
| `phone` | Iraqi mobile `07XXXXXXXXX` (`+964`, `00964`, spaces, dashes, Arabic digits accepted); optional on contact | `required`, `badPhone` |
| `subject` (petition) | 5–200 characters | `required`, `tooShort`, `tooLong` |
| `text` (petition) | 30–3000 characters | `required`, `tooShort`, `tooLong` |
| `message` (contact) | 20–3000 characters | `required`, `tooShort`, `tooLong` |
| `governorate`, `kind`, `subject` (contact), `lang` | one of the keys above | `required`, `invalid` |
| `agree` | `true` (multipart `"true"`, `"1"` or `"on"`) | `required` |
| `files[]` | **at most 5 files, each ≤ 5 MB, ≤ 15 MB together; PDF, JPEG, PNG or WebP** (checked by content, not name). PDFs refused (`badType`) when they have scripts, actions or links (`/JavaScript /JS /Launch /OpenAction /AA /URI /SubmitForm /GoToR /GoToE /ImportData`), embedded files, XFA or rich media, also when written with `#xx` escapes; and when they can't be checked for certain: object streams (`/ObjStm`), encryption, a compressed stream other than Flate (pictures excepted), a stream framed with a bare CR, an indirect or unreadable `/Filter`, `/DecodeParms` (predictors), data in an external file (`/F`), a `/Length` that misses `endstream`, or Flate data that doesn't decode completely. Many PDFs from Word, scanners and PDF optimisers use object streams or predictors and are refused: ask for pictures, or a "print to PDF" copy | `tooMany`, `tooBig`, `badType` |
| `turnstile` | the Turnstile token; widget `action` must be `contact` or `petition`. **On by default**; only `FORMS_TURNSTILE_ENABLED=false` switches it off (then ignored if sent). | `required`, `captcha` |
| any other field | refused, under one fixed key (field names sent are never echoed) | `_unknown: unknown` |

Other answers: `403` (not from the site's origin), `413` (petition request over 16 MB, others 32 KB),
`429` with `Retry-After` (limits per IP: petitions 3/hour and 6/day, contact 5/hour;
per phone + IP 2 petitions/day; per e-mail + IP 3 messages/day; the per-phone/e-mail ones count only forms the CMS accepted), `409 IN_PROGRESS` (the same
`Idempotency-Key` is still being sent; retry after `Retry-After`), `502 INTAKE_FAILED` (the CMS didn't take it; nothing kept, the visitor can retry),
`503 NOT_AVAILABLE` (not connected yet) or `503 UNAVAILABLE` (Turnstile unreachable). Name the multipart
file field `files[]` (repeated); a field named `files` keeps only the last file.

**Resubmits.** Send an `Idempotency-Key` header (16–64 of `A-Za-z0-9-`, e.g. `crypto.randomUUID()`) made
once per filled-in contact or petition form and kept for its retries. The same key again gives the same
`201 { reference }` (or `202 received`) without filing it twice (remembered for 24 hours). A key stands for
one submission only: the same key with different content is `422 errors.idempotencyKey = reused` (make
a new key when the visitor changes the form). Optional; a malformed key is `422 errors.idempotencyKey = invalid`.

## 6. Not here

- **Search**: built into the site from `/public/content` at build time.
- **Statistics**: Cloudflare Web Analytics.

## 7. Open points and decisions

1. **Media library pictures**: the `public_site_media` view and `SITE_MEDIA_BASE_URL` are not on the live
   server yet (README, DevOps checklist). Until then media ids → `null`.
2. **Facebook (team decision)**: reels and `watch/?v=` are off by default (their page can't be checked
   from the address): DevOps sets `SITE_FACEBOOK_REELS=true` if the team accepts them. `fb.watch` and
   `/share/v|r/` links stay refused: accepting them would mean trusting any Facebook video, not only the
   office's. The office's page(s) come only from `SITE_FACEBOOK_PAGES`; without it, no Facebook video shows.
3. **CMS columns**: `content_items.photos_json` (C100), `media_videos.platform`/`length` (C101) and
   `media_assets.w`/`h` are in cms-backend's migration `2026_12_03_000001` and on the live database.
   Still not stored: TikTok/Threads (C102) and a decision's `kind`.
4. **Forms**: waiting for the CMS's intake endpoint ([intake-contract.md](intake-contract.md) is our
   draft; the CMS owner may define it), the shared HMAC key, the Turnstile keys and the IP allowlist.
5. **Database engine**: MySQL 8.0+ only; MariaDB is not supported. The CMS owner earlier reported MariaDB
   10.11 on the live server: DevOps must confirm `SELECT VERSION();` before the first deploy (README,
   "DevOps checklist"). `site:check-cms-schema` fails naming the server if it isn't MySQL 8.0+; the
   running API only logs a warning.
6. **Slugs**: one slug per item (here) vs per-language slugs (CMS C79 redirects).
7. Pages kept as files here: the exact fields of `about`, `structure`, `gov-links`, `privacy`.
8. Category pages: links to a category have `href: null` until the site has category pages.

## 8. Answers for the CMS owner and the frontend

- **Base URL**: `https://<api-host>/api/v1/public/…` (`<api-host>` set by DevOps). **Swagger**:
  [openapi.yaml](openapi.yaml) (OpenAPI 3.1; open it in Swagger UI or editor.swagger.io).
- **Petition file limits**: at most 5 files, each ≤ 5 MB, ≤ 15 MB together; PDF, JPEG, PNG, WebP (§5).
- **Rebuild on publish**: confirmed. This backend's watcher checks every minute for any public change
  (publish, unpublish, edits to published items, translations, menus, homepage, pages, committees,
  programme, SEO, redirects, settings, media, and items reaching their publish or expiry time) and calls
  the Cloudflare Pages deploy hook: one build after a minute of quiet, at most one every 10 minutes.
  The hook URL is a secret on this server only.
- **Body**: the CMS stores Tiptap JSON; this API sends clean HTML (§2.1). The CMS's own cleaner keeps
  `http://` links and lets `//host` and `/\host` addresses through; this API drops them.
- **Deploy hook**: the CMS already calls it on publish, withdraw, scheduled publish, expiry, translation
  approval, and when menus, homepage, committees, programme, info pages, SEO, redirects and settings are
  published. It does **not** call it when an editor changes an already published item, and its 15-second
  coalescing drops a trigger that comes within 15 s of another. This backend's rebuild watcher covers both
  (one build after a minute of quiet, at most every 10 minutes).
- **Requests**: run `site:grants-sql` (grants, or views on shared cPanel) on the live database, which
  creates `public_site_settings` and `public_site_media`; send `AWS_URL`; push the migrations for
  `photos_json`, `length`, `platform`, `w`/`h`; `kind` for decisions; a `mediaId` per entry in
  `files_json`; C102; the intake endpoint (§5, [intake-contract.md](intake-contract.md)).
- **Two deploy hooks**: if both the CMS and this backend call the Cloudflare hook, one publish can start
  two builds. Recommended: keep only this backend's watcher (it covers edits the CMS doesn't signal).

## 9. Notes for the frontend developer

- **Video iframe** (`src/shared/ui/linked-video.tsx:12-31`): accept only the address shapes of §3.3
  before building Facebook's player URL; add `sandbox="allow-scripts allow-same-origin allow-presentation"`
  and `referrerPolicy="strict-origin-when-cross-origin"`; build Rumble's player from `rumbleId` only.
- **No Content-Security-Policy** in `public/_headers`. Add one when API data is rendered, at least:
  `default-src 'self'; img-src 'self' https://<media host> data:; frame-src https://www.facebook.com https://rumble.com;
  script-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'`, plus
  `Strict-Transport-Security: max-age=31536000`.
- **Links from data**: check `href`s before rendering (site paths not starting with `//`, or `https://`):
  `src/shared/layout/header.tsx:100,116,183,195,292`, `news/components/ticker-bar.tsx:22`,
  `archive/components/archive-list.tsx:100`, `shared/ui/bits.tsx:38`, `search/search-results.tsx:60`,
  `press/media-kit-page.tsx:61`.
- **Paths changed**: everything is under `/api/v1/public/` (§3). Bodies are HTML now (§2.1);
  `menus` moved out of settings to `/public/menus`; `/public/videos` lists only videos attached to no item (of any status).
- **Forms**: send keys, not Arabic labels, for `governorate`, `kind` and the contact `subject` (§5;
  today `petition-form.tsx:85,93` and `contact-form.tsx:83` send the labels). Name the file input
  `files[]`. Add the Turnstile widget with `action` = `contact` / `petition`. Show each
  `errors[field]` under its field; show the `reference` after a `201`. On `503 NOT_AVAILABLE` show
  "not available yet".
- **Rich text**: `body` is clean HTML from this API (§2.1); every other string is plain text.
- **Redirects**: whatever writes `public/_redirects` must refuse `//…` and `/\…`.
- **SEO (`sitemap.xml` & `robots.txt`)**: built completely on this backend (`SeoFilesBuilder`, also saved via `php artisan site:build-seo` and `site:watch-changes`). Do **not** generate `sitemap.xml` or `robots.txt` in Next.js — during the Cloudflare Pages build (when `NEXT_PUBLIC_USE_MOCK=false`), copy them verbatim into `out/` (e.g., alongside `write-redirects.mjs`):
  ```js
  for (const file of ["sitemap.xml", "robots.txt"]) {
    const res = await fetch(`${process.env.NEXT_PUBLIC_API_URL}/public/${file}`, {
      headers: { "X-Build-Token": process.env.PUBLIC_API_BUILD_TOKEN },
    });
    if (!res.ok) throw new Error(`Failed to clone ${file}: ${res.status}`);
    fs.writeFileSync(`out/${file}`, await res.text(), "utf8");
  }
  ```
- **The token**: `PUBLIC_API_BUILD_TOKEN`, a Cloudflare secret, read only in build-time code.
