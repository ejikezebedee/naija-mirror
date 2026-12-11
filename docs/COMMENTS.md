# Reader comments: how they work (for the owner)

Readers can comment under a story, reply to a comment, and report a comment that breaks the rules. Moderators
check comments in the newsroom. Everything runs on our own server: no outside service is used.

## Switching comments on

Two switches, both needed:

1. **For the whole site**: Newsroom → Publisher settings → "Allow pre-moderated comments on articles where editors
   enable them". It is off until you tick it.
2. **For each story**: on the story's page in the newsroom, an editor ticks "Open for moderated comments".

To stop new comments on one story but keep the existing ones visible, an editor or moderator presses
**"Close comments"** (on the story's newsroom page, or next to any of its comments on the Reader comments screen).
"Reopen comments" undoes it. Unticking "Open for moderated comments" hides the whole discussion instead.

## What readers see and do

- Comments under the story, **newest first** or **oldest first**, with replies indented under the comment they answer
  (one level: no replies to replies).
- The **house rules** (respect, stay on topic, no personal information, no impersonation, how moderation works and a
  link to the complaints page).
- To comment, a reader gives a **display name** (shown), an **email address** (never shown, never stored: we keep only
  a scrambled code of it, which cannot be turned back into the address, and we never email them) and the comment
  (plain text, up to 2,000 characters; web addresses become links; no pictures or formatting).
- A **Report** button under every comment, with a reason (abuse, spam, personal information, deliberately false,
  other).

## How moderation works

- **A first comment from an email address always waits for a moderator.** Once one of their comments has been
  published, that person's later comments appear at once, unless one needs a check (see below).
- A comment **waits for a moderator** (instead of appearing at once) when it has more than one link, contains words
  on the review list, looks like it contains an email address or phone number, repeats text someone else posted in
  the last 24 hours, or the browser check was not completed (for example JavaScript switched off).
- When **3 different readers** report a published comment, it is hidden and goes back to the queue until a moderator
  decides.
- **Who moderates**: the Moderator role and the editors (owner, administrator, Editor-in-Chief, managing editor,
  editor). Permission names: `comments.moderate` (approve, reject, delete, reports, bans) and `comments.close`
  (close or reopen a story's comments).
- **The Reader comments screen** (Newsroom → Reader comments) has lists for *Awaiting moderation*, *Reported*,
  *Published*, *Rejected* and *Bans*. For each comment it shows why it is waiting, open reports, what it replies to,
  and the commenter's record (how many of their comments were published, rejected or are waiting).
- **Actions**: Publish, Reject, Hide (back to the queue), Delete permanently (tick a box first; replies go too),
  Ban the email address or the network address for 1 day, 7 days, 30 days, 1 year or permanently (optionally
  rejecting all their other comments), Lift a ban.
- Moderators never see email or network addresses. A **network address** can be shared by many people (an office,
  a mobile network), so prefer short bans for those.
- **Every decision is in the audit log** (published, rejected, returned to queue, deleted, banned, ban lifted,
  comments closed or reopened), with who did it and when.

## Protection against spammers and bots (all on, all self-hosted)

| Protection | What it does | Setting (default) |
|---|---|---|
| Speed limit | At most 1 comment every 30 seconds and 10 an hour, counted separately per network address and per email address | `COMMENTS_MIN_INTERVAL` (30), `COMMENTS_PER_HOUR` (10) |
| Site-wide form limit | Every public form: 5 a minute and 50 a day per network address | unchanged |
| Hidden trap field | A field people cannot see; bots fill it in, and their comment is silently thrown away | always on |
| Too-fast check | The form carries a signed time stamp; sent sooner than 3 seconds after the page opened = refused | `COMMENTS_MIN_SECONDS` (3) |
| Form expiry and forgery | A form older than 6 hours, a forged time stamp, one from another story, or a form already sent once = refused ("please send again") | `COMMENTS_TOKEN_MAX_AGE` (360 minutes) |
| Browser check | The reader's browser solves a small puzzle (a fraction of a second). Without it (JavaScript off, or a bot) the comment is not refused: it waits for a moderator | `COMMENTS_POW` (on), `COMMENTS_POW_BITS` (14) |
| Duplicates | The same words from the same person within 24 hours = refused; from someone else = waits for a moderator | 24 hours |
| Links | More than 1 link = waits for a moderator | `COMMENTS_MAX_LINKS` (1) |
| Word lists | "Blocked" patterns (spell casters, crypto "recovery", WhatsApp-me spam ...) = refused; "review" patterns (casino, betting tips, loan offer ...) = wait for a moderator | `config/comments.php` |
| Personal information | Email addresses or phone numbers in a comment = wait for a moderator (protects readers, including young ones) | always on |
| Bans | By email address or network address, with an end date or permanent | Reader comments → Bans |
| Reports | 3 reports from different readers hide a comment until reviewed | `COMMENTS_REPORT_THRESHOLD` (3) |
| Old stories | Optionally close comments automatically N days after publication | `COMMENTS_CLOSE_AFTER_DAYS` (0 = never) |

Settings with capital-letter names are environment settings in Coolify; changing one needs a restart of the app.
The word lists are in `config/comments.php` and change with a release.

## Privacy

- No email address and no network address is stored: only keyed one-way codes (HMAC-SHA256 with a secret
  derived from the app key, or `COMMENTS_HASH_KEY` if set). If that secret changes, existing bans and "trusted
  commenter" status stop matching.
- Network-address codes on comments and reports are removed after 90 days (`comments:prune`, daily at 03:35).
  Expired bans are deleted.
- The browser check stores nothing in the browser and contacts no one. No tracking.
- The privacy notice (`/privacy`) was updated to describe this. **Please read the new "Reader comments" paragraph
  before release**: it is legal text.

## Optional: Cloudflare Turnstile (OFF; needs your approval)

Turnstile is Cloudflare's free "are you human" check. It is **built in but switched off**. Switching it on means the
reader's browser loads a script from Cloudflare and our server sends Cloudflare the answer and the reader's network
address, so it needs your yes and a privacy-notice update first. To switch it on: create a Turnstile widget in the
Cloudflare dashboard, then set `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY` and `COMMENTS_TURNSTILE=true` in Coolify.
The security headers then allow `challenges.cloudflare.com` automatically. A failed or unreachable Turnstile check
never refuses a comment on its own: the comment waits for a moderator.

## Known limits

- Email addresses are not confirmed. Someone who knows a trusted commenter's email address could post as "trusted";
  reports, the checks above and bans still apply. Confirming emails would mean sending a mail for each new commenter
  (possible with our mail server, not built).
- There are no reader accounts: a reader cannot edit or delete their own comment (they can ask the newsroom).
