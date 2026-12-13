# P0: editorial accuracy and publication control (audit brief of 2026-12-13)

Branch `claude/audit-p0-editorial-d6f844`. This note is for the owner first (plain English), then for engineers. It builds on the "no AI wording for readers" change (branch `claude/remove-ai-reader-label`), which ships first.

## In one paragraph (for Zebedee)

As you decided on 2026-12-13, the newsroom keeps publishing automatically, with no person approving each story, and readers see no "written by AI" wording. This change does the rest of the audit's P0 list. Each story shows **at most one** label, and only where it matters to readers: paid (sponsored) content, copy from a named news agency or partner, or a note that our staff later edited a newsroom story. Opinion and our own reporting need no label, because the byline and the type note already say it. Source lists show each repeated link **once** (the Francis Duru story listed 7 entries for 2 links; it will show 2), and original statements, reports by other outlets and other sources are listed under their own headings. There is a read-only list of published stories an editor may want to re-check first. Tests also prove that drafts and unpublished stories never leak into the sitemap, RSS, related stories, the public API or cached pages.

## Owner decisions

| # | Decision | Status |
|---|---|---|
| OD-1 | Human approval of every AI story before it publishes? | **Decided by you, 2026-12-13: no.** Not built. Automatic publishing continues (with NR-D1, MV-10 and "I am the Nigeria Mirror"). |
| OD-2 | Per-story "written by AI" label? | **Decided by you, 2026-12-13: remove.** Done in the separate first change (`claude/remove-ai-reader-label`). The editorial policy describes The Naija Mirror Newsroom in general terms. |
| OD-3 | Stories marked **"do not index"** still appear in related stories, section lists and the public API (they are kept out of sitemaps and RSS). The site has no separate "unlisted" state. Keep, or hide them from related stories and the API too? | Open. No change made. |

