# CMS intake contract (DRAFT, option A)

**Status: proposal from `public-site-backend`.** The CMS owner agreed to option A (an internal intake)
and may define the details differently; tell us and we'll match it. Our side is built to this draft
and answers `503 "Not available yet"` until `FORMS_INTAKE_URL` and `FORMS_INTAKE_KEY` are set.

The public site's forms post to `public-site-backend` (docs/backend.md §5). It checks the fields,
Cloudflare Turnstile and per-IP / per-phone / per-e-mail limits, then forwards **one request per
submission** to the CMS. It keeps nothing: no database rows, no files, no logs with personal data.

## 1. Endpoints (CMS)

```
POST {FORMS_INTAKE_URL}/internal/intake/contact      JSON
POST {FORMS_INTAKE_URL}/internal/intake/petition     multipart/form-data
POST {FORMS_INTAKE_URL}/internal/intake/newsletter   JSON
```

Reachable **only from public-site-backend's server IP** (allowlist in the web server or the app), over
HTTPS. Not listed in the public Swagger. No cookies, no session, no CORS.

## 2. Authentication: HMAC-SHA256 with timestamp and nonce

A shared key (≥ 32 random bytes, e.g. `openssl rand -hex 32`), in both `.env` files only, rotated by
setting the new key on both sides. Every request carries:

| Header | Value |
|---|---|
| `X-Intake-Timestamp` | Unix time in seconds when sent |
| `X-Intake-Nonce` | 32 lowercase hex characters, random, never reused |
| `X-Intake-Signature` | `v1=` + hex(HMAC-SHA256(key, canonical)) |

```
canonical = "v1\n" + timestamp + "\n" + nonce + "\nPOST\n" + path + "\n" + hex(SHA-256(payload))
```

- `path` is the request path, e.g. `/internal/intake/petition` (no host, no query).
- `payload` is the exact bytes of the JSON body (contact, newsletter), or of the multipart part named
  `payload` (petition).

**The CMS must:**
1. refuse if `|now − timestamp| > 300` seconds;
2. refuse if the nonce was seen in the last 10 minutes (store nonces 10 minutes, e.g. in the cache);
3. recompute the signature and compare with a constant-time comparison (`hash_equals`);
4. for a petition, check each file part's SHA-256 against the signed manifest (below), and its size;
5. answer `401` on any failure, without saying which check failed.

Reference implementation of our side: `app/Modules/Forms/Intake.php` (`Intake::signature()`).

## 3. Payload

```json
{
  "kind": "contact | petition | newsletter",
  "submittedAt": "2026-12-03T09:00:00Z",
  "fields": { … },
  "files": [ … ],           // petition only, when there are files
  "idempotencyKey": "…"     // optional: the site's Idempotency-Key for this form (same on a resubmit)
}
```

All strings are UTF-8 plain text, already trimmed, control characters removed, within the limits of
docs/backend.md §5. Phones are normalised to `07XXXXXXXXX`; e-mails are lowercase.

| kind | `fields` |
|---|---|
| `contact` | `name`, `email`, `phone` (or `null`), `subject` (`general\|media\|suggestion\|complaint`), `message` |
| `petition` | `name`, `phone`, `governorate` (key), `kind` (`request\|appeal\|complaint\|suggestion`), `subject`, `text` |
| `newsletter` | `action: "subscribe"` + `email`, `lang`; or `action: "confirm" \| "unsubscribe"` + `token` |

The visitor's IP address is **not** sent (data minimisation); abuse limits are applied on our side.
The Turnstile token is not sent (already verified).

### Petition files

Multipart parts: `payload` (the JSON above, `Content-Type: application/json`), then `file0` … `file4`.
`files` in the payload lists them:

```json
{ "part": "file0", "name": "محضر.pdf", "mime": "application/pdf", "size": 182044, "sha256": "…" }
```

Already checked on our side: at most 5 files, each ≤ 5 MB, ≤ 15 MB together, real type (by content)
PDF / JPEG / PNG / WebP, PDFs without JavaScript, launch actions or embedded files. `name` is the
visitor's file name without any path (for display only); store files under your own random names in
private storage. Re-encoding images (to drop EXIF) and a virus scan, if available, belong on the CMS
side, since files are streamed through and never kept by us.

## 4. Answers (CMS → public-site-backend)

| Case | Status | Body |
|---|---|---|
| contact / petition stored | `201` | `{ "reference": "C-2026-000124" }` / `{ "reference": "P-2026-000124" }`, matching `^[A-Z]{1,3}-\d{4}-\d{1,9}$` |
| newsletter subscribe | `202` | anything; we always tell the visitor `pending` (no address enumeration). Send the double opt-in e-mail whose links go to the site's pages `/{lang}/newsletter/confirm?token=…` and `/{lang}/newsletter/unsubscribe?token=…` |
| newsletter confirm / unsubscribe done | `200` | anything |
| invalid or expired token | `422` | `{ "errors": { "token": "invalid" } }` |
| a field the CMS refuses | `422` | `{ "errors": { "<field>": "<code>" } }` with codes from docs/backend.md §5 (and `duplicate`); other codes and all messages are not shown |
| too many | `429` | `Retry-After` header (passed on, max 1 hour) |
| bad signature, old timestamp, reused nonce | `401` | nothing useful |
| anything else | `5xx` | we show `502 INTAKE_FAILED` ("try again later") |

We don't follow redirects and don't retry (a retry could file a petition twice). Timeouts: 15 s, 60 s
with files.

## 5. Checklist for the CMS owner

- [ ] Implement the three routes, the HMAC checks (§2) and the IP allowlist.
- [ ] Reference numbers from a per-year counter that can't repeat (row lock), never from time or a hash.
- [ ] Phones encrypted at rest; files in private storage; retention jobs as in forms-design.md §7.
- [ ] Newsletter: double opt-in, token stored only as a hash, valid 48 hours; unsubscribe link in every mail.
- [ ] Send us: the intake base URL, the shared key (by a private channel), and confirm the allowlisted IP.
- [ ] (2026-12-06) Optional but recommended: refuse a second petition/contact with the same
      `idempotencyKey` for 24 hours and answer it with the first reference (we already do this on our side
      when our own answer got through; this covers a forward that timed out after the CMS saved it).
- [ ] Newsletter sign-up: we show the visitor `202 pending` for every answer below 500, so a `422
      duplicate` or `429` from you is never shown; keep sending them, they are only for our logs.
