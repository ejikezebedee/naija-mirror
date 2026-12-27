# Security model and threat model

Scope: the Laravel application in this repository. Infrastructure controls (TLS, firewall, backups, OS hardening) are in `docs/DEPLOYMENT.md`. Verification status is stated per control; "tested" means an automated test in `tests/` exercises it.

## Assets
1. Integrity of published journalism (no unauthorised or unreviewed publication; corrections cannot be silently erased).
2. Staff accounts and sessions (especially owner/administrator).
3. Unpublished/embargoed material and source records.
4. Personal data: staff accounts, newsletter emails, comment display names (comment emails and IPs only as keyed hashes).
5. Integration credentials (Google refresh token), `APP_KEY`.

## Threats and controls

| Threat | Control | Status |
|---|---|---|
| Credential stuffing / brute force on `/login` | Per-IP route throttle (10/min) + per-account+IP lockout (5 failures / 15 min), generic errors, constant-time-ish hash check for unknown emails, audit `auth.failed` / `auth.locked` to security log | tested |
| Stolen password | Mandatory TOTP MFA (RFC 6238, ±30 s, replay-protected, verified *before* the session is authenticated); 8 hashed single-use recovery codes; replacing an authenticator, renewing recovery codes and an administrator's two-step reset need the password typed again within 15 minutes (`password.confirm`), password checks limited to 5 per account per 15 minutes, and the holder is emailed (SEC-M1) | tested (RFC vectors, replay, lockout) |
| Hijacked / stale sessions | Encrypted sessions, regenerated at login, `auth.epoch` revocation on password change, role change, deactivation, MFA reset and "sign out everywhere"; secure cookies in production | tested |
| Privilege escalation between roles | Role → ability matrix (`App\Enums\Role`), Gate checks in every controller, `ArticlePolicy`; administrators cannot create, modify, sign out or reset owners; last owner protected | tested (role matrix, hierarchy) |
| Unreviewed publication | Approval bound to SHA-256 of all reader-facing content incl. SEO fields, tags and source records; approver must not be the author or anyone who changed the content since the last approved version; editing approved content invalidates approval; authors cannot set distribution flags or post live updates to public articles; only approvers edit captions/credits of published images; fact checks and politics records need independent sign-off (a fact-check verdict always by a second person, never its saver or the story's author, for the exact verdict shown, SEC-M2); embargo enforced at write and request time | tested (incl. regression tests for review findings) |
| Off-site redirects from our domain (phishing) | External redirect targets only for owners or allow-listed hosts (`REDIRECT_EXTERNAL_HOSTS`) | tested |
| Lost updates | Atomic compare-and-swap on `revision` (works identically on SQLite and MariaDB) | tested on both |
| Stored XSS via article body | CommonMark with `html_input=escape`, `allow_unsafe_links=false`, headings clamped, images only from approved media; Blade escaping elsewhere; strict CSP without `unsafe-inline` | tested |
| XSS via JSON-LD / XML | `JSON_HEX_TAG|AMP|APOS|QUOT`; Blade-escaped XML; feeds parsed in tests | tested |
| Malicious uploads | finfo MIME sniffing, pixel budget before decode, ClamAV INSTREAM (when enabled), GD re-encode strips metadata and trailing payloads, originals never public, approval gate requires scan, alt text, credit, licence | tested (except live ClamAV) |
| Open redirect | Redirect targets limited to paths or http(s) URLs entered by SEO editors; system paths protected; loop detection | tested |
| CSRF | Laravel CSRF on all state-changing routes; SameSite=Lax cookies | framework |
| Host-header poisoning | `TrustHosts` from `APP_URL`/`TRUSTED_HOSTS` outside local/testing | configured, not tested in CI |
| Clickjacking | `X-Frame-Options: DENY`, `frame-ancestors 'none'` | tested |
| Audit tampering | Append-only model guards, SHA-256 hash chain, daily `audit:verify`, JSONL export with hashes for offsite comparison | tested; **does not stop a DB administrator** rewriting the whole chain — offsite export is the control |
| Secret leakage | `mfa_secret`, recovery codes and integration credentials encrypted at rest and hidden from serialisation; no secrets in the repository; logs exclude passwords and codes | partly tested |
| Spam/abuse on public forms | Honeypots, throttles (5/min, 50/day per IP); comments (own limiter, 30/min and 600/day per IPv6 /64, keyed by the HMAC network code): per-email limits (1/30 s, 10/h) and generous per-IP limits (hold above 30/h, refuse above 120/h), counted atomically under a cache lock; signed time token (min 3 s, single use, consumed only when stored), browser proof-of-work (max 20 bits), bans by email, IP or /48 (not revealed to the commenter: a banned send runs every check and gets every answer like any other and is only not stored), duplicate/link/word-list/personal-data holds on NFKC-normalised text with invisible characters removed, first comment pre-moderated (trust = same email hash and display name), held-comment caps per /48 (10 waiting at once, 30 an hour), a new-commenter pause when the queue is full and a bulk "reject waiting comments from this network", auto-hide after 3 counted reports from different reporter networks (IPv4 /24, IPv6 /48; token required, proof-of-work to count, one counted report per page token, 10 per network per day, never for a comment a moderator published, audited) (`docs/COMMENTS.md`) | tested |
| One page using up the tries of another | Every page with a limit counts for itself (`App\Http\Middleware\ThrottlePages`); checkout and payment count per visitor, with a wider limit per network, so buyers behind one phone network do not stop each other | tested |
| Enumeration of subscribers | Identical responses for new, confirmed and suppressed addresses | tested |

## Privacy notes (for the privacy notice)
- Article analytics: aggregate per-article/day counters; no cookies, no IPs stored in analytics.
- Security/audit log: staff IP addresses for authentication and administrative actions (legitimate interest: security). Retention must be set by the publisher; logs rotate (`LOG_SECURITY_DAYS`, default 90).
- Comments: display name and text; keyed HMAC-SHA256 codes of the email address and of the IP (IPv6 per /64) for first-comment trust, rate limits and bans — neither address is stored, but the codes are pseudonymous: whoever holds the key can test a guessed email and brute-force an IPv4 address (the privacy notice says so); IP codes on comments and reports are cleared after 90 days (`comments:prune`); a network ban keeps its code for the ban's length (permanent bans until lifted). Older comments keep their daily-rotating fingerprint.
- Newsletter: email, status, timestamps and the consent wording shown.
- Optional GA4 loads only after consent.

## Independent review (NM-REV-1, 2026-11-30)
A separate reviewer (read-only, different context) reported 0 critical, 0 high, 4 medium (all reproduced) and 6 low/suspected findings. All four mediums and lows 5–10 were fixed: approval coverage, media metadata edits, author live updates, co-editor self-approval, politics verifier independence (creator cannot verify), decision race (revision bump), external redirects, keyed email hashes, IP retention (`audit:redact-ips`, default 90 days), MFA lockout keyed per user+IP and a production alarm for placeholder `TRUSTED_PROXIES`. Politics verification is refused for the record's creator and for everyone who changed it since its last verification (insert-only `political_record_editors` table, cleared on verification); edits and verification run in transactions holding a row lock on the record, so they cannot interleave; any edit clears verification.

A follow-up automated commit review flagged three edges of those fixes, also fixed with tests: MFA guessing is now limited per account (20/hour) as well as per account+IP (5/15 min); contributor detection uses the full content hash stored in every revision, and adding/removing sources or live updates records a revision; live updates are part of the approved content.

## Known gaps (open)
- No WebAuthn/passkeys (TOTP only).
- Alerts: many failed staff sign-ins, failed or waiting jobs and repeated faults are emailed (`site:watch`, `docs/SHOP.md`). Other security events go only to `storage/logs/security-*.log` and the audit log; no outside monitoring service is connected.
- ClamAV path tested only by its "unavailable" branch; run an EICAR test on staging.
- No independent penetration test yet.
- Larastan baseline contains 78 typing entries (relation generics); new code must not add to it.
