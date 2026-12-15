# SEO programme: production readiness

Date: 2026-12-14. This covers the SEO programme pull requests 65 to 71 and this docs PR. It does not cover the rest of the site.

## Verdict: CONDITIONALLY READY

The verdict is not READY FOR AUTHORIZED DEPLOYMENT, because two things have not been shown yet:

1. the seven pull requests working **together**;
2. the markup passing **Google's own** validation on the live site.

It is not NOT READY, because each PR is tested and green in CI, every finding of the independent AI review was fixed in a follow-up commit, and no defect is known. There is no review by a person and no GitHub review approval.

## Evidence the verdict rests on

| Check | Result | Evidence |
|---|---|---|
| Each PR's own tests | pass (71 new tests, plus 5 in PR 75) | `TEST-EVIDENCE.md`, PR bodies |
| Full suite on each PR's final head (local, SQLite) | pass, except the known machine-only `PodcastTest` error | `TEST-EVIDENCE.md` |
| CI (PHP 8.3 and 8.4 on SQLite and MariaDB, migration round-trip, Playwright + axe) | 10/10 green on 65–71 | GitHub checks |
| Static analysis | phpstan: no errors on every branch | PR bodies |
| Independent review | AI review of every PR by the coordinating session (static); all findings fixed in follow-up commits, with tests | `SECURITY-REVIEW.md`, the PRs' commit history |
| Owner rules (automatic publishing, no AI label, MV-10, no invented people) | kept | `SECURITY-REVIEW.md` §4, tests in 66, 67, 68 |
| Migrations | two additive migrations (PR 69: three tables; PR 66: one index), each round-trip tested in CI | step "Migration rollback round-trip" in every PHP job (rolls back the last 9 migrations and re-applies them) |

## Conditions to meet before calling it ready

1. Merge in the order in `FINAL-ENGINEERING-REPORT.md` §14, bringing each PR up to date by merging `main` into it (no rebase, no force-push) and resolving the conflicts listed in §12. Then **run the full suite on the merged `main`**, which CI does on push.
2. Release to **staging first** with `ssh kvm4 /root/bin/naija-mirror-deploy staging sha-<12>`, check it, then production with the owner's authorization (house rule). The script backs up the database before migrating.
3. **After release**, on the live site:
   - run `php artisan seo:audit --limit=300` in the app container. There should be no `error` findings, or each one should be explained;
   - test one story, one section and the home page in Google's Rich Results Test, with no errors on required fields;
   - check that `/news/<story>/` answers 301, that `/sections/politics/feed.xml` answers 200, and that `/countries/nigeria/states` answers 200 with `noindex` while states are thin.
4. Note the previous image tag from `/var/log/naija-mirror-deploy.log` before releasing; that is the rollback (`ROLLBACK-PLAN.md`).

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
