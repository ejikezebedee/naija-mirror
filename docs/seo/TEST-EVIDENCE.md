# SEO programme: test evidence (phase 15)

All counts below were read from tool output on 2026-12-14. "Local" means this Windows machine, PHP 8.3.37, PHPUnit 12.5.45, SQLite. "CI" means GitHub Actions on the PR: PHP 8.3 and 8.4 on SQLite and MariaDB, with a migration rollback round-trip, plus Playwright with axe.

## Per pull request

| PR | Head | New tests | Local full suite (on this head) | CI on the head |
|---|---|---|---|---|
| 65 indexing directives | `154726a9` | `SeoIndexingDirectivesTest` 11, `Politics/PoliticsIndexingTest` 3 | 1,006 tests, 15,109 assertions, 1 error, 5 skipped | 10/10 green |
| 66 structured data | `911934d0` | `StructuredDataPagesTest` 9 | 1,001 tests, 15,103 assertions, 1 error, 5 skipped | 10/10 green |
| 67 editor search checks | `39190e41` | `ArticleSeoInspectorTest` 8 | 1,000 tests, 15,049 assertions, 1 error, 5 skipped | 10/10 green |
| 68 seo:* checks | `c3955f2c` | `SeoAuditCommandTest` 14 | 1,006 tests, 15,094 assertions, 1 error, 5 skipped | 10/10 green |
| 69 Google data | `36baf723` | `GoogleSeoDataTest` 10 | 1,002 tests, 15,065 assertions, 1 error, 5 skipped | 10/10 green |
| 70 SEO centre | `0d54a61c` | `SeoReportsCentreTest` 8 | 1,014 tests, 15,150 assertions, 1 error, 5 skipped | 10/10 green |
| 71 Nigerian states | `526c681f` | `NigerianStatesTest` 8 | 1,000 tests, 15,155 assertions, 1 error, 5 skipped | 10/10 green |
| 75 Discover and images | `3f817979` | `SeoDiscoverImagesTest` 5 | 997 tests, 15,024 assertions, 1 error, 5 skipped | 10/10 green |

**After main was merged in (2026-12-15).** Main at `5de0754` (PRs 73, 76, 77, 78, 79, 82 and 64) was merged into every branch with normal merge commits. Conflicts: `CHANGELOG.md` everywhere (both sides kept); `routes/console.php` in 68 and 70 (both command blocks kept); in 66, `ArticleSource::booted` (a saved or deleted source now tells PR 64's `SiteUnlinkedPages` and still bumps the content version for `MovementUrlGuard`), the ClaimReview `appearance` (shown only when both PR 64's `ReaderText::mayLink` and `MovementUrlGuard` allow it) and the author page's `sameAs` (exactly the links PR 64's `ProfileLinks::shown` keeps, as on main: adding `MovementUrlGuard` there read the sources again on each view, which PR 64's test forbids). In 68 (and so 70), `SeoAuditCommandTest` was updated: since PR 64 the author page leaves a movement profile link out, so the test now asserts that, and shows the link check on staff-saved About text instead. PR 70 also merged PR 68's new head. The full suite and phpstan were then run locally on every final head (table above); PR 72 itself, docs only, ran 992 tests, 14,989 assertions, 1 error, 5 skipped on `87bdb53`.

In every local run, the one error is `PodcastTest::test_a_crafted_m4a_that_exhausted_memory_in_getid3_1_9_28_is_refused_with_a_plain_message`. It fails only on this machine and passes in CI. The 5 skips already existed.

phpstan (Larastan) reported no errors on every branch, and no baseline entries were added.

## What kind of evidence each is

- **Feature tests (real app, SQLite):** PRs 65, 66, 67, 68, 70 and 71. Pages are rendered by the real kernel, and reports are written by the real command.
- **Simulation:** the Google tests in PR 69 replace Google with `Http::fake`. They prove request shape, storage, limits and refusals. They are **not** evidence of a working live connection; that needs the owner's connection (`GOOGLE-INTEGRATION.md`).
- **Browser:** the SERP preview in PR 67 was checked with local Playwright against a test page: initial render, live edits, clipping, empty-slug fallback, no page errors. CI's Playwright + axe suite ran on every PR.
- **Review:** each PR was self-reviewed by its author, then reviewed by the coordinating session's independent AI review workflow, which read the diffs (static). Findings were fixed in follow-up commits with tests. No GitHub review approvals, no review by a person.

## Not done yet

- A full suite on the **merged** state of all PRs. CI runs it when the merges reach `main`.
- Google's Rich Results Test on the live site after release.
- Any run of `seo:audit` or `seo:pagespeed` on the production server.
