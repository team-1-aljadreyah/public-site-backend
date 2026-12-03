# Public site API contract

Between the public website (`project-minsiter-`, a static Next.js export on Cloudflare Pages) and this
backend (`public-site-backend`), which reads the CMS. It implements the public-site spec of 2026-12-02
(sections 1, 2 and 4; the forms of section 3 are designed in [forms-design.md](forms-design.md)) and
follows the shapes of the CMS contract (`project-minsiter--cms` `docs/backend.md`), filtered to what is
public. **Version 2, 2026-12-02.** Copy it to the site repo's `docs/backend.md` and keep both in sync.

The backend reads both CMS database schemas: the original ("v1") and the 2026-12-01 upgrade ("v2").
Where this contract says "v2", the data only exists on a v2 CMS; on v1 the field is empty/`null`/`[]`.
Where it says "not in the CMS yet", the CMS contract has the field but the CMS server doesn't store it
yet; the field is there, empty, and fills in once the CMS stores it.

## 1. How it is used

- **Read at build time.** The Cloudflare Pages build calls the read endpoints (§3) and writes the pages.
  No visitor's browser ever calls a read endpoint.
- **Only the forms** (contact, petitions, newsletter) will be called from the browser: see
  [forms-design.md](forms-design.md). Not built yet.
- **Published only.** Nothing is returned that is a draft, in review, scheduled before its time,
  expired, withdrawn, an unapproved translation, an unapproved person, a draft menu, homepage,
  committee, programme file or page, private media, an internal note, a review comment or a staff name.
