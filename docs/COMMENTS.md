# Reader comments: how they work (for the owner)

Readers can comment under a story, reply to a comment, and report a comment that breaks the rules. Moderators
check comments in the newsroom. Everything runs on our own server: no outside service is used.

## Switching comments on

Two switches, both needed:

1. **For the whole site**: Newsroom → Publisher settings → "Allow reader comments on articles where editors enable
   them". It is off until you tick it. A first comment always waits for a moderator; after that, a commenter's
   comments appear at once unless one needs a check (see "How moderation works").
2. **For each story**: on the story's page in the newsroom, an editor ticks "Open for moderated comments".

To stop new comments on one story but keep the existing ones visible, an editor or moderator presses
**"Close comments"** (on the story's newsroom page, or next to any of its comments on the Reader comments screen).
"Reopen comments" undoes it, and also reopens a story that was closed automatically because of its age (see "Old
stories" below). Unticking "Open for moderated comments" hides the whole discussion instead.

## What readers see and do

- Comments under the story, **newest first** or **oldest first**, with replies indented under the comment they answer
  (one level: no replies to replies).
- The **house rules** (respect, stay on topic, no personal information, no impersonation, how moderation works and a
  link to the complaints page).
- To comment, a reader gives a **display name** (shown), an **email address** (never shown, never stored: we keep only
  a scrambled code of it, and we never email them; see "Privacy" for what the code can and cannot do) and the comment
  (plain text, up to 2,000 characters; web addresses become links; no pictures or formatting).
- A **Report** button under every comment, with a reason (abuse, spam, personal information, deliberately false,
  other).

## How moderation works

- **A first comment from an email address always waits for a moderator.** Once one of their comments has been
  published, that person's later comments (same email address **and** same display name) appear at once, unless one
  needs a check (see below).
- A comment **waits for a moderator** (instead of appearing at once) when it has more than one link, contains words
  on the review list, looks like it contains an email address or phone number, repeats text someone else posted in
  the last 24 hours (including readers on the same network address), the browser check was not completed (for
  example JavaScript switched off), or unusually many comments came from the same network address this hour.
- All checks look at a cleaned copy of the text: invisible characters are removed and look-alike letters (for
  example full-width letters) are turned into plain ones, so "sp​ell caster" written with hidden characters is
  still caught.
- When readers on **3 different networks** report a published comment (with the browser check), it is hidden and goes
  back to the queue until a moderator decides. The hiding is recorded in the audit log ("comment.auto_hidden", without
  anyone's address). For reports, a "network" is an IPv4 /24 (addresses that differ only in the last number count as
  one reporter) or an IPv6 /48. One solved browser check makes one report count (a reader opens the page again for
  the next one). One network's reports can hide at most 10 comments a day. **A comment a moderator has published
  (including "Keep published") is never hidden by reports again**: new reports put it on the *Reported* list only.
  Reports that do not count are still shown to moderators.
- **Who moderates**: the Moderator role and the editors (owner, administrator, Editor-in-Chief, managing editor,
  editor). Permission names: `comments.moderate` (approve, reject, delete, reports, bans) and `comments.close`
  (close or reopen a story's comments).
- **The Reader comments screen** (Newsroom → Reader comments) has lists for *Awaiting moderation*, *Reported*,
  *Published*, *Rejected* and *Bans*. For each comment it shows why it is waiting, open reports, what it replies to,
  and the commenter's record (how many of their comments were published, rejected or are waiting).
- **Actions**: Publish, Reject, Hide (back to the queue), Delete permanently (tick a box first; replies go too),
  Ban the email address, the network address, or the wider network (for people who keep changing addresses) for
  1 day, 7 days, 30 days, 1 year or permanently, Lift a ban. "Also reject this commenter's other comments" only
  rejects comments with the same email address, never other readers who share a network address. Banning clears the
  comment's reports, so it leaves the *Reported* list, and the audit log lists every comment the ban rejected with
  its earlier status, so a mistake can be put right by hand.
- **Clearing a flood**: when more than one comment waits from the same wider network, the comment shows "Reject all N
  waiting comments from this network". It rejects only comments still waiting (never published ones); the audit log
  ("comment.network_queue_rejected") lists each one, so a genuine reader's comment caught by it can be published again.
- A banned person is not told they are banned: their comment goes through every check like anyone else's (the same
  limits and the same answers, also to a second send moments later), the form answers as if it were waiting for a
  moderator, and nothing is stored. (This stops the form being used to find out whether someone's email address or
  network is banned.)
- Moderators never see email or network addresses. A **network address** can be shared by many people (an office,
  a mobile network), so prefer short bans for those.
- **Every decision is in the audit log** (published, rejected, returned to queue, deleted, banned, ban lifted,
  comments closed or reopened), with who did it and when.

## Protection against spammers and bots (all on, all self-hosted)

| Protection | What it does | Setting (default) |
|---|---|---|
| Speed limit (person) | At most 1 comment every 30 seconds and 10 an hour per email address. Counted the moment a comment arrives, so comments sent at the same instant cannot all get through | `COMMENTS_MIN_INTERVAL` (30), `COMMENTS_PER_HOUR` (10) |
| Speed limit (shared address) | Many readers can share one address (mobile networks). Above 30 comments an hour from one address, comments wait for a moderator; only above 120 an hour are they refused | `COMMENTS_NETWORK_PER_HOUR` (30), `COMMENTS_NETWORK_MAX_PER_HOUR` (120) |
| Comment and report form limit | 30 a minute and 600 a day per network (IPv6 /64), counted under the keyed network code, not the address; the other public forms keep their 5 a minute and 50 a day | in the code |
| Queue flood protection | One wider network (IPv6 /48, or one IPv4 address) may have at most 10 comments waiting at a time and send at most 30 comments that wait in an hour; when 300 comments are waiting, comments from new commenters are paused (trusted commenters still get through). A flood is cleared with "Reject all waiting comments from this network" | `COMMENTS_QUEUE_PER_NETWORK_PENDING` (10), `COMMENTS_QUEUE_PER_NETWORK_HOUR` (30), `COMMENTS_QUEUE_STRICT_THRESHOLD` (300; 0 = never) |
| Hidden trap field | A field people cannot see; bots fill it in, and their comment is silently thrown away | always on |
| Too-fast check | The form carries a signed time stamp; sent sooner than 3 seconds after the page opened = refused | `COMMENTS_MIN_SECONDS` (3) |
| Form expiry and forgery | A form older than 6 hours, a forged time stamp, one from another story, or a form already sent once = refused ("please send again") | `COMMENTS_TOKEN_MAX_AGE` (360 minutes) |
| Browser check | The reader's browser solves a small puzzle (a fraction of a second). Without it (JavaScript off, or a bot) the comment is not refused: it waits for a moderator. The send button is disabled while the check runs, so a double click sends once | `COMMENTS_POW` (on), `COMMENTS_POW_BITS` (14; at most 20) |
| Duplicates | The same words from the same email address within 24 hours = refused (sent again within 2 minutes, for example a double click = "we already have this comment"); from anyone else = waits for a moderator. Comments made only of emoji or punctuation are compared as written | 24 hours |
| Links | More than 1 link = waits for a moderator | `COMMENTS_MAX_LINKS` (1) |
| Word lists | "Blocked" patterns (spell casters, crypto "recovery", WhatsApp-me spam ...) = refused; "review" patterns (casino, betting tips, loan offer ...) = wait for a moderator | `config/comments.php` |
| Personal information | Email addresses or phone numbers in a comment = wait for a moderator (protects readers, including young ones) | always on |
| Bans | By email address, network address or wider network (IPv6 /48), with an end date or permanent | Reader comments → Bans |
| Reports | The report form carries the page's signed form token and the browser check. 3 counted reports from different networks (IPv4 /24, IPv6 /48) hide a comment until reviewed; one counted report per page view; one network's reports count for at most 10 comments a day; a comment a moderator published is not hidden again | `COMMENTS_REPORT_THRESHOLD` (3), `COMMENTS_REPORTS_PER_NETWORK_DAY` (10) |
| Old stories | Optionally close comments automatically N days after publication; the newsroom shows such stories as closed and a moderator can reopen one | `COMMENTS_CLOSE_AFTER_DAYS` (0 = never) |

Settings with capital-letter names are environment settings in Coolify; changing one needs a restart of the app.
The word lists are in `config/comments.php` and change with a release.

## Privacy

- No email address and no network address is stored: only keyed one-way codes (HMAC-SHA256 with a secret
  derived from the app key, or `COMMENTS_HASH_KEY` if set). If that secret changes, existing bans and "trusted
  commenter" status stop matching.
- The codes are **pseudonymous, not anonymous**. Whoever holds the secret (anyone with access to the server's
  settings) can check a guessed email address against them, and can recover an IPv4 address by trying all of them
  (about 4 billion: hours on one computer). Moderators never see the codes or the secret. The privacy notice says
  this (decided 2026-12-12 after the second review: describe it honestly rather than claim the codes cannot be
  read). Keep the secret like a password.
- Story views: the way back to the story from the comment and report forms is not counted as another view (it would
  otherwise lift a busy discussion in "Most read").
- Network-address codes on comments and reports are removed after 90 days (`comments:prune`, daily at 03:35),
  and so is the daily code on comments sent through the earlier comment form (`fingerprint`). Expired bans are
  deleted.
- A ban keeps its code **for as long as the ban lasts**, so a ban without an end date keeps it until a moderator
  lifts the ban, longer than the 90 days above. Decided on 2026-12-12 (the owner left it to the engineer): kept,
  because a moderator needs a lasting ban for a persistent abuser; the privacy notice says so. Prefer a timed ban
  (1, 7, 30 or 365 days) for a network code, since many readers can share one address.
- The browser check stores nothing in the browser and contacts no one. No tracking.
- **What a reader can and cannot do:** there is no "delete my comment" button and the newsroom screen cannot search
  by email address. A deletion request comes through the contact form (Privacy request) with the story and display
  name; a moderator deletes the comments (Delete, with the confirm box). Deleting a comment also deletes its
  replies, including other readers' replies, and its reports. The privacy notice says all of this.

### The privacy notice text

The standard text is `resources/content/pages/privacy.md`, but the live page shows the copy kept in Publisher
settings ("Privacy notice"), which was copied from that file on 2026-12-03. The migration
`2026_12_12_000900_privacy_notice_comments_and_statistics` updates the live copy when this branch is released:
it replaces each changed paragraph (reader comments and automated decisions, reading statistics, the short-lived
counters line, the new "Sharing stories" section, the 14-day backups line) only where the live text still has the
earlier standard wording, and keeps the previous text under "History" in Publisher settings. **After the release,
open `/privacy` and check that it has the "Deleting your comments" paragraph.** If it does not, someone had edited
that paragraph in Publisher settings: copy the "Reader comments" section from `privacy.md` into the setting by
hand. Rolling the migration back puts the earlier wording back.

The text describes what the code does today. Change it first if any of these change: Cloudflare Turnstile is
switched on (the reader's network address would go to Cloudflare), automatic closing of old discussions is
switched on (`COMMENTS_CLOSE_AFTER_DAYS`), the 90-day period, or the ban lengths.

## Optional: Cloudflare Turnstile (OFF; needs your approval)

Turnstile is Cloudflare's free "are you human" check. It is **built in but switched off**. Switching it on means the
reader's browser loads a script from Cloudflare and our server sends Cloudflare the answer and the reader's network
address, so it needs your yes and a privacy-notice update first. To switch it on: create a Turnstile widget in the
Cloudflare dashboard, then set `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET_KEY` and `COMMENTS_TURNSTILE=true` in Coolify.
The security headers then allow `challenges.cloudflare.com` automatically. A failed or unreachable Turnstile check
never refuses a comment on its own: the comment waits for a moderator.

## Known limits

- Email addresses are not confirmed. Someone who knows a trusted commenter's email address **and** display name
  could post as "trusted"; reports, the checks above and bans still apply. Confirming emails would mean sending a mail
  for each new commenter (possible with our mail server, not built).
- Someone who knows another reader's email address and display name can still learn whether that reader is trusted
  (a trusted comment appears at once). Bans are no longer revealed.
- Anyone can type someone else's email address into the form, so a waiting comment can appear in that person's
  record on the moderation screen ("this commenter: ... waiting"). Only confirming emails would prevent this.
- The new-commenter pause can still be triggered by someone with many different networks (about 30 IPv4 addresses
  or IPv6 /48s, each with 10 waiting comments). Moderators then clear it network by network with "Reject all
  waiting comments from this network".
- Rate limits are counted in the app's cache. With the file cache used today the counting is safe for one server;
  if the site ever runs on several servers, the cache must be shared (for example Redis) for the limits to hold.
- There are no reader accounts: a reader cannot edit or delete their own comment (they can ask the newsroom).
