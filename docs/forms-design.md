# Forms design (spec section 3): contact, petitions, newsletter

**Status: built, forwarding to the CMS (option A, agreed).** The endpoints validate, check Turnstile and
limits, and forward each submission to the CMS's internal intake ([intake-contract.md](intake-contract.md),
our draft). Nothing is stored here. Until the intake URL and key are configured, every form answers
`503 NOT_AVAILABLE` ("Not available yet."). The exact request and answer formats for the site are in
[backend.md](backend.md) §5 and [openapi.yaml](openapi.yaml).

## 1. Where submissions go (decided: option A)

The CMS already has the staff side (petition handling, contact messages, newsletter subscribers) but no
way for the public to submit. Options, safest first:

| Option | How | Our side holds | Notes |
|---|---|---|---|
| **A. CMS intake endpoint (recommended)** | The CMS adds `POST /internal/intake/{petition\|contact\|newsletter}`, reachable only from our server (IP allowlist + a shared HMAC key). We validate, check Turnstile and limits, then forward. | No personal data at rest; only the HMAC key. | The CMS encrypts phones with its own key, keeps files in its private storage, runs its retention jobs. Smallest risk for us. |
| B. Write-only DB user | A second MySQL user with `INSERT` only on the intake tables. | Must encrypt phones the way the CMS reads them, i.e. hold the CMS's `APP_KEY` (which also decrypts every staff 2FA secret). | Not recommended for that reason, unless the CMS switches phone encryption to a public key we encrypt with (sealed box) and only the CMS can decrypt. |
| C. Our own store | We keep submissions and the CMS reads them from us. | Personal data, files, retention, backups, a second key to protect. | Most work and most risk on the internet-facing app. |

## 2. Endpoints (browser → this API → CMS)

| Call | Body | Success | Forwarded to |
|---|---|---|---|
| `POST /api/v1/public/contact-messages` | JSON | `201 { reference, received }` | `/internal/intake/contact` |
| `POST /api/v1/public/petitions` | multipart, `files[]` | `201 { reference, received }` | `/internal/intake/petition` (files streamed) |
| `POST /api/v1/public/newsletter/subscribe` | JSON | `202 { status: "pending" }` always | `/internal/intake/newsletter` `action: subscribe` |
| `POST /api/v1/public/newsletter/confirm` | JSON `{ token }` | `200 { status: "confirmed" }` | `action: confirm` |
| `POST /api/v1/public/newsletter/unsubscribe` | JSON `{ token }` | `200 { status: "unsubscribed" }` | `action: unsubscribe` |

The CMS sends the confirmation and newsletter e-mails; their links point to the site's pages, which post
the token here. No build token on these paths (the browser calls them); their own CORS, Origin check,
Turnstile and limits instead.

## 3. Validation: 422 in the CMS's format

```json
{ "message": "Validation failed.", "code": "VALIDATION", "errors": { "phone": "badPhone", "text": "tooShort" } }
```

| Field | Rules | Codes |
|---|---|---|
| `name` | 2–100 characters, letters/spaces/`.-'` | `required`, `tooShort`, `tooLong` |
| `email` | RFC address, ≤ 191, no IDN tricks | `required`, `badEmail` |
| `phone` (petition: required; contact: optional) | Iraqi mobile, normalised to `07XXXXXXXXX` (`+964`/`00964` accepted), `^07[3-9]\d{8}$` | `required`, `badPhone` |
| `governorate` | one of the 19 keys (`baghdad`, `basra`, …), never a label | `required`, `invalid` |
| `kind` | `request \| appeal \| complaint \| suggestion` | `required`, `invalid` |
| `subject` (petition) | 5–200 | `required`, `tooShort`, `tooLong` |
| `subject` (contact) | `general \| media \| suggestion \| complaint` | `required`, `invalid` |
| `text` (petition) | 30–3000 after trimming | `required`, `tooShort`, `tooLong` |
| `message` (contact) | 20–3000 | `required`, `tooShort`, `tooLong` |
| `agree` | must be `true` | `required` |
| `files[]` | see §5 | `tooMany`, `tooBig`, `badType` |
| `turnstile` | verified server-side | `required`, `captcha` |
| any other field | refused | `unknown` |
| `lang` | `ar \| en \| ku \| syr` | `invalid` |

All text is plain text: trimmed, control characters removed, stored as typed, never rendered as HTML.
Unknown fields are refused (`422`). The whole request is capped (petition 16 MB, others 32 KB).

## 4. Anti-abuse

- **Cloudflare Turnstile** (switch: `FORMS_TURNSTILE_ENABLED`, on unless set to `false`; switched off for
  now by the project owner, so the limits below and the Origin check are the only spam protection),
  checked on the server for every submission (`siteverify` with the secret from
  `.env`, never in the site). Accept only `success`, the expected `hostname` (the site's domain) and
  `action` (`contact` / `petition` / `newsletter`); Cloudflare refuses a token used twice. If Turnstile
  can't be reached, refuse (fail closed) with `503`. Confirm/unsubscribe need no Turnstile: the e-mailed
  token is the proof.
- **Limits** (per IP; IPv6 per /64), on top of the general limit:
  petitions 3/hour and 6/day; contact 5/hour; newsletter 5/hour; confirm/unsubscribe 10/hour. Also per
  normalised phone: 2 petitions/day; per e-mail: 3 contact messages/day, 1 newsletter mail per 10 minutes
  (phones and e-mails only as keyed hashes in the limiter). Over the limit: `429` with `Retry-After`.
- **CORS**: only the site's own `https://` domains (exact list in `.env`), methods `POST, OPTIONS`, headers
  `Content-Type`, no credentials, no cookies. The origin is checked on the server too (not only by the browser).
- No sessions or cookies; `Cache-Control: no-store`.

## 5. Petition files (proposed limits)

- **At most 5 files, each at most 5 MB, 15 MB together.**
- Types: PDF, JPEG, PNG, WebP only, checked by the file's own bytes (not the name or the browser's
  type); everything else `badType`. PDFs with JavaScript or embedded files refused.
- Streamed through to the CMS from PHP's upload temp files (deleted when the request ends); never kept
  here. Each file's SHA-256 is in the signed payload, so the CMS can check nothing was changed.
- On the CMS side: re-encode images (drops EXIF location and anything hidden), a virus scan if the
  hosting offers one, storage under random names in private storage; only authorised staff download them.

## 6. Reference numbers

`P-YYYY-NNNNNN` (petitions, the CMS's format) and `C-YYYY-NNNNNN` (contact), from one counter per year that
can't hand out the same number twice (a database sequence row locked during the insert), never derived
from the time or a hash. Returned once in the `201` answer and in the SMS/e-mail confirmation; never a
way to look a submission up without the phone or e-mail it belongs to.

## 7. Personal data

- **Phones encrypted at rest** (the CMS's encryption, option A); lists only ever show the masked form.
- **Nothing personal in logs**: request bodies, names, phones, e-mails, file names and Turnstile tokens are
  never logged; errors log only the field names that failed.
- **Retention** (the CMS's rules): petitions deleted 1 year after they are closed, with their files; contact
  messages 1 year after they are archived; newsletter sign-ups not confirmed within 48 hours deleted;
  unsubscribed addresses erased. Anonymous counts may be kept.
- **Newsletter double opt-in**: a random 32-byte token, stored only as a hash, valid 48 hours; confirmation
  and unsubscribe links are single-purpose and expire; the answer is the same whether the address is new,
  pending or subscribed.
- The forms send the CMS only what the form asked; never the IP address in clear (masked, as the CMS's audit does).
