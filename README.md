# Public Site Backend

The API of the public website (`project-minsiter-`, a static Next.js export on Cloudflare Pages):

- **Read endpoints** (`GET /api/v1/public/…`), called **at build time, from Cloudflare's build
  servers**, with a build token. No browser calls them (no CORS).
- **Forms** (`POST /api/v1/public/contact-messages`, `petitions`), called from
  visitors' browsers (CORS for the site only). Each submission is checked (fields, Turnstile, limits)
  and **forwarded, signed, to the CMS's intake**; this app stores no submission, file or personal
  data, and never writes to the CMS database.

It reads from two places:

- **The CMS database** (`cms-backend`'s MySQL), through a user that can only `SELECT`.
- **JSON files in `content/`** for what the CMS doesn't manage: albums, downloads, a few fixed pages
  and one setting (`docs/content-files.md`). Settings, SEO, redirects, programme and the citizen/FAQ/
  media-kit/accessibility pages come from the CMS since its v2 upgrade.

It reads both CMS schemas: the original ("v1") and the 2026-12-01 upgrade ("v2"). Each v2 feature
switches on when its tables/columns are readable (`App\Modules\Cms\CmsFeatures`);
`php artisan site:check-cms-schema` says which schema it sees.

It also runs a **rebuild watcher**: every minute it checks whether anything public changed and
calls the Cloudflare Pages deploy hook once the changes settle.

Laravel 13, PHP 8.4+, cPanel (no daemons, no Node, no Redis). The CMS database is **MySQL 8.0**
(cms-backend: `DB_CONNECTION=mysql`, README "MySQL 8+", `cms:export-sql` targets 8.0.36);
the read-only setup is tested against `mysql:8.0` (8.0.46).

## Setup (local)

```bash
cp .env.example .env          # then set APP_ENV=local, APP_DEBUG=true, the CMS_DB_* values
composer install
php artisan key:generate
php artisan site:check-cms-schema   # can we read everything we need?
php artisan serve --port=8001       # http://localhost:8001/api/v1/health
```

There are no migrations: this app has no database of its own.

## Commands

| Command | What it does |
|---|---|
| `php artisan site:watch-changes` | One watcher run (cron runs it every minute). `--force` sends a rebuild now. |
| `php artisan site:check-content` | Validates every file in `content/`. Run before merging a content change. |
| `php artisan site:check-cms-schema --require-v3` | Checks the server (MySQL 8.0+) and every CMS table/column/view we read. **Part of every deploy** (after `composer install`; stop the deploy if it fails) and run after each CMS release; the scheduler also runs it hourly and logs an error when it fails. |
| `php artisan site:grants-sql` | Prints the SQL that creates the read-only MySQL user, with a new random password (for DevOps). |
| `php artisan site:prune-cache` | Deletes expired rate-limit/cache files (cron runs it hourly). |
| `tests/apache/check.sh` | Checks the `.htaccess` files on real Apache in Docker, in both layouts (document root `public/`, and the whole project as document root). |
| `php vendor/bin/pest` | Tests (SQLite in memory, a copy of the CMS tables in `tests/Support/CmsSchema.php`). `CMS_TEST_SCHEMA=v1` runs them against the original CMS schema (default `v2`). The MySQL tests are skipped unless `MYSQL_IT_HOST` is set. Run all four: SQLite and MySQL, each with `v1` and `v2`. |
| `php vendor/bin/pint` | Code style. |

## Database access (DevOps)

The app must never use the CMS's own MySQL user. Create a separate one:

```bash
php artisan site:grants-sql --user=public_site_ro --host=localhost --database=cms_government   # --schema=v1 for a CMS not yet upgraded
# --schema=v4 once the CMS has per-language video titles (media_video_translations): adds the public_site_video_texts view
```

This prints `CREATE USER … WITH MAX_USER_CONNECTIONS 5` (add `--require-ssl` if the database is on
another server) with a newly generated password, plus **column-level** `GRANT SELECT` statements for
exactly the columns the code queries (`app/Modules/Cms/CmsTables.php`; an integration test runs every
endpoint and the watcher with only these grants). Not readable at all: users, sessions, roles, audit
log, petitions, SMS, comments, versions, the people columns email/website/portrait/return note/status,
where media files are stored (disk, bucket, object key, file name), and **`cms_settings`** (its
`secret_encrypted` column is the SMTP password, its `email` group the SMTP host and user). For settings,
the v2 output also creates a view, `public_site_settings`, with only the groups the site shows
(`identity, contact, languages, maintenance`), and grants only that view. The view runs with the rights
of the admin who creates it, so run the SQL as a MySQL admin. Every connection also starts with
`SET SESSION TRANSACTION READ ONLY`, and `App\Support\Cms\CmsModel` refuses to save or delete.

Two limits of column grants, by design:
- **Rows aren't filtered.** Draft rows of the granted tables are readable by this user; what is
  public is decided in code (`PublicVisibility`), which every query goes through.
- **People's approved snapshot** (`approved_snapshot_json`) is the CMS's public record of a person and
  also contains their email and website. The API never returns the email.

Because grants are per column, **always select explicit columns** (no `select *`).

The statements use MySQL 8.0 syntax (`CREATE USER … IDENTIFIED BY`, column-level `GRANT SELECT (…)`,
`SET SESSION TRANSACTION READ ONLY` → `@@session.transaction_read_only = 1`).
`tests/Integration/RealMysqlReadOnlyTest.php` proves on a real MySQL 8 server that writes and DDL fail
(error 1142, or 1792 from the read-only session), private tables/columns can't be read, and the
read-only session blocks writes on its own even for a user with write grants. Run it with:

```bash
docker run -d --name public-site-mysql8 -p 127.0.0.1:33068:3306 \
  -e MYSQL_ROOT_PASSWORD=root-local-only --tmpfs /var/lib/mysql mysql:8.0
MYSQL_IT_HOST=127.0.0.1 MYSQL_IT_PORT=33068 MYSQL_IT_PASSWORD=root-local-only php vendor/bin/pest
```

## DevOps checklist

- [ ] **Required before the first deploy:** run `SELECT VERSION();` on the live CMS database and confirm
      it is **MySQL 8.0 or newer**. This app supports MySQL 8.0+ only; **MariaDB is not supported**. The CMS
      owner earlier reported MariaDB 10.11.20 on the live server, so check this first.
      `php artisan site:check-cms-schema` fails with a message naming the server it found if it isn't
      MySQL 8.0+; the running API keeps working but logs a warning naming the server (at most once an
      hour). Don't go live until this step passes.
- [ ] **Pick the setup that fits the hosting** (`php artisan site:grants-sql --help`):
  - **Own server / root access** (`--mode=grants`, default): a MySQL admin creates the read-only user with
    column-level grants, the settings view and the public-media view. Host `localhost` if this app runs
    on the same server.
  - **Shared cPanel** (`--mode=views --views-database=<account>_publicsite`): cPanel accounts can't
    `CREATE USER` or `GRANT` by SQL. Instead: create a second database in cPanel and add the CMS's
    database user to it; run the printed `CREATE VIEW` statements in phpMyAdmin **as the CMS's user**;
    create a new cPanel user for this app and add it to the second database **only**, with **SELECT
    only**. Each view holds only the columns we read and only public rows (no drafts, no private
    media, 4 settings groups). Tested on MySQL 8 by `RealMysqlReadOnlyTest` (cPanel-style privileges).
  - Either way: **re-run `site:grants-sql` after every update of this app** (new columns need new
    grants or views; `site:check-cms-schema` says which are missing).
- [ ] As the app: the CMS session is read-only (`php artisan site:check-cms-schema` prints
      "CMS database session: read-only." and fails otherwise).
- [ ] `php artisan site:check-cms-schema --require-v3` passes on the server. It prints the schema level
      (v1 original, v2 = 2026-12-01 upgrade, v3 = the live CMS with albums, video length/platform, image
      sizes and the media view) and lists any feature that is off.
- [ ] **Video titles** (both setups create the `public_site_videos` view): public videos' names only
      (`original_filename` of `kind = 'video'`, `visibility = 'public'`); never other files' names.
      Without it, videos come back with `title.ar = null`.
- [ ] **Video links** (shared cPanel setup only, `--mode=views`, which creates `public_site_video_links`):
      the `video_id` of every content item, any status, and nothing else. `/public/videos` needs it to
      leave out videos of draft or scheduled items; without it the list is empty (fail closed) and
      `site:check-cms-schema` reports it missing. Re-run `site:grants-sql --mode=views` after updating.
- [ ] **Public media** (both setups create the `public_site_media` view): in the server's `.env`
      (never committed) set `SITE_MEDIA_BASE_URL=https://storage.ama8.uk`, the CMS's public media
      address (its `AWS_URL`, no path; a trailing `/` is ignored), then `php artisan config:cache`. Without
      it **every** picture and file comes back `null`: media library ids, and https pictures too, which
      are served only from `SITE_MEDIA_BASE_URL/public/…`. If the CMS's `AWS_URL` ever changes, change this
      too. Check once after deploy: open a published item's picture in the CMS media library and copy its
      URL; `GET /api/v1/public/content/{slug}` (with the build token) must return exactly the same URL as
      `cover.src` (e.g. `https://storage.ama8.uk/public/2026/12/<uuid>.jpg`; the CMS builds it as
      `AWS_URL/<object_key>`, and so do we). The view has only public, non-video files whose
      key starts with `public/`; their size comes from `w`/`h` (fallback: `dims`, e.g. `2048x1376`):

      ```sql
      CREATE OR REPLACE ALGORITHM=MERGE SQL SECURITY DEFINER VIEW `cms_government`.`public_site_media` AS
      SELECT `id`, `kind`, `object_key` AS `storage_key`,
             COALESCE(`w`, CAST(NULLIF(SUBSTRING_INDEX(REPLACE(`dims`, '×', 'x'), 'x',  1), '') AS UNSIGNED)) AS `width`,
             COALESCE(`h`, CAST(NULLIF(SUBSTRING_INDEX(REPLACE(`dims`, '×', 'x'), 'x', -1), '') AS UNSIGNED)) AS `height`,
             `original_filename` AS `name`, `size_label` AS `size`, `updated_at`
      FROM `cms_government`.`media_assets`
      WHERE `visibility` = 'public' AND `kind` <> 'video' AND `object_key` IS NOT NULL AND `object_key` LIKE 'public/%';
      ```
- [ ] Set `CLOUDFLARE_PAGES_DEPLOY_HOOK` (the URL Cloudflare shows when the hook is created; only
      `https://api.cloudflare.com/client/v4/pages/webhooks/deploy_hooks/<id>` is accepted, anything else is
      never called and `site:watch-changes` warns), `php artisan config:clear`, add the cron line below
      (Windows: a Task Scheduler job running `php artisan schedule:run` every minute), run
      `php artisan site:watch-changes` once (`initialized`). Keep the hook URL private (anyone with it can
      start builds); if it leaks, delete it in Cloudflare and create a new one. Only this backend should
      call it: if the CMS calls it too, one change can start two builds.
- [ ] Point the API subdomain's document root at `public/`; keep `.env`, `storage/`, `vendor/` outside `public_html`.
      (If the whole project does end up in the web root, the root `.htaccess` sends everything to
      `public/` and denies the rest: `tests/apache/check.sh` proves both layouts. Don't rely on it.)
- [ ] `.env` has `APP_ENV=production` and `APP_DEBUG=false` (debug is forced off in production anyway),
      `LOG_LEVEL=warning`, and is `chmod 600`. Never upload a developer's `.env` or the `.git` folder.
      `storage/` and `bootstrap/cache/` writable by the PHP user only (`chmod -R 750`).
- [ ] PHP: `expose_php = Off` (MultiPHP INI Editor). Apache/LiteSpeed with `AllowOverride All` for the
      project, `mod_rewrite` and `mod_headers` on.
- [ ] From outside, these must all be `403` or `404`: `/.env`, `/.git/config`, `/composer.json`,
      `/storage/logs/laravel.log`, `/storage/app/private/deploy-state.json`, `/content/settings.json`,
      and `curl -sI https://<api-host>/api/v1/health` shows no `X-Powered-By`.
- [ ] If a reverse proxy (Cloudflare proxy, LiteSpeed/nginx in front) sits before PHP, every client has
      the proxy's IP and shares one rate-limit bucket. Then either set `TRUSTED_PROXIES` to that proxy's
      exact addresses (comma-separated IPs or CIDR ranges), or add a rate-limit rule at the proxy
      (e.g. a Cloudflare rate-limiting rule on `/api/v1/*` for requests without `X-Build-Token`).
      `TRUSTED_PROXIES` is empty by default: no proxy is trusted, not even `127.0.0.1` (on shared
      hosting any local process could otherwise pick its own client IP). Never set it to `*`.
- [ ] **The API host must be reachable from Cloudflare's build servers**, not only from the office or
      the public site: a public DNS name, port 443, a valid TLS certificate, and nothing that blocks
      unknown or changing IPs (cPanel IP allowlists, `.htaccess` deny rules, Cloudflare Access,
      ModSecurity/Imunify360 bot rules, country blocks). Build servers' IPs can't be allowlisted.
      If the API host is proxied by Cloudflare, make sure Bot Fight Mode, "Under Attack" mode and
      challenge rules don't apply to `/api/v1/*`: a build can't solve a challenge.
      Test from outside the office network: `curl -sS https://<api-host>/api/v1/health` → `{"ok":true}`.
- [ ] Generate the build token (`openssl rand -hex 32`, at least 32 characters) and set the same value
      as `PUBLIC_API_BUILD_TOKEN` in this app's `.env` and as a **secret** (not a plain variable, never
      `NEXT_PUBLIC_`) in the Cloudflare Pages project, with `NEXT_PUBLIC_API_URL=https://<api-host>/api/v1` (public on purpose: the forms need it in the browser).
      Check: `curl -sS -H "X-Build-Token: <token>" https://<api-host>/api/v1/public/settings` → `200`, and without
      the header → `401`. **Rotating it** (e.g. when someone leaves, or once a year): set the new value in
      Cloudflare first, then in `.env`, then `php artisan config:clear`, then trigger a build to confirm.
      A build that runs between the two steps fails with `401` and can simply be retried.
- [ ] **Forms** (they answer `503 "Not available yet"` until this is done): `FORMS_INTAKE_URL` (the CMS's
      base URL, https) and `FORMS_INTAKE_KEY` (≥ 32 characters, `openssl rand -hex 32`, given to the CMS
      owner by a private channel, never in the site); Turnstile: `FORMS_TURNSTILE_ENABLED=false` turns it off
      (then no secret is needed; the origin check and the per-IP/phone/e-mail limits remain), otherwise
      `TURNSTILE_SECRET_KEY` (Cloudflare → Turnstile;
      the **site** key goes to the frontend as `NEXT_PUBLIC_TURNSTILE_SITE_KEY`, with the site's
      hostname(s) in the widget); `FORMS_ALLOWED_ORIGINS=https://mp.ama8.uk` (add the final domain,
      comma-separated, when it exists). Give the CMS owner this server's outgoing IP for the intake's
      allowlist. Contract: `docs/intake-contract.md`.
- [ ] PHP limits for petitions (MultiPHP INI Editor): `upload_max_filesize = 5M`, `post_max_size = 16M`,
      `max_file_uploads = 5` or more, `file_uploads = On`. Uploads live only in PHP's temp folder for the
      request; nothing is kept. The per-IP form limits need the real client IP (see the proxy item above).
- [ ] Facebook videos: only the office's own page's videos are served. Set `SITE_FACEBOOK_PAGES`
      (comma-separated handles or page numbers, e.g. the page's number if its video links use it); empty =
      no Facebook videos. The CMS's social menu does not add pages (editors can't widen the allowlist). Leave `SITE_FACEBOOK_REELS=false` unless the team decides to accept reel
      links (a reel address doesn't say which page it belongs to).
- [ ] Set `biographyPersonCode` in `content/settings.json` (by pull request) to the CMS code (`P-…`) of the
      person whose approved record is the biography page.
- [ ] When loading data by hand with the `mysql` client, pass `--default-character-set=utf8mb4`
      (the client can default to latin1 and double-encode Arabic; the app's own connection is always utf8mb4).

Nothing in `content/` is trusted either: the API re-checks every file when serving it and refuses
invalid ones (the build then fails instead of publishing them). CI runs `site:check-content` on every
pull request (`.github/workflows/ci.yml`).

## Rebuilds (DevOps)

cPanel cron, every minute:

```bash
* * * * * cd /home/ACCOUNT/apps/public-site-backend && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
```

Every deploy of this app ends with these steps, in this order; stop if one fails:

```bash
composer install --no-dev --optimize-autoloader
php artisan config:cache
php artisan site:check-cms-schema --require-v3   # MySQL 8.0+, every table/column/view we read
php artisan site:check-content
```

The scheduler (same cron) also runs `site:check-cms-schema --require-v3` every hour and logs an
error to `storage/logs/laravel.log` when it fails.

Set `CLOUDFLARE_PAGES_DEPLOY_HOOK` in `.env` (secret, never logged or returned). The watcher:

- hashes everything the site would show **now** (`app/Modules/Deploy/ChangeFingerprint.php`),
  including time-based visibility (publish/expire times, homepage block dates) and `content/` files;
- waits until nothing has changed for `DEPLOY_QUIET_SECONDS` (60), but never longer than
  `DEPLOY_MAX_WAIT_SECONDS` (600), then calls the hook once;
- remembers what it sent in `storage/app/private/deploy-state.json`, so a change made during a
  build starts a new build instead of being lost; retries failures with backoff (2, 4, 8… up to 30 min).

The CMS also calls the same hook on publish, menu/homepage/committee publish and its own schedule.
Those calls can't be changed, so some changes cause two builds. That's harmless, only slower.

## Why this exists alongside the CMS (gaps it covers)

Read from `cms-backend` (v1 on 2026-12-01, v2 `04099b0` on 2026-12-02); the CMS can't be changed, so this app works around:

| CMS gap | Here |
|---|---|
| No rebuild for: edits to published items, translations dropping to draft, people approvals, taxonomy/tag merges, media alt/video/captions, homepage block dates | Rebuild watcher |
| Coalescing drops a publish within 15 s of another | Watcher never drops a change |
| Slugs optional, per language, Arabic allowed, unique per type only | Normalised in the API (contract) |
| `fields_json` (visit place/party, decision number/kind, announcement level) is free-form | Normalised in the API, unknown → `null` |
| `art`/`portrait` can be a placeholder name, an https URL or a media id (v2) | Name → `art`, checked https URL → `image`, media id → public URL + size through the `public_site_media` view (`null` without it) |
| Re-edited approved translations keep their last approved text only in a snapshot (v2) | Snapshot served, never the draft |
| Settings table mixes public groups with the SMTP password/host (v2) | Only a filtered view is granted |
| Its redirect check accepts `//host` (v2) | Bad redirects dropped |
| Menus/homepage/committees can point at unpublished content | Filtered by `PublicVisibility` |
| No albums, downloads, some fixed pages, staff e-mail link | `content/` JSON files |

## API

The OpenAPI description is `docs/openapi.yaml` (load it in Swagger UI or editor.swagger.io; the API
itself serves no Swagger page). The forms: `docs/backend.md` §5, `docs/forms-design.md`, and the
CMS side `docs/intake-contract.md`.

Every read endpoint requires `X-Build-Token`; unknown paths without it are `401` too (= `PUBLIC_API_BUILD_TOKEN`, at least 32
characters, a Cloudflare build secret on the site side); without a valid one the answer is `401`.
The build is never rate-limited. Everything without a valid token (`/health`, failed attempts,
unknown paths) shares a low per-IP limit (`PUBLIC_API_UNTRUSTED_PER_MINUTE`, default 30), so the
token can't be brute-forced and the server can't be flooded. With no token configured, every
protected endpoint answers `401` (fails closed). Site-side settings and rules:
[docs/backend.md §1.1](docs/backend.md).

Under `/api/v1/public/`, `GET`: `content`, `content/{slug}`, `announcements`, `videos`, `homepage`,
`menus`, `settings`, `committees`, `programme`, `faq`, `citizen-page`, `info-pages`, `info-pages/{page}`,
`people`, `albums`, `downloads`. `POST` (forms): `contact-messages`, `petitions`. Plus `GET /api/v1/health`.
The contract (shapes, rules, slugs): [docs/backend.md](docs/backend.md).

## Layout

```text
app/Modules/Cms/            PublicVisibility (what is public), CmsTables (what we read)
app/Modules/ContentFiles/   content/ loader + validation rules
app/Modules/Deploy/         ChangeFingerprint, RebuildWatcher, DeployHook, DeployState
app/Modules/Forms/          FormRules, FormGuard (origin, size, limits), Turnstile, Intake (signed forward)
app/Modules/PublicApi/      repositories + presenters behind the endpoints
app/Support/Cms/CmsModel    read-only base model for CMS tables
content/                    JSON content files (docs/content-files.md)
```
