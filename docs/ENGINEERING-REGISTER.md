# Engineering task register

This is the running list of the work done and the work still open on The Naija Mirror. It is kept up to date with every release.
- Every entry says what changed, the evidence for it (commit, CI run, release log) and what still blocks it.
- Status words: **live** (released to production and checked), **merged** (on `main`, not released), **in review** (PR open), **in progress** (being built), **blocked** (waiting on something named).
- The owner's brief behind this register: "Enterprise Engineering Takeover, Global Expansion, SEO and Commercial Growth" (2026-12-14). Its acceptance criteria are at the bottom.

## Live site

| | |
|---|---|
| Live image | `sha-5de0754b46ba` (PR #64), released 2026-12-15 11:34Z |
| Rollback | `ssh kvm4 /root/bin/naija-mirror-deploy production sha-a2435bc4b0b2` (PR #82), then `sha-046c9afd545a` (PR #79). Rolling back past PR #82 leaves the empty `featured_at` column (harmless); past PR #76 leaves its tables in place (harmless); see the migration's down() only with a backup |
| Backup before release | `/var/log/naija-mirror-backup.log`: `2026-12-15T11:34:39Z production ok tables=96 db=1.9M uploads=1.2G` (before PR #64); `2026-12-15T10:49:51Z production ok tables=96` (before PR #82 and its migration); `2026-12-15T10:17:01Z production ok tables=96` (before PR #79); `2026-12-15T10:02:02Z production ok tables=93` (before PR #76 and its migration) |
| Server newsroom | runner rebuilt from `046c9af` on 2026-12-15 10:17Z (PR #79 correction and retraction rules; self-check 27/27, exit 0; no providers.json, so the provider is Claude Code as before); desk folders for oceania, science and accountability made, owned 10001:10000 like the other desks (desks stay off); previous image tagged `naija-mirror-newsroom-runner:previous` (roll back: `docs/newsroom/SERVER-RUNNER.md`, "Roll back an update") |

## Done

| Date | Work | Evidence | Status |
|---|---|---|---|
| 2026-12-15 | PR #64: MV-10 traceable unlinked sources and noindex rules. A source the reader sees unlinked (a movement statement) is never linked anywhere else: second sources, text, corrections, public copies, profile links, including through redirects, archive copies, short links, encoded hosts and look-alike letters (RULES_VERSION 9). The site-wide list is kept warm by `newsroom:warm-unlinked-pages` every minute | head `3bbec10`, merge `5de0754`. Eight review rounds plus a final regression gate against main (56-story render diff, timings, lock behaviour; one regression G64-1 fixed). CI 10 green; image `49529639170` green. Staging and production: home, feeds, sitemaps, corrections, movements and an author page answer 200; warm-up built 9 page forms from 233 stories; scheduler lists the task | **live** |
| 2026-12-15 | PR #82: the homepage lead no longer sticks. A chosen lead, a story ticked as lead, pinned top stories and Nigeria & South East picks lead for `HOME_LEAD_MAX_HOURS` (24) after the later of publication and the person's choice (`featured_at`, set only by a person, never by the AI desk). Owner's complaint: one story led for three days | head `3397976`, merge `df1c71d`, released as `sha-a2435bc4b0b2` (with docs PR #83). CI 10 green. Migration `2026_12_15_000100_articles_featured_at` (additive) after a backup. Production: the stuck lead (NIS cyberattack) gave way to the newest Nigeria story | **live** |
| 2026-12-15 | PR #79: security audit (`docs/security/AUDIT-2026-12.md`: 0 critical, 1 high fixed, 3 medium and 14 low listed). The desk switch and pause now stop AI corrections and restores; the server enforces 5 corrections and 1 retraction note a day; a false story is always taken down (past the limit or when busy, without the note, and the desk pauses); corrections carry the checked story revision; restores are locked, limited to 5 a day and refused before the latest correction | head `ce0b541`, merge `046c9af`. Three review rounds (Claude review plus adversarial verifier, including a real end-to-end run of nm-run against the app); Codex bot and commit security review findings fixed. CI 12 green; image `49515892072` green. Staging and production: home, feed, sitemaps, corrections answer 200, no errors | **live** |
| 2026-12-15 | PR #76: advertising audit and self-service advertiser portal (invited advertiser accounts with two-step sign-in, campaigns, creatives, reports, invoices, sponsored requests drafted by editors). Sponsored stories say "Paid for by" the sponsor, carry no journalist byline and are kept off author pages; paid links are rel=sponsored. Payment providers prepared but switched off | head `8af5ce9`, merge `f6284cd`. Three review rounds (Claude review plus adversarial verifier; GPT-6-Astra; Codex bot). CI 10 green; image `49512875947` green. Migration `2026_12_14_001100_advertiser_portal` ran on staging and production after a backup. Production: `/advertiser` sends a signed-out visitor to `/login`; a normal story keeps its byline | **live** |
| 2026-12-15 | PR #77: the newsroom runner can use other AI providers (OpenAI-compatible, Codex) behind one adapter; Claude Code stays the default and the others are switched off; token and money caps, usage records, key-file and network guards | head `0f5abf5`, merge `599369e`. Three review rounds (Claude review plus adversarial verifier; GPT-6-Astra; Codex bot), all confirmed findings fixed with failing-first tests; Claude-code dry run identical to main. CI 12 green incl. runner image; image `49478094743` green. Released after the main desk run (18 published). Staging and production: home, feed, sitemaps, movements hub answer 200, no errors | **live** |
| 2026-12-15 | PR #78: worldwide local outlets (Europe and the Pacific) and sources by subject, three new desks (Oceania, Science, Accountability) that stay switched off, paywall notes on 41 sources, France, Portugal, Spain and the UK kept out of movement story lists | head `b5f6d29`, merge `aee7b58`. Claude review plus adversarial verifier on `ecf7570` (no blockers; 5 fixes made on `b5f6d29` and checked); CI 12 green; main checks `49428417604` and runner `49428417612` green; image `49429438063` green. Staging: home, movements hub, Spain and New Caledonia country pages, feed and news sitemap answer 200, `/autonomist-movements/spain` and `/france` 404 as designed, no errors in the log. Production: same checks after release | **live** |
| 2026-12-14 | PR #73 (ChatGPT's work): about and editorial-policy pages stay out of the sitemap while their text is empty, matching their noindex; sitemap pieces capped at 50,000 addresses; discovery desk told to look harder for under-reported local and regional news without weakening sourcing rules | commits `ae274e2`, `deaafcb`, `6af0b42`; merge `6d91e18`. CI: run `49396491288` (PHP 8.3/8.4 on SQLite and MariaDB), Playwright with axe, plugin and runner tests, runner image build: all 13 green on `6af0b42`. Main checks `49399099190` green; image `49401242107` green. Reviews: Claude review of the diff and a GPT-6-Astra review (PASS, no findings) | **live** |
| 2026-12-14 | Staging checked before production: home, about, editorial policy, contact, corrections, sitemaps, news sitemap and feed answer 200, no errors in the log. Production checked after release: same pages answer 200; the sitemap's pages part lists about, editorial policy, corrections and contact; a news-sitemap story opens | release log above | **live** |
| 2026-12-14 | PR #62 (noindex rules, traceable unlinked sources) | `sha-ff125949a93c` | **live** |
| 2026-12-14 | PRs #59, #61, #50, #63 | `sha-21ec2d8ce9f9` | **live** |

## Open

| ID | Work | Where | Status / blocker |
|---|---|---|---|
| ENG-01 | MV-10 follow-up: a movement's page or website must never show as a link or readable address under any spelling (fact-check claim link, live updates, Facebook and X mobile and alias forms, linked copies, author pages) | PR #64 | **in review**: round 5 being fixed (a Telegram channel saved as `t.me/s/...`; capital letters in video IDs) |
| ENG-02 | SEO programme: indexing rules, schema, editorial tooling, site checks, Search Console detail, SEO centre, states hubs, docs | PRs #65 to #72 | **in review**: review findings being fixed; needs one owner approval before going live |
| ENG-03 | Global newsroom: regions and subjects (Eurasia, Caribbean, Pacific, Indigenous, science, business, accountability, Igbo diaspora), more local and regional sources; no empty hubs | session "Global newsroom expansion" | **live** (PR #78); still thin: some Pacific islands, UK, Spain, Greece, diaspora and Indigenous sources outside a few regions |
| ENG-04 | AI newsroom that can use more than one AI provider (Claude Code stays the default; OpenAI-compatible and Codex providers off by default), plus checks on the safety and cost controls | session "Provider-independent AI newsroom adapter" | **live** (PR #77), other providers off. The owner must choose any provider or spending |
| ENG-05 | Advertising: audit of the existing ad manager, then an advertiser portal (accounts, campaigns, approval, budgets, counting, reports, invoices, sponsored labels); payment providers prepared but off | session "Advertising audit and self-service advertiser portal" | **live** (PR #76), payments off. The owner must decide the payment provider, prices and advertiser terms |
| ENG-06 | Security audit of everything, with fixes for every confirmed critical or high finding | session "Enterprise security audit" | **live** (PR #79); medium findings SEC-M1 (MFA changes need a password re-check), SEC-M2 (fact-check verdicts need a second person), SEC-M3 (pin CI actions, separate image build cache) still open |
| ENG-07 | Front page refresh and the new editorial sections (Beyond the Headlines, Global Watch, The Unreported World, Africa Unfiltered, Global Investigations, Power & Accountability, Heritage & Identity, Science & Innovation) | not started | **blocked** until PRs #65 to #72 merge, because they change the same templates. A section opens only once it has real stories, so it is never an empty indexed page |
| ENG-08 | Google Discover eligibility, automatic internal links, image SEO, and the SEO dashboard working from real data | SEO session, as a follow-up to #65 to #72 | **in progress** |
| ENG-09 | Restore drill repeated after this round of releases | — | open |
| ENG-10 | Search Console: point the feed at `/feed-index.xml` instead of `/feed.xml` | owner | **owner action** |
| ENG-11 | Legal and publisher identity, staff list, social accounts, security contact, HSTS, Google connection | owner | **owner input needed** |

## Acceptance criteria (owner brief, 2026-12-14)

| Criterion | State |
|---|---|
| No unresolved critical security problems | met for the audit of 2026-12 (0 critical; the 1 high fixed in PR #79); 3 medium open (SEC-M1 to M3) |
| All required automated tests pass | yes for `main` at `6d91e18` (CI above) |
| No broken story addresses | checked on each release; old `/article/...` links forward |
| No loss of stories, users or media | backups before every release; the restore drill passed earlier (ENG-09 repeats it) |
| Valid structured data | ENG-02 |
| Correct Google News sitemap | live at `/news-sitemap.xml`; further checks in ENG-02 and ENG-08 |
| Reliable AI publishing | server newsroom running on its timetable; last main run 2026-12-14: 17 published |
| Working advertising administration | ad manager and advertiser portal live (PR #76); payments off until the owner chooses a provider |
| Backup and restore checked | nightly backups; ENG-09 |
| Accessible on phone and desktop | Playwright with axe on every PR; ENG-07 |
| Written production rollback | above, and `docs/HANDOVER.md` |
