# Security review — 2026-12-01

An independent review (a separate agent that hadn't seen how the code was written) of the whole
project, followed by fixes. Every fix has a test in `tests/Feature/SecurityReviewTest.php` (named
`F1`…`F10`), `tests/Integration/RealMysqlReadOnlyTest.php` (real MySQL 8.0) or `tests/apache/check.sh`
(real Apache).

## Found and fixed

| # | Severity | Finding | Fix |
|---|---|---|---|
| F1 | Medium | CMS rich text and URLs were passed through as stored: a hostile row could deliver `javascript:` links, `iframe`/`html` nodes, `onerror` attributes, `//evil` menu links, `javascript:` portraits. The CMS's own sanitiser also lets `//host` and `/\host` through. | `PublicApi\Support\Safe`: every body re-sanitised with a node/mark/attribute allowlist, depth and size caps; links only `https://host`, `mailto:` or a site path that isn't `//…`/`/\…`; image sources likewise; menu sections from a fixed list; `art`/`portrait`/category ids must be plain names; `platform` from a fixed list; people `website` https only. |
| F2 | Medium | `redirects.json` accepted `//evil` and `/\evil` (open redirect via the site's `_redirects`); page bodies weren't checked; content files were served without being validated. | Strict rules for every URL field; page bodies must be Tiptap docs and are sanitised when served; every file is validated again when served and refused if invalid (the build fails); files over 2 MB refused; CI runs `site:check-content`. |
| F3 | Medium | Rate-limit keys per full IPv6 address (unlimited buckets per /64); expired limiter files never pruned (inode quota on cPanel); every unauthenticated `/health` opened a CMS DB connection. | Clients keyed by IPv4 or IPv6 /64; `site:prune-cache` hourly; `/health` caches its DB check 30 s; DB user created `WITH MAX_USER_CONNECTIONS 5`. |
| F4 | Medium (if misdeployed) | Nothing protected `.env`, `.git`, `storage/` (logs, deploy state), `vendor/`, `content/` if the whole project landed in `public_html`; `APP_DEBUG=true` from a dev `.env` would show traces. Also found while fixing: Laravel's stock trailing-slash rule in `public/.htaccess` redirects `//evil.example/` to `//evil.example` (open redirect). | Root `.htaccess` sends everything to `public/` and denies dotfiles/code folders; hardened `public/.htaccess` (dotfiles denied, no indexes, no `X-Powered-By`, trailing-slash redirect removed); deny-all `.htaccess` in `storage/` and `content/`; debug forced off when `APP_ENV=production`. Verified on real Apache, both layouts, with a secret marker that never leaks. |
| F5 | Low–Medium | `site:grants-sql` granted unused columns, including private media storage locations (`bucket`, `object_key`, `original_filename`); no connection cap; placeholder password `CHANGE_ME`; README claimed people email wasn't readable (it is, inside the approved snapshot). | Grants trimmed to exactly what is queried (proved by an integration test running every endpoint and the watcher with only those grants); `MAX_USER_CONNECTIONS 5`, optional `REQUIRE SSL`; random 32-char password generated (or `--password`, ≥ 16 chars); input to the command validated; README corrected. |
| F6 | Low | Every request loaded all visible content with all bodies, so a build cost O(N²) and lists had no size cap. | Light slug/sort index; lists load only their page without bodies; detail loads one item; `/content` and `/videos` paged at 200. |
| F7 | Low | `?type[]=news` caused a 500 (array to string). | All list query parameters validated (`422`), unknown parameters refused, `page` bounded. |
| F8 | Low | `withoutOverlapping()` lock lasts 24 h (a killed cron run could stop rebuilds for a day); private media edits triggered rebuilds. | Lock expires after 10 min; fingerprint only covers public media. |
| F9 | Low/Info | `X-Powered-By` sent; no CSP/HSTS; `429` lost `Retry-After`; `400` had no `code`; `405`, `OPTIONS` and paths outside `/api/v1` bypassed the limiter; `401` vs `404` revealed the route list. | `Content-Security-Policy: default-src 'none'…`, HSTS, CORP, `X-Powered-By` removed; `Retry-After` and `Allow` kept; every HTTP error in the API shape; one global gate counts every request without the token (any path, any method) and allows only GET/HEAD; unknown paths are `401` without the token. |
| F10 | Info | `composer.json` allowed PHP 8.3 (code needs 8.4); `composer` scripts ran `migrate` against the only (CMS) connection; any 32+ char token accepted. | PHP `^8.4`; migrate scripts removed; tokens with fewer than 8 distinct characters are ignored (fails closed). |

Also done at your request in the same round: the build token is required on every endpoint except
`/health`; requests without a valid token (health, failed attempts, unknown paths) share a low
per-client limit (30/min) that never affects the build.

## Checked and found OK

- `composer audit`: no advisories (also run in CI).
- Git history (all commits, all branches): no `.env`, `APP_KEY`, hook URL, DB password or real token.
  The only token-like value is the documented test sample in `tests/Pest.php`.
- SQL injection: every query uses bound parameters; the only raw SQL is a constant `orderByRaw`;
  route parameters are constrained by patterns.
- Secrets never in responses or logs (forced errors, DB down, bad JSON, huge inputs); token compared in
  constant time; `X-Forwarded-For`/`CF-Connecting-IP` not trusted.
- Routes: exactly the 12 intended GET/HEAD routes; no `/up`, `/storage/*`, `/sanctum/*`, `/_ignition`.
- No CORS headers, even on preflight. Regexes are linear (no ReDoS). Video embeds are rebuilt from the
  Rumble id only. The rebuild hook has no HTTP path at all.

## Audit 2026-12-06 (Cloudflare security-audit skill, quick run) and fixes

Leads, deferred units and hardening notes of that run, as fixed here (tests: `tests/Feature/AuditFixesTest.php`
and the "security audit fixes" block of `tests/Feature/FormsTest.php`):

- **Bad dates never fail a request or a build.** `Text::iso`, `Text::date` and `Fields::dateOrNull` check
  the shape and `checkdate` and catch parse errors: a bad `until` is `null`, the announcements, content
  list and sitemap still answer 200.
- **Per-phone / per-e-mail limits can't lock a citizen out.** Keyed on value + IP (or /64), reserved
  before the forward and given back if it fails, so only forms the CMS accepted count. Turnstile is on by
  default (missing or misspelt setting = on).
- **Newsletter enumeration.** Sign-up answers `202 pending` for every CMS answer below 500 (422 duplicate,
  429, …) and when our own per-address limit is reached; only a CMS failure is 502.
- **Rate-limit race.** Check and count run under a cache lock (`Limiter`), also for the global
  untrusted-request limit; tested with 12 parallel processes on the file cache (exactly 3 of 12 pass).
- **PDF check.** `#xx` name escapes decoded; `/ObjStm`, `/Encrypt` and non-Flate compressed streams
  refused (pictures excepted); Flate streams inflated (bounded) and checked; `/OpenAction /URI
  /SubmitForm /GoToR /GoToE /ImportData` added to the refused names.
- **Fail closed on schema detection.** A failing `CmsFeatures` check is `503 CMS_UNAVAILABLE`, never
  "feature off" (which could have put noindex items in the sitemap).
- **Separate secrets.** `FORMS_LIMITER_KEY` (≥ 32 characters) for limiter and idempotency hashes, never
  `APP_KEY`; the intake key and limiter key are refused when weak (fewer than 10 different characters) or
  equal to another secret (APP_KEY, build token, intake, limiter, Turnstile). Nonce: 128 bits from
  `random_bytes`, new per request. Without a valid limiter key the forms answer 503.
- **Deploy state** written atomically (temp file + rename); a corrupt file forces a rebuild. At most
  `DEPLOY_MAX_PER_DAY` (48) hook calls per UTC day; `--force` still works.
- **Safe defaults**: `CACHE_STORE=file`, `LOG_LEVEL=warning`, debug only with `APP_ENV=local` and
  `APP_DEBUG=true`. CI actions pinned to commit SHAs.
- **Resubmits**: optional `Idempotency-Key`; one forward per key, the reference remembered 24 h (only the
  reference); the key goes to the CMS in the signed payload.
- **Private attachments** are left out completely (no name or size). Sitemap: committee slugs checked,
  XML-invalid characters stripped. Facebook allowlist only from `SITE_FACEBOOK_PAGES` (the CMS social
  menu no longer widens it). `/public/settings`: active categories only, tags on public items only.
- **Body HTML**: every attribute double-quoted and escaped, U+00A0/U+000B/U+000C/U+FEFF/U+2028/U+2029/U+0085/U+200B
  removed from attribute values and URLs; checked against a strict tag parser and the site's own regex.
- **Redirects**: `from` must be a plain path that isn't `/`, a language root or a real page (petitions,
  contact, sections, info and content pages); no `*`, `:name`, query, `//`, `\`, `..` (also %-encoded);
  `to` a plain site path or https to the site's host / `SITE_REDIRECT_HOSTS`; `from` ≠ `to`.
- **Slugs** match `^[a-z0-9-]{1,100}$` (no leading, trailing or double hyphens). **No 3xx**: any redirect
  becomes 404 (`SecurityHeaders`), `DirectorySlash Off` in both `.htaccess` (checked by `tests/apache/check.sh`).
- **Not changed yet**: committees and programme files ignoring the parent `published_at` (waiting for the
  CMS owner's answer on what withdraw does).

## Audit run 2 (2026-12-06, standard profile) and fixes

No confirmed finding; five leads needed deployment facts. All five are now closed in code, plus the
hardening notes (tests: `tests/Feature/AuditRun2Test.php` and the "run 2" block of `tests/Feature/FormsTest.php`):

- **Deploy-hook cap**: the daily count, the attempt and a provisional backoff are saved *before* the hook
  is called; if that save fails the hook is not called (a read-only state folder can't mean a build every
  minute). A corrupt file keeps its count, or counts as "cap reached" when the count is unreadable; the
  pending shape is validated; a failed forced build no longer loses the change (`DeployState::UNKNOWN`);
  `DEPLOY_TIMEOUT` is clamped to 1-30 s; `site:watch-changes` takes a cache lock (manual runs can't race
  cron); the SEO files are written before the hook is called, and a failure there calls nothing.
- **PDF check fails closed**: bare-CR stream framing, an indirect, unreadable or doubled `/Filter`, a
  dictionary out of reach of its `obj`, `/DecodeParms`/`/DP` (predictors), `/F`/`/FFilter`, a `/Length` that
  misses `endstream`, and Flate data that doesn't decode completely (raw deflate, truncated, trailing
  bytes, over the 32 MB budget) are refused. The tests build each of these files (harmless marker names).
- **Client keys**: `::ffff:a.b.c.d`, `::a.b.c.d` and Teredo addresses are keyed by their IPv4.
  **No proxy is trusted by default**, not even loopback: only `TRUSTED_PROXIES` (exact IPs/CIDRs; `*` ignored).
- **/public/videos** lists only videos attached to no content item of any status. In cPanel views mode
  this needs the new `public_site_video_links` view (`site:grants-sql --mode=views`); without it the list
  is empty and `site:check-cms-schema` reports it.
- **Redirects**: any `.` or `..` segment, raw or %-encoded (up to three times), in `from` or `to` (also the
  path of an https target) drops the rule; `/.well-known/`, `/favicon.ico`, `/_headers`, `/_redirects` are reserved.
- **Regexes** end with `\z` (slugs, names, site paths, URLs, Rumble/Facebook links, content-file rules).
  **URLs** refuse control and format characters, backslashes, any Unicode space (`/u`, `\p{Z}`) and ports
  outside 1-65535; `blockedHost` fails closed; the `https` scheme is lowercased.
- **Category and tag slugs** must match `Safe::TAXONOMY_SLUG`: the CMS's own slug form (Unicode letters
  and digits with single hyphens, ≤ 80), because the CMS makes Arabic slugs; `Safe::slug` (Latin only)
  would drop them all.
- **Bad CMS rows**: `Text::str`/`Text::strs` read only scalars from decoded JSON; snapshot slugs must be
  strings; one row that fails is left out and logged (id and error class only) instead of failing every page.
- **Forms**: an `Idempotency-Key` is bound to a keyed hash of the submission (different content: 422
  `reused`); any 2xx is remembered, and a 2xx without a usable reference is `202 received`, never resent;
  quiet newsletter answers that aren't 2xx are logged (401/403 with a hint); unknown fields are one
  `_unknown` key; our middleware runs before `HandleCors`, so preflights are counted and get the headers.
- **Secrets**: `Secrets::all` also covers APP_KEY's previous keys, the deploy hook (and its token) and the
  CMS database password, compares trimmed, base64 and decoded forms, and the build token gets the same
  weak/reuse checks.
- **Limits**: 5,000 cues and 1 MB per caption file; CMS JSON over 4 MB isn't decoded.
- **Schema check**: `site:check-cms-schema --require-v3` is part of every deploy (README) and runs hourly
  from the scheduler (logs an error on failure); `CmsTables::missing()` no longer swallows `getViews()` errors.

## Audit run 4 (2026-12-07, deep profile) and fixes

Report: `~/security-audit-skill/public-site-backend/run-4/`. Tests: `tests/Feature/AuditRun4Test.php`
(each one fails on the code before the fix).

Confirmed findings, all fixed:

- **Captions loaded without bound (medium).** `/public/videos` built the whole library (up to 2000
  videos, captions and transcripts included) before paging; content lists loaded every caption of
  every linked video. 8 heavily captioned videos ran out of PHP's default 128M and would stop every
  site build. Now `/public/videos` pages on ids first (`VideoRepository::libraryIds`) and loads only
  that page; captions are cut in SQL and fetched in chunks, with a budget per request
  (`MAX_CAPTION_BYTES_PER_REQUEST`, `MAX_CUES_PER_REQUEST`; later tracks are null and a warning is
  logged); `Vtt::MAX_BYTES` is 256 KiB (the CMS cap is 200 KB) and the cut never splits a letter.
- **Repeated rich-text marks (low).** One text node with thousands of duplicate bold marks took about
  95 s to render. `Safe::marks` keeps one mark of each type and reads at most 32.
- **Look-alike letters in URL hosts (low).** `[a-z]` under `/iu` matched the Kelvin sign and the long
  s, which browsers turn into "k" and "s" (YouTube hosts got through). Hosts must now be ASCII, checked
  byte by byte.
- **Rebuild never sent while edits keep coming (low).** `max_wait_seconds` is now a hard bound in
  `RebuildWatcher`, also when the content changed since the last tick.

Leads (needs validation) with a fix in our code:

- **JSON bodies decoded before every limit.** Laravel decodes a JSON body when it builds the request,
  before any middleware (about 16x the body size in memory). `public/index.php` now refuses a JSON
  body over 64 KiB first (`App\Http\Support\EarlyBodyGuard`), reading at most that much.
- **PDF check: wrong dictionary for a stream.** A fake "N G obj <<" in a string or comment, or `/F`
  without `/Filter`, made the check skip a compressed stream. The dictionary is now read only after
  the previous object, must hold exactly one object header, and `/F` is refused on every stream.
- **Rate limiter held workers.** A client already over its limit is refused without waiting for the
  lock; lock retries are 5-25 ms (jittered) instead of a fixed 250 ms, for at most 2 s.
- **Cache lock folders never pruned.** `site:prune-cache` now also cleans `cache.stores.file.lock_path`.

Leads left open (they depend on facts outside this repo; see the run-4 NEEDS-VALIDATION.md):

- **Rate-limit files per IPv6 /64:** inode headroom on the host. A store with eviction (APCu/Redis)
  would remove it.
- **One oversized CMS JSON value:** stops the watcher's sitemap build, and with it every rebuild.
  Depends on whether the CMS stores such a value and on the CLI memory limit.
- **Newsletter subscribe timing:** may show whether an address is already confirmed. It depends on
  CMS SMTP latency; the fix belongs in the CMS (answer before sending mail).

## Audit run 6 (2026-12-08, deep profile) and fixes

Report: `~/security-audit-skill/public-site-backend/run-6/`. Tests: `tests/Feature/AuditRun6Test.php`
(each fix has tests that fail on the code before it).

Confirmed findings, both fixed:

- **Private CMS download URLs in pictures (low).** The https picture checks looked only at URL syntax,
  so a CMS editor could put the CMS's logged-in `/api/v1/media/{id}/download` address (or any other host)
  into a cover, body image, portrait, committee art, attachment or sitemap image. `Safe::mediaUrl` now
  allows only `SITE_MEDIA_BASE_URL/public/…` (same host and port, no `private` or `download` segment, no
  dot segments or double encoding, no query or fragment), and every picture and file sink uses it
  (`Media::ref`, `Safe::doc` and `Html::image` bodies, `ContentRepository::files`, the sitemap images).
  While `SITE_MEDIA_BASE_URL` is unset no https picture is served.
- **`site:prune-cache` ran out of memory (low).** `File::allFiles()` held one object per cache file
  (about 56 MB for 6000 files), so enough anonymous clients made every hourly run fail. The folder is
  now walked as a stream and deleted as it goes; a failed run is logged.

Leads (needs validation) fixed in our code:

- **Arabic-only edits never rebuilt the site.** The rebuild fingerprint skipped the Arabic original. It
  now hashes the Arabic row's text (title, summary, SEO fields, body) and its `updated_at`.
- **Attachment with a stale public URL.** With a `mediaId`, only the public-media view's URL is used, so
  a file made private after it was attached is left out.
- **Caption text could rebuild a tag.** `Vtt::plain` removed control characters after `strip_tags`, so
  `<`, TAB, `img …>` became a live tag. Control characters now go before each `strip_tags`, and any
  `<` or `>` left is removed.
- **Translation snapshots for any non-approved status.** Only `draft`, `review` and `missing` (the CMS's
  re-edit states, C90) may show the last approved snapshot; any other status shows nothing.
- **`/health` database check.** Runs one at a time behind a cache lock; the CMS connection gives up
  after `CMS_DB_CONNECT_TIMEOUT` seconds (default 5).

Leads left open:

- **Per-phone / per-e-mail limit per sender IP:** the cms-backend audit (run 5) found the intake sends
  no SMS or e-mail to the number or address in a form, so there is nobody to flood. A value-only cap
  would let anyone block a citizen's phone from filing, so it was not added.
- **Facebook video id not bound to the office page:** whether Facebook plays another page's video under
  the office page's URL is Facebook behaviour, and the owner is not recorded by the CMS. It needs the
  CMS to store the verified page id (oEmbed) before we can check it.

Dependencies: `laravel/tinker` (and with it `psy/psysh`), `fakerphp/faker`, `laravel/pail` and
`pestphp/pest-plugin-laravel` removed: none was used. `site:check-cms-schema` now checks that the CMS
session is read-only (the README check that used tinker).

## cms-backend audit run 3: leads decided by our read path (2026-12-07)

Tests: `tests/Feature/CmsLeadsTest.php` and two newsletter tests in `tests/Feature/FormsTest.php`.

- **N7, homepage and menus pointing at unpublished content:** already safe. Homepage picks, slides,
  content links and menu items (nested too) resolve only through the public index (status
  `published`, inside publish/expire). Now tested with draft, review, withdrawn, scheduled and expired items.
- **N4, raw Rumble URL:** the stored page link is no longer passed through. `VideoLink::rumble`
  rebuilds `https://rumble.com/<path>` from the checked path. Userinfo, backslashes, a query or a
  fragment fall back to the embed address.
- **N5, raw VTT:** cue text is plain text only (`Vtt::plain`): tags removed, entities decoded, then
  tags removed again, control characters dropped. STYLE, NOTE and REGION blocks and the header text
  were already skipped.
- **N1, repeated confirmation e-mails:** the per-address limit was keyed on address + client IP, so
  many IPs could each ask once. A per-address limit with no IP in the key now applies too: one e-mail
  per 10 minutes and 3 a day (`FormsController::ADDRESS_LIMITS`), also with Turnstile off. It's given
  back if the CMS can't be reached. The visitor always gets the same 202.
- **Redirects:** checked again and tested with smuggled line breaks, other hosts, `//`, `/\`,
  userinfo, http, `javascript:`, wildcards, placeholders, real pages, encoded dot segments and status
  200. The on-site query check now ends with `\z`.

## Left for others

**DevOps** (README "DevOps checklist"): confirm MySQL 8.0 in production; create the user from
`site:grants-sql`; document root = `public/`; `APP_ENV=production`, `chmod 600 .env`, no `.git`
upload; `expose_php = Off`; `AllowOverride All` with `mod_rewrite`/`mod_headers`; run the outside
`curl` checks; if a reverse proxy sits in front, configure trusted proxies or rate-limit at the proxy;
set and rotate the build token as documented.

**CMS owner** (`cms-backend`, not changed): `app/Modules/Content/Services/RichTextSanitizer.php`
`safeHref` and `safeSrc` accept `//host` and `/\host`; `PeopleController` lets `portrait` be any
string up to 255 characters; `MediaService` stores private files' bucket/key alongside public ones in
`media_assets` (we no longer read those columns).

**Frontend** (`project-minsiter-`, not changed; there is no raw-HTML rendering today, all data is
still hard-coded): see the list in the final report of this review round, repeated in the
hand-over message.

## Not checked

- Real cPanel/LiteSpeed behaviour and the production `php.ini` (Apache was tested in Docker).
- MariaDB: not supported (decision 2026-12-06: MySQL 8.0+ only). `site:check-cms-schema` fails on any
  other server, naming it; the running API logs a warning. The live server's engine is still to be
  confirmed by DevOps (the CMS owner reported MariaDB 10.11.20).
- Behaviour behind a reverse proxy (all clients would share one rate-limit bucket; see checklist).
- The frontend's future API client (doesn't exist yet): token handling at build time and how
  `_redirects` gets written.

## Newsletter removed (2026-12-08)

The public site and the CMS frontend dropped the newsletter, so this API no longer offers it:

- `POST /public/newsletter/subscribe`, `/confirm` and `/unsubscribe` are gone. They are no longer
  form paths, so they get no CORS, and a POST to them answers `405` like any other read path.
- Nothing is forwarded to `/internal/intake/newsletter` any more (`Intake::KINDS` is contact and
  petition only). The quiet "always 202" intake mode, the per-address limit (`withGlobalValueLimit`)
  and the newsletter Turnstile action went with it.
- The homepage never sends a `newsletter` block, even an enabled one, so the site can't show a
  sign-up box with nowhere to post.
- `robots.txt` no longer lists the newsletter pages, and `/newsletter` is no longer a reserved path
  for CMS redirects.

The N1 finding (repeated confirmation e-mails) no longer applies: no confirmation e-mail can be
triggered through this API.
