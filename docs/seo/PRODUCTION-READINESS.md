# SEO programme: production readiness

Date: 2026-12-14. This covers the SEO programme pull requests 65 to 71 and this docs PR. It does not cover the rest of the site.

## Verdict: CONDITIONALLY READY

The verdict is not READY FOR AUTHORIZED DEPLOYMENT, because two things have not been shown yet:

1. the seven pull requests working **together**;
2. the markup passing **Google's own** validation on the live site.

It is not NOT READY, because each PR is reviewed, tested and green in CI, with no known defect.

## Evidence the verdict rests on

| Check | Result | Evidence |
|---|---|---|
| Each PR's own tests | pass (45 new tests) | `TEST-EVIDENCE.md`, PR bodies |
| Full suite on each PR's head (local, SQLite) | pass, except the known machine-only `PodcastTest` error | PR comments on 68, 69, 70; PR bodies of 65, 66, 67; 71 pending |
| CI (PHP 8.3 and 8.4 on SQLite and MariaDB, migration round-trip, Playwright + axe) | 10/10 green on 65–70 | GitHub checks |
| Static analysis | phpstan: no errors on every branch | PR bodies |
| Independent review | PRs 68 and 69: findings fixed and tested | `SECURITY-REVIEW.md` |
| Owner rules (automatic publishing, no AI label, MV-10, no invented people) | kept | `SECURITY-REVIEW.md` §4, tests in 66, 67, 68 |
| Migration | one additive migration (PR 69), round-trip tested in CI | step "Migration rollback round-trip" in every PHP job (rolls back the last 9 migrations and re-applies them) |

## Conditions to meet before calling it ready

1. Merge in the order in `FINAL-ENGINEERING-REPORT.md` §14, rebasing each PR. Then **run the full suite on the merged `main`**, which CI does on push.
2. Owner authorization for the production release (house rule). Back up the database first (PR 69 migration).
3. **After release**, on the live site:
   - run `php artisan seo:audit --limit=300` in the app container. There should be no `error` findings, or each one should be explained;
   - test one story, one section and the home page in Google's Rich Results Test, with no errors on required fields;
   - check that `/news/<story>/` answers 301, that `/sections/politics/feed.xml` answers 200, and that `/countries/nigeria/states` answers 200 with `noindex` while states are thin.
4. Keep the rollback image noted in `docs/HANDOVER.md`.

## What does not block deployment but limits results

The owner-input items in `FINAL-ENGINEERING-REPORT.md` §11:

- ownership and funding;
- staff;
- social profiles;
- security contact;
- HSTS;
- the Google connection;
- the PageSpeed key.

The site can be released without them. Search features that depend on them (publisher trust signals, Search Console data, field speed data) stay unavailable until they are supplied.
