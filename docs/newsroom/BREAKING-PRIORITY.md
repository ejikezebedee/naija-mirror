# Breaking news priority (2 January 2027)

## Incident

The live article about renewed US/Israeli strikes on Iran was published at 02:17 WAT and updated at 10:00 WAT. The front page nevertheless led with an Arsenal team update. The original homepage logic prioritised featured stories, home-desk stories and photography, independently of the news engine's breaking label.

## Corrective implementation

- Every five minutes, the existing Laravel scheduler reads the general news engine's chosen-story list. It never writes to the engine, calls a paid provider, overrides the publishing switch, or bypasses verification. The existing external engine remains responsible for source collection and article updates; its monitoring code describes a roughly one-minute wait after each turn.
- A designated breaking event must point to the exact canonical URL of an already-public news article, not a pending package or external URL. The automatic promotion requires two distinct registered media domains with checked proof; the narrow local fallback for a confirmed high-impact headline requires three. Multiple outlets can still repeat the same wire report; domain count is not proof of independent reporting.
- Automatically created breaking alerts use the existing non-sign-in Newsroom system account, existing audited alert model, and existing front-page controls. An explicit editor lead remains first; manually issued breaking alerts come before automatic ones; active breaking alerts outrank automatic featured, home-desk and photograph criteria. No article is republished. No schema migration is necessary.
- Eligibility excludes draft, embargoed, expired, members-only, retracted, sports/football, entertainment and opinion stories from automatic promotion. An alert lasts up to three hours, never later than 12 hours from publication. Ending it in the office suppresses automatic recreation for that article. A manual alert for the article supersedes it.
- Delayed engine-designated breaking events (30 minutes or more, within a day) trigger one existing newsroom notification per event per day, including when a story awaits human review; they never override that review. The collection/read failure is logged and the local fallback remains available.
- Config rollback: set AUTO_BREAKING_NEWS=false and rebuild the normal config cache; automatic banners/leads and monitor stop, existing manual controls and publisher remain. Public page/cache expiry follows existing cache settings. The scheduler has no external calls when disabled.
- Follow-up articles and discovery source management remain in the separate news engine, whose source code and live settings are not in this site repository. This change does not invent a second writer or generate speculative Nigeria/Africa analysis; newsroom review can decide that follow-up.

## Acceptance

Run the new BreakingPriorityTest feature suite and existing FrontPage, cache, newsroom publishing, and scheduler suites on both supported databases. Verify an Iran-like article with registered source records and a separately verified package beats a newer featured sports story (unless explicitly curated by an editor); verify manual overrides, ending, expiry, delay notification, URL matching and duplicate protection. On staging only, simulate this with fixture stories, check the desktop and phone front pages and the breaking bar, inspect the scheduled command, compare editorial queues; then obtain owner release approval, deploy the named image and verify production without republishing the incident.

## CI evidence

The first standard CI run blocked at Composer audit due to pre-existing CBOR advisory GHSA-g5f9-xc77-6mhq. An isolated read-only GitHub Actions resolver generated the minimal 3.5.0 → 3.5.2 lockfile change and passed `composer validate --strict`, `composer audit --locked`, and the focused SQLite regression suite (8 tests, 46 assertions; run 53282037669). The resolver workflow is not part of this release. Full CI and staging verification remain separate gates.
