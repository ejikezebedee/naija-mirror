# SEO automation runbook

SEO programme, phase 13. These commands check the site the way Google reads it. They only read: they render pages inside the application, fetch nothing from outside it and change nothing in the database.

## Commands

| Command | What it checks |
|---|---|
| `php artisan seo:audit` | Everything below. Writes a JSON and a Markdown report. |
| `seo:generate-report` | Same as `seo:audit`. |
| `seo:validate-sitemaps` | The sitemap index and its shards: valid XML, at most 50,000 addresses per file, only this website's https addresses, no duplicates, valid `lastmod` dates not in the future. The news sitemap: at most 1,000 stories, each with a title and a publication date within the last two days. |
| `seo:check-canonicals` and `seo:check-metadata` | For each sitemap page: it answers 200, has exactly one canonical address equal to its own, has no `noindex` (in the page or in an `X-Robots-Tag` header), has a title, a meta description and one h1, and (for stories) a sharing image. Reports duplicate titles and descriptions across pages. |
| `seo:validate-schema` | The JSON-LD on each sitemap page: valid JSON, a schema.org `@context`, a `@type` on every item, and headline, date, author, publisher (and preferably image) on articles. MV-10: any movement website address inside it is an error. |
| `seo:check-links` | Internal links on sitemap pages: broken targets (4xx/5xx) and redirect chains are errors; a link that forwards once is a note. Uploaded files (`/storage/...`) and other files the web server serves directly are looked up on disk instead of rendered; a missing one is an error. Outside links are counted and **never fetched**. A link to a movement's website is an error (MV-10); the report names the page, never the address. |
| `seo:check-images` | Images without alt text or width/height. |
| `seo:content-health` | The story checks from the SEO page (`/admin/seo`): titles, descriptions, sources, lead photo, tags, links to stories that are not public, unapproved body images, plus the site checks (publisher identity, policies). |

Options for every command:

- `--limit=N`: the most sitemap pages, link targets and stories checked. Default 200, maximum 5,000. About half the sitemap pages go to the newest stories (by publication time) and the rest to the home page, sections and other pages, so a daily run always sees today's stories.
- `--fail-on=error|warn`: exit with code 1 when a finding at that level or worse exists, for CI or an alert. If another run holds the lock, nothing is checked, and with `--fail-on` the exit code is 3, so that run never passes as clean. Bad options give 2.
- `--no-save`: print only; write no report.

`seo:audit` also takes `--only=sitemaps --only=links` and so on.

## Reports

Reports go to `storage/app/private/seo/reports/` on the local disk, as `YYYYMMDD-HHMMSS-audit.json` and `.md` (or named after the checks that ran). The newest 60 runs are kept.

- Each finding has a severity (`error`, `warn` or `info`), the check, a code, the page address, a message and a fingerprint.
- The fingerprint lets the next run of the same checks report how many findings are **new** and how many are **resolved**. A link finding is keyed by the linked address alone, so it stays the same finding when a different page is named first in "Linked from".
- The JSON schema is `naija-mirror-seo-report/1`.

## In the admin: SEO reports

Admin → **SEO reports** (`/admin/seo/reports`, for anyone with `seo.manage`) shows:

- the latest report: totals, the comparison with the previous run, and the findings filtered by level, check and text;
- the history of the kept runs;
- downloads as CSV (formula-safe), JSON or Markdown.

Each download is written to the audit log (`seo.report.exported`).

**Run checks now** queues one run of 200 pages for the queue worker (job `App\Jobs\RunSeoAudit`, `seo.audit.queued` in the audit log), with its own limit of 280 seconds and one try. It can be used at most once every 15 minutes for the whole site. The command's own lock still stops two runs at once; a queued run that fails or runs out of time releases it at once.

Only file names in the pattern the command writes can be opened, so a request cannot name any other file.

## Schedule

`seo:audit --limit=300` runs daily at 05:10, with `withoutOverlapping`. A cache lock also stops two runs at once (a second run says so and exits 0, or 3 with `--fail-on`). The lock expires by itself after 30 minutes, so a run killed half-way (a deploy, a crash) cannot block the next one for longer.

## Safety

- **No network.** Pages are rendered by the application's own HTTP kernel with a request for `APP_URL`. Outside links are never requested, so the commands cannot be aimed at another server (no SSRF) and never visit a movement's website.
- **No fake numbers.** A page rendered for checking is not a reading. While the checks run, the story-view counter ("Most read", the analytics pages, also used by the page cache) is replaced by one that records nothing. The browser beacon behind reader analytics does not run at all. A link to an old address in the redirects table is answered as usual, but its hit count on the Redirects page does not go up. Tests prove the counts stay at zero. The reports measure this site at this time; they are not ranking forecasts.
- **MV-10.** Movement websites are recognised by the same rules reader pages use: the known list, staff and newsroom marks, and any address that carries one, including an address on this site with one in its query. Every address in a report passes one filter: such an address is printed as "[movement website address withheld]".
- **Memory.** Page bodies are parsed once and not kept, so a large `--limit` does not hold the whole site in memory.

## Running by hand on the server

```
docker exec <app container> php artisan seo:audit --limit=300
```

Then read the Markdown file named in the output. A run over 300 pages takes about a minute on the current server (estimate, not yet measured there).

## Rollback

Revert the merge commit. The commands, the schedule entry and the reports folder go away; nothing else depends on them.