The single-source rule for Igbo and movement stories (PR #53) is untouched: such stories still carry "The Naija Mirror could not independently confirm" and still publish automatically.

## 1. Every way a story can be published or changed (entry-point map)

All story writes go through one class, `App\Services\Editorial\ArticleWorkflow` (approvals tied to the exact content, revision compare-and-swap, revisions and audit). No new approval rule is added (OD-1).

| # | Entry point | Code | Can it make a story public or change a live one? |
|---|---|---|---|
| E1 | Editor screen: new story, "Publish now", status menu (Published / Scheduled) | `Admin\ArticleController::store/update` → `ArticleWorkflow::create/update` | Yes. Single-editor mode (production) records the publishing editor's approval of that exact version. |
| E2 | Editor screen: "Approve this version" / "Request changes" | `ArticleController::review` → `ArticleWorkflow::decide` | Records who approved which content |
| E3 | Editor screen: restore an earlier revision | `ArticleController::restore` → `restore` → `update` | Yes (content of a live story) |
| E4 | Bulk actions (review, draft, archive, move section) | `ArticleController::bulk` → `update` | Moving a live story changes it; bulk cannot publish |
| E5 | Owner screen: unpublish a newsroom story | `Admin\NewsroomDeskController::unpublish` → `update` (archive) | Takes down only |
| E6 | Scheduled publication (every minute) | `articles:publish-due` → `ArticleWorkflow::publishDue` | A scheduled story goes live at its time (visibility is checked on each request) |
| E7 | Newsroom API: publish a package | `POST /api/newsroom/v1/packages/{id}/publish` → `NewsroomPublisher::publish` → `create` + `update` | Yes, automatically after the newsroom checks (G1–G8) |
| E8 | Newsroom API: corrections | `POST /stories/{id}/corrections` | Adds a public note at once |
| E9 | Newsroom API: unpublish (optionally a retraction) | `POST /stories/{id}/unpublish` → `update` (archive) | Takes down; a retraction note is public text |
| E10 | Newsroom API: restore | `POST /stories/{id}/restore` → `restore` → `update` | Yes |
| E11 | Newsroom API: add a cover photo | `POST /stories/{id}/cover` → `NewsroomCovers::attach` → `update` | Changes a live story |
| E12 | Sources and live updates added in the editor | `Admin\ArticleExtrasController` | Changes a live story; people only; every change is a revision |
| E13 | `newsroom:account --convert` | `ArticleWorkflow::markAiGenerated` | Marks old stories as the newsroom's; does not publish |
| E14 | Queues and jobs | `SyncArticleSearch`, `SendNewsletter*`, `TranscodeVideo`, `SyncGoogleData` | No job publishes a story. The search index only ranks; results are filtered by the database's "visible" rule |
| E15 | Imports | `Services\Data\CsvImporter` (datasets only) | No article import exists |
| E16 | Direct database edits outside the workflow | `ArticleExtrasController` (`content_updated_at`, `live_ended_at` only), `NewsroomController::correct` (`content_updated_at`) | Dates only, never status or text |

## 2. Labels (one per story)

`App\Support\Disclosure::for($article)` picks at most one notice, worked out from the stored record each time (nothing about a past story is rewritten):

* **paid**: sponsored content, "Sponsored content, paid for by X. Our journalists were not involved in producing it." (the sentence readers have always seen, without any AI wording);
* **agency**: "This report is copy from X, published by The Naija Mirror.", from the new optional editor field "Where the copy came from" (`provenance = agency`, `provenance_source` = the agency or partner name);
* **edited**: a story by The Naija Mirror Newsroom that our staff later edited, "This story was later edited by our staff.";
* **opinion** and **staff**: no notice (the byline and the type note under it say it).

Before, a sponsored story written with AI showed two notices; now every story shows at most one. Existing stories get `provenance = null`, which leaves their content hash unchanged, so no earlier approval stops applying.

## 3. Sources panel

* An entry repeated word for word (same address, title, publisher and type; only the address's scheme and host ignore letter case, and a "#page=3" part counts) is listed once (`ArticleSource::distinctForReaders`); nothing is deleted. A different page, even at the same outlet, stays listed.
* New newsroom stories: a repeated package entry is recorded once (`NewsroomPublisher`; audit context `repeats_skipped`).
* When a story cites more than one kind of source, they are listed under neutral headings: "Original statements and records" (official, document, data, interview, movement statement), "Reports by other outlets" (type media) and "Other sources" (type other, such as an official's social post). The headings make no claim about confirmation. With one kind only, the list is shown as before, without a heading.
* The example story `/news/nollywood-actor-francis-duru-buried-in-imo` had 7 entries for 2 links (live HTML fetched 2026-12-13); it will show 2.

## 4. Re-check list for published stories (read only)

`php artisan editorial:recheck-backlog [--days=30] [--limit=100] [--all] [--csv]` lists, most urgent first: home page lead and top stories, featured stories and recent public stories on elections, health, money, allegations or safety (found by words in the headline, standfirst and section: a way to sort, not a finding), with flags such as "by the automated newsroom, not edited by staff", "one source website only", "reference entries repeated" and "reports only". It changes nothing: no delete, no noindex, no date change (tested: no audit, revision or article row changes).

## 5. Leaks of unpublished stories

Tested (`DisclosureAndSourcesTest::test_unpublished_stories_never_leak_…`): drafts, stories in review, future-scheduled, embargoed and archived stories do not appear in the sitemap, the news sitemap, RSS, related stories, the public API list or detail, or cached lists; their pages answer 404 or 410; taking a story down removes it from cached feeds at once. "Do not index" stories stay out of sitemaps and RSS (OD-3 for the rest).

## 6. Migrations and rollout risk

* One additive migration, `2026_12_13_000100_article_provenance`: `articles.provenance`, `articles.provenance_source`, both nullable. No data is changed. `down()` drops the two columns.
* Risk: low. Visible changes are the single label, de-duplicated source lists and source headings on stories that cite more than one kind of source.

## 7. Rollback

1. Redeploy the previous image. The two new columns are nullable and unknown to the old code, so the old image runs with them in place; no down-migration is needed.
2. If wanted: `php artisan migrate:rollback --step=1` drops them (any "where the copy came from" choices made since are then lost).

## Findings (reproduced, fixed, not verified)

| Finding | Status |
|---|---|
| Duplicated AI wording on story pages | Removed altogether by the owner decision (first change). |
| Repeated reference entries (7 entries, 2 links on the example) | Reproduced; fixed in display and for new newsroom stories. |
| Two notices on a sponsored story written with AI | Fixed: one label. |
| "Do not index" stories appear in related stories and the public API | Confirmed in code (`visible()` there, `indexable()` for sitemaps and RSS); not changed (OD-3). |
| Drafts, stories in review, future-scheduled, embargoed and archived stories in sitemap, news sitemap, RSS, related stories, API or cached lists | Not reproduced: tests show none leak. |
| Human-review gate (built first in this branch, then dropped on the owner's decision of 2026-12-13) | Not in this change. A local backup of that work exists only on the developer's machine (branch `p0-gate-backup`, never pushed). |
