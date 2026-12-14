# SEO programme: rollback plan

Every change can be undone in two ways:

1. **Quickest:** redeploy the previous image. Coolify keeps it; the rollback tag is noted in `docs/HANDOVER.md` for each release.
2. **Targeted:** revert one PR's merge commit on `main`, wait for CI, then release.

| PR | What a rollback does | Data |
|---|---|---|
| 65 | Pages go back to their own robots values; empty pages are indexable again; `/news/x/` answers 200 again; section feeds disappear (404) | none |
| 66 | Structured data goes back to stories, home, authors and hubs only | none |
| 67 | The editor loses the preview and search checks; publishing is unaffected either way | none |
| 68 | The `seo:*` commands and the 05:10 schedule disappear. Old reports stay in `storage/app/private/seo/reports/`, unused (delete by hand if wanted) | none |
| 69 | The new syncs, the PageSpeed form and the analytics sections disappear. An older image ignores the three new tables. To remove them as well, run `php artisan migrate:rollback --step=1` **on this release, before** deploying the older image. A saved PageSpeed key stays encrypted in `integrations` until removed | migration `2026_12_14_000300` |
| 70 | Admin → SEO reports disappears; reports stay on disk | none |
| 71 | State pages disappear (404); `/topics/<state>` shows the topic page again | none |

Order: roll back in the reverse of the merge order. PR 70 depends on PR 68, so revert 70 before 68.

After any rollback:

- check the home page, one story and `sitemap.xml` answer 200;
- run `php artisan route:list | grep seo` to confirm what is left.
