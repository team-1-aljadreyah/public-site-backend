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
- MariaDB (only MySQL 8.0 is tested).
- Behaviour behind a reverse proxy (all clients would share one rate-limit bucket; see checklist).
- The frontend's future API client (doesn't exist yet): token handling at build time and how
  `_redirects` gets written.