- **Rebuilds.** The backend calls the Cloudflare Pages deploy hook when anything public changes, also
  for time-based changes (an item reaching its publish or expiry time, a homepage block's dates).
  Bursts of changes become one build after about a minute, at most one every 10 minutes while editing
  continues. The CMS also calls the same hook on most publishes (§7).

### 1.1 Build settings (Cloudflare Pages → Settings → Variables and secrets)

| Name | Type | Value |
|---|---|---|
| `NEXT_PUBLIC_USE_MOCK` | variable | `true` = sample data (default), `false` = real content from this API |
| `NEXT_PUBLIC_API_URL` | variable | `https://<api-host>/api/v1`. Public: the forms need it in the browser. |
| `PUBLIC_API_BUILD_TOKEN` | **secret** | the same value as the backend's `PUBLIC_API_BUILD_TOKEN` |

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

None on the read endpoints: no browser calls them, so browsers on any site refuse to read their answers.
The forms (when built) allow CORS from the site's own domains only.

## 2. Conventions

| | |
|---|---|
| Base URL | `https://<api-host>/api/v1` (= `NEXT_PUBLIC_API_URL`) |
| Format | JSON, UTF-8 (Arabic is not `\u`-escaped) |
| Dates with time | ISO 8601 with the timezone, always UTC: `2026-11-23T09:00:00Z` |
| Dates without time | `YYYY-MM-DD` (office calendar, Asia/Baghdad) |
| Rich text | Tiptap JSON (`Doc`, below), re-sanitised by this API. Never HTML. |
| Plain strings | Every other string (titles, summaries, labels, captions, names…) is **plain text**: render it as text, never as HTML. It may contain `<`, `>` or `&`. |
| Links (`href`) | Site paths **without** the `/{lang}` prefix (`/news/some-slug`, `/` for home), or `https://…` (§2.2) |
| Auth | `X-Build-Token` on every endpoint except `/health` (§1.1) |
| Rate limit | With the build token: none. Without: 30 requests/minute per IP in total, then `429` with `Retry-After`. |
| Lists | `/content` and `/videos` are paged: at most 200 per call, `{ …, page, perPage, total, pages }`; ask `?page=2`… until `page === pages`. Unknown query parameters, arrays and non-numbers are `422`. |

**`L` (localized text):** always all four keys.

```ts
type Lang = "ar" | "en" | "ku" | "syr";
type L = { ar: string; en: string | null; ku: string | null; syr: string | null };
```

Arabic is the original and always a string. Another language is `null` when its translation isn't
approved (or doesn't exist); the site then shows Arabic with its "translation coming" notice. While an
approved translation is being re-edited (CMS v2), the API keeps returning its last approved text,
never the draft.

**Errors**: the CMS's shape: `{ "message": "...", "code": "...", "errors"?: { "<field>": "<problem>" } }`.
`400 BAD_REQUEST`, `401 UNAUTHENTICATED`, `404 NOT_FOUND`, `405 METHOD_NOT_ALLOWED` (`Allow: GET, HEAD`),
`422 VALIDATION`, `429 RATE_LIMITED` (`Retry-After`), `500 SERVER_ERROR`. Messages are fixed; never
traces, file paths, SQL or versions.

### 2.1 The body (`Doc`)

The CMS stores each language's body as **Tiptap JSON** (`body_json`), never HTML, and cleans it on every
save. This API cleans it again on every answer, more strictly, and the site must build page elements
from it (never insert HTML).

- **Nodes**: `doc`, `paragraph`, `heading` (`attrs.level` 2 or 3), `bulletList`, `orderedList`,
  `listItem`, `blockquote`, `horizontalRule`, `hardBreak`, `table`, `tableRow`, `tableHeader`,
  `tableCell`, `image` (`attrs.src`, `attrs.alt`), `text`.
- **Marks** on `text`: `bold`, `italic`, `underline`, `link` (`attrs.href`).
- `paragraph` and `heading` may have `attrs.textAlign`: `left | center | right | justify`.
- Anything else is dropped: unknown nodes (with their content), marks and attributes; nesting is capped
  at 24 levels. Link and image addresses follow §2.2 (a bad link keeps its text without the link; a bad
  image is dropped).

```ts
type Doc = { type: "doc"; content: Node[] };
type Node = { type: string; attrs?: Record<string, unknown>; content?: Node[]; text?: string; marks?: { type: string; attrs?: Record<string, unknown> }[] };
```

### 2.2 Addresses (enforced by the API)

| Field | Allowed | Otherwise |
|---|---|---|
| Rich-text link `href` | `https://host/…`, `mailto:a@b`, or a site path `/…` (not `//…` or `/\…`) | the link is dropped, the text stays |
| Rich-text image `src`, picture `src` | `https://host/…` or a site path (same rule) | dropped / `null` |
| Menu and homepage link `href` | a known section (`/`, `/news`, …), `/news/{slug}` of public content, or `https://host/…` | the item is dropped |
| Social links, people `website`, album and download URLs | `https://host/…` | dropped / `null` |
| Redirects `from` / `to` | `from` a site path; `to` a site path or `https://host/…`; status 301 or 302 | that redirect is dropped |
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
| An `https://` URL | `null` | `{ src, width: null, height: null }` |
| A media library id (`m_…`) | `null` | `{ src, width, height }`: the public file with its real size |

Media library pictures are read through a view of **public** media only (`public_site_media`, never a
private file's location) and the CMS's public media address (`SITE_MEDIA_BASE_URL`, the CMS's
`AWS_URL`). A private, unknown or video id, or a missing view or address, gives `null`. `width`/`height`
can still be `null` for an `https://` picture or an old upload without a size. Render the image when
there is one, else the `art` drawing, else a neutral placeholder.

## 3. Endpoints

| Endpoint | Returns |
|---|---|
| `GET /site` | identity, contact, languages, maintenance, SEO, redirects, social links, menus, categories, tags |
| `GET /homepage` | the homepage blocks, in the CMS's order, resolved per language |
| `GET /content[?type=&page=]` | public content items (no bodies), newest first, paged |
| `GET /content/{slug}` | one item with its bodies |
| `GET /videos[?page=]` | every playable library video (attached to an item or not), paged |
| `GET /people` | approved officials |
| `GET /committees` | live committees |
| `GET /programme` | live programme files, in the CMS's order (v2) |
| `GET /pages`, `GET /pages/{key}` | the fixed pages |
| `GET /albums`, `GET /downloads` | photo albums and the downloads center (files in this repo, not in the CMS) |
| `GET /health` | `{ "ok": true }`, or `503 { "ok": false }`. The only endpoint without the token. |

Announcements are content items of type `announcement` (`/content?type=announcement`): active ones
only, with `fields.level` and `fields.until`. The FAQ is `/pages/faq`. Search needs no endpoint.

### 3.1 `GET /content` → `{ items: ContentItem[], page, perPage, total, pages }`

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
  categoryId: string;              // → /site categories
  tags: string[];                  // → /site tags
  noindex: boolean;                // v2: keep out of search engines and the sitemap; still shown
  art: string | null;              // placeholder drawing (§2.3)
  cover: Image | null;             // the cover image (§2.3)
  photos: Image[];                 // the album after the cover, in order (CMS C100): public pictures only, at most 30
  texts: Record<Lang, Texts | null>;   // ar always; others null when not public
  fields: Fields;                  // per type, below
  files: { name: string; kind: string | null; size: string | null; url: null }[];   // url: not in the CMS yet
  video: Video | null;             // §3.3
  people: { personId: string; role: "participant" | "speaker" | "mentioned" }[];   // → /people, approved only
};
type Texts = { title: string; summary: string; seo: { slug: string | null; title: string; description: string }; body?: Doc };
// body only on GET /content/{slug}. seo.title/description "" = use the title/summary.

type Fields =
  | { place: L | null; party: L | null }                                                         // visit
  | { doc: { no: string | null; kind: "decision" | "directive" | "circular" | null; issued: string | null } }   // decision; kind not in the CMS yet
  | { level: "urgent" | "important" | "general"; until: string | null }                          // announcement (until = end, ISO UTC)
  | {};
```

`?type=` takes a `CmsType`; `?page=` a page number. Anything else: `422`. A decision's attached file is
`files[0]` (name, size; `url` is `null` until the CMS links files to its media library).

### 3.2 `GET /content/{slug}` → `ContentItem` with `texts[lang].body`

Unknown slug, or an item that isn't public: `404`. Related items are computed by the site from the list.

### 3.3 Videos: `Video`, and `GET /videos` → `{ videos: (Video & VideoOf)[], page, perPage, total, pages }`

```ts
type Cue = { from: number; to: number; text: string };   // seconds; text is plain text
type Video = {
  id: string;                                 // media library id
  platform: "rumble" | "facebook";
  url: string;                                // rumble: the page (or embed) link; facebook: https://www.facebook.com/…
  embedUrl: string | null;                    // rumble only: https://rumble.com/embed/<id>/
  rumbleId: string | null;
  art: string | null; cover: Image | null;    // the cover (§2.3)
  length: string | null;                      // "m:ss" or "h:mm:ss" (CMS C101); null when unknown
  captions: Record<Lang, Cue[] | null>;       // one track per language, from the CMS's WebVTT
  transcript: L;
};
type VideoOf = { contentSlug: string | null; type: CmsType | null; publishAt: string | null; title: L | null };   // null: a library video not attached to an item
```

- **Rumble**: only when the CMS has verified the embed address. Build the player only from `rumbleId`.
- **Facebook** (spec §4, CMS C101): only videos of the office's own page, stored as
  `https://www.facebook.com/<office page>/videos/<digits>`. Reel links
  (`https://www.facebook.com/reel/<digits>`) and `https://www.facebook.com/watch/?v=<digits>` are
  returned only if the backend allows them (`SITE_FACEBOOK_REELS`, off by default), because neither
  address says which page it belongs to. Everything else (other pages, `fb.watch`, `m.`/`web.` hosts,
  `/share/v|r/…` links, other query strings) is refused: `fb.watch` and share links are redirects to
  content we can't check. The CMS accepts all of these (§6), so a video it shows may be missing here.
  The site builds Facebook's player itself, after a click, from `url`.
- The CMS's `platform` only picks which rule applies; the address itself is always checked.
- YouTube is never returned.

### 3.4 `GET /site`

```ts
type Target =
  | { kind: "section"; href: string }                          // "/" for home, "/news", "/programme"…
  | { kind: "content"; href: string; contentSlug: string }     // "/news/{slug}"; dropped if not public
  | { kind: "category"; href: null; categoryId: string }       // no category pages on the site yet
  | { kind: "url"; href: string };                             // https only, never YouTube

type MenuItem = { id: string; label: L; platform?: Platform; children?: MenuItem[] } & Target;
type Platform = "facebook" | "x" | "instagram" | "tiktok" | "threads" | "telegram";

type Site = {
  identity: { siteName: L; officeName: L; footer: L; copyright: L };          // v2
  contact: { email: string | null; phone: string | null; address: L };       // v2; formats checked
  languages: { order: Lang[]; enabled: Lang[] };                              // v2; "ar" always enabled
  maintenance: { enabled: boolean; message: string | null; until: string | null };   // v2
  staffEmailUrl: string | null;                                               // not in the CMS: a file in this repo
  seo: { titleTemplate: L; defaultDescription: L; shareImage: Image | null; sitemapExcluded: string[] };   // v2; template placeholders {title} and {site}
  redirects: { from: string; to: string; status: 301 | 302 }[];             // v2 → public/_redirects
  social: { platform: Platform; handle: L; url: string }[];                  // the official accounts (CMS C102), from the live social menu
  menus: { main: MenuItem[]; footer: MenuItem[]; social: MenuItem[] };       // live versions; [] until published
  categories: { id: string; parentId: string | null; order: number; active: boolean; name: L; slug: L }[];
  tags: { id: string; name: L; slug: L }[];
};
```

- An **empty label hides a menu item in that language** (`label[lang]` `null`, or `""` for Arabic);
  never show the Arabic label in another language's menu (CMS C28).
- The CMS server accepts social platforms `facebook, x, instagram, telegram` today; `tiktok` and
  `threads` (C102) appear as soon as it stores them.
- `shareImage`: a media library picture (§2.3), or `null`.

### 3.5 `GET /homepage` → `{ blocks: Block[] }`

The live homepage in the CMS's order (CMS C97: `hero, quickCards, ticker, announcements, latestNews,
documents, citizenBand, newsletter`). A disabled block or one outside its dates is left out.

```ts
type Block =
  | { id: string; kind: "hero"; title: L; welcome: L | null; slides: { slug: string; art: string | null; image: Image | null }[] }
  | { id: string; kind: "ticker" | "announcements" | "latestNews" | "documents" | "highlights"; title: L; items: Record<Lang, string[]> }
  | { id: string; kind: "quickCards" | "quickLinks"; title: L; links: ({ id: string; label: L; text: L } & Target)[] }
  | { id: string; kind: "citizenBand" | "newsletter"; title: L };
```

- `items` are **per language** (CMS C32/C33): the picked items public in that language, in order, then
  the newest items public in that language of the block's types (and category with its
  sub-categories), at most the block's count; content slugs.
- A block shows in a language only with a title in it (`title[lang]` not `null`; Arabic not `""`).
- The hero's slide 1 is `title` + `welcome`; slides 2–3 are the two newest news, chosen by the site
  (`slides` is v1 only and `[]` on v2). The newsletter block can be returned, but the site has no
  newsletter form until section 3 is built.

### 3.6 `GET /people` → `{ people: Person[] }`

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

### 3.7 `GET /committees` → `{ committees: Committee[] }`

```ts
type Committee = { id: string; slug: string; status: "active" | "done"; formed: string; art: string | null; image: Image | null;
  name: L; task: L; duties: L[]; members: L[] /* job titles only */; news: string[] /* public content slugs */ };
```

### 3.8 `GET /programme` → `{ files: ProgrammeFile[] }` (v2)

```ts
type ProgrammeFile = { id: string; slug: string | null;
  icon: "services" | "digital" | "economy" | "admin" | "health" | "education" | "security" | "energy" | null;
  stage: "planning" | "underway" | "delivered" | null; title: L; goal: L; steps: L[];
  committee: string | null /* a live committee's slug */; news: string[] };
```

### 3.9 Fixed pages: `GET /pages` → `{ pages: string[] }`, `GET /pages/{key}`

| Key | From | Shape |
|---|---|---|
| `citizen-affairs` | CMS (v2) | `{ intro: L; channels: { key: "email" \| "hotline" \| "whatsapp" \| "visit"; value: string \| null; note: L }[]; conditions: L[] }`: visible channels only, values checked |
| `faq` | CMS (v2) | `{ items: { id: string \| null; topic: "petitions" \| "media" \| "documents" \| "site"; q: L; a: L }[] }`: in the CMS's order |
| `media-kit` | CMS (v2) | `{ intro: L; usage: L; blocks: { id; title: L; text: L; files: { name; kind; size: string \| null; url }[] }[]; contact: { email; phone; note: L } }`: public files only (at most 6 per block); unresolvable ones left out |
| `accessibility` | CMS (v2) | `{ commitment: L; supports: L[]; limitations: L[]; reviewed: string \| null }` |
| `biography` | CMS (the approved person set in this repo's `settings.json`) | `{ name: L; title: L \| null; portrait: Image \| null; website; bio: L; entries: { title: L; body: L; start; end; startYear: number; endYear: number \| null }[] }`: newest first |
| any other (`about`, `privacy`, `structure`, `gov-links`…) | a file in this repo | `{ title: L; body: Record<Lang, Doc \| null>; items?: … }` |

Every page also has `key` and `source: "cms" | "file"`. Unpublished or unknown: `404`.

### 3.10 `GET /albums`, `GET /downloads` (files in this repo)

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

## 5. Out of scope here

- **Forms**: designed in [forms-design.md](forms-design.md), waiting for the CMS owner (where to store).
- **Search**: built into the site from `/content` at build time.
- **Statistics**: Cloudflare Web Analytics.

## 6. Open points and decisions

1. **Media library pictures**: the `public_site_media` view and `SITE_MEDIA_BASE_URL` are not on the live
   server yet (README, DevOps checklist). Until then media ids → `null`.
2. **Facebook reels and `watch/?v=`**: off by default (owner not checkable from the address). The CMS
   accepts `/reel/`, `/<page>/videos/`, `/watch/?v=`, `/share/v|r/` and `fb.watch`; this API serves only
   the office page's `/videos/` links, plus reels and `watch/?v=` if the team switches
   `SITE_FACEBOOK_REELS=true`. `fb.watch` and share links stay refused. `SITE_FACEBOOK_PAGES` lists the
   office's page handle(s).
3. **Live columns not in the `cms-backend` repo yet**: `content_items.photos_json` (C100),
   `media_videos.length`/`platform` (C101) and `media_assets.w`/`h` exist on the live database but not
   in the repo's migrations; their types are taken from the CMS owner's note. TikTok/Threads (C102), a
   decision's `kind` and URLs in `files_json` are still not stored.
4. **Slugs**: one slug per item (here) vs per-language slugs (CMS C79 redirects).
5. Pages kept as files here: the exact fields of `about`, `structure`, `gov-links`, `privacy`.
6. Category pages: links to a category have `href: null` until the site has category pages.

## 7. Answers for the CMS owner

- **Body**: Tiptap JSON, never HTML; nodes and marks as in §2.1. The CMS's own cleaner keeps
  `http://` links and lets `//host` and `/\host` addresses through; this API drops them.
- **Deploy hook**: the CMS already calls it on publish, withdraw, scheduled publish, expiry, translation
  approval, and when menus, homepage, committees, programme, info pages, SEO, redirects and settings are
  published. It does **not** call it when an editor changes an already published item, and its 15-second
  coalescing drops a trigger that comes within 15 s of another. This backend's rebuild watcher covers both
  (one build after a minute of quiet, at most every 10 minutes).
- **Base URL and Swagger**: `https://<api-host>/api/v1`; OpenAPI file `docs/openapi.yaml`.
- **File limits** for petitions: [forms-design.md](forms-design.md).
- **Requests**: run `site:grants-sql` (grants, or views on shared cPanel) on the live database, which
  creates `public_site_settings` and `public_site_media`; send `AWS_URL`; push the migrations for
  `photos_json`, `length`, `platform`, `w`/`h`; `kind` for decisions; URLs in `files_json`; C102.
- **Two deploy hooks**: if both the CMS and this backend call the Cloudflare hook, one publish can start
  two builds. Recommended: keep only this backend's watcher (it covers edits the CMS doesn't signal).

## 8. Notes for the frontend developer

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
- **Rich text**: render `Doc` with an allowlist, never as HTML; plain strings as text.
- **Redirects**: whatever writes `public/_redirects` must refuse `//…` and `/\…`.
- **The token**: `PUBLIC_API_BUILD_TOKEN`, a Cloudflare secret, read only in build-time code.
