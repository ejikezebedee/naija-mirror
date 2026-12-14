# SEO programme: test evidence (phase 15)

All counts below were read from tool output on 2026-12-14. "Local" means this Windows machine, PHP 8.3.37, PHPUnit 12.5.45, SQLite. "CI" means GitHub Actions on the PR: PHP 8.3 and 8.4 on SQLite and MariaDB, with a migration rollback round-trip, plus Playwright with axe.

## Per pull request

| PR | Head | New tests (assertions) | Local full suite on that head | CI |
|---|---|---|---|---|
| 65 indexing directives | `efeac4a2` | `SeoIndexingDirectivesTest` 8 | 829 tests, 1 error (first commit); targeted suites on the final commit | 10/10 green |
| 66 structured data | `fb168de7` | `StructuredDataPagesTest` 5 (52) | 828 tests, 12,444 assertions, 1 error, 5 skipped | 10/10 green |
| 67 editor search checks | `2d69a8fb` | `ArticleSeoInspectorTest` 6 (32) | 829 tests, 12,424 assertions, 1 error, 5 skipped | 10/10 green |
| 68 seo:* checks | `d7e8bbe0` | `SeoAuditCommandTest` 10 (76) | 833 tests, 12,468 assertions, 1 error, 5 skipped (clean tree) | 10/10 green |
| 69 Google data | `6ebf1971` | `GoogleSeoDataTest` 8 | 831 tests, 12,450 assertions, 1 error, 5 skipped (clean tree) | 10/10 green |
| 70 SEO centre | `dfe1f9f0` | `SeoReportsCentreTest` 4 (41) | 837 tests, 12,509 assertions, 1 error, 5 skipped (clean tree) | 10/10 green |
| 71 Nigerian states | `6781c06` | `NigerianStatesTest` 4 (110) | 827 tests, 12,502 assertions, 1 error, 5 skipped (clean tree) | 10/10 green |

In every local run, the one error is `PodcastTest::test_a_crafted_m4a_that_exhausted_memory_in_getid3_1_9_28_is_refused_with_a_plain_message`. It fails only on this machine and passes in CI. The 5 skips already existed.

phpstan (Larastan) reported no errors on every branch, and no baseline entries were added.

## What kind of evidence each is

- **Feature tests (real app, SQLite):** PRs 65, 66, 67, 68, 70 and 71. Pages are rendered by the real kernel, and reports are written by the real command.
- **Simulation:** the Google tests in PR 69 replace Google with `Http::fake`. They prove request shape, storage, limits and refusals. They are **not** evidence of a working live connection; that needs the owner's connection (`GOOGLE-INTEGRATION.md`).
- **Browser:** the SERP preview in PR 67 was checked with local Playwright against a test page: initial render, live edits, 155-character clipping, empty-slug fallback, no page errors. CI's Playwright + axe suite ran on every PR.
- **Static review:** an independent reviewer read PRs 68 and 69 (`SECURITY-REVIEW.md`). It ran nothing.

## Not done yet

- A full suite on the **merged** state of all PRs. CI runs it when the merges reach `main`.
- Google's Rich Results Test on the live site after release.
- Any run of `seo:audit` or `seo:pagespeed` on the production server.
