# SEO programme: test evidence (phase 15)

All counts below were read from tool output on 2026-12-14. "Local" means this Windows machine, PHP 8.3.37, PHPUnit 12.5.45, SQLite. "CI" means GitHub Actions on the PR: PHP 8.3 and 8.4 on SQLite and MariaDB, with a migration rollback round-trip, plus Playwright with axe.

## Per pull request

| PR | Head | New tests | Local full suite on that head | CI |
|---|---|---|---|---|
| 65 indexing directives | `1ea883b8` | `SeoIndexingDirectivesTest` 11, `Politics/PoliticsIndexingTest` 3 | 837 tests, 12,512 assertions, 1 error, 5 skipped | 10/10 green |
| 66 structured data | `e9589be6` | `StructuredDataPagesTest` 9 | 832 tests, 12,506 assertions, 1 error, 5 skipped | 10/10 green |
| 67 editor search checks | `7ff7855b` | `ArticleSeoInspectorTest` 8 | 831 tests, 12,452 assertions, 1 error, 5 skipped | 10/10 green |
| 68 seo:* checks | `c9de61f2` | `SeoAuditCommandTest` 14 | 837 tests, 12,494 assertions, 1 error, 5 skipped, run before the last test-only edit of `SeoAuditCommandTest`, which was then re-run alone (14/14) | 10/10 green |
| 69 Google data | `63cc51c7` | `GoogleSeoDataTest` 10 | 833 tests, 12,468 assertions, 1 error, 5 skipped | 10/10 green |
| 70 SEO centre | `730c27df` | `SeoReportsCentreTest` 8 | 845 tests, 12,550 assertions, 1 error, 5 skipped (includes PR 68, merged in) | 10/10 green |
| 71 Nigerian states | `36068cab` | `NigerianStatesTest` 8 | 831 tests, 12,558 assertions, 1 error, 5 skipped | 10/10 green |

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
