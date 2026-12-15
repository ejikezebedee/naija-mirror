# SEO architecture

How search works in the code once PRs 65 to 71 are merged. Items marked "(PR n)" exist only after that PR is merged.

## Addresses and indexing

- **One address per page.**
  - Routes have no trailing slash; `RedirectTrailingSlash` sends 301 to the address without it (PR 65).
  - Old story slugs redirect through `article_slug_history`.
  - Staff redirects (`/admin/redirects`) have cycle detection.
  - Topics that stand for a country or a Nigerian state forward to that page (`Tag::url`; states in PR 71).
- **Robots.**
  - Every indexable page sends `App\Support\Robots::INDEX` (`index,follow,max-image-preview:large,max-snippet:-1`) (PR 65).
  - Empty or thin pages send `noindex,follow`: listings under three stories, empty data pages, and state pages under three stories.
  - Previews, search, and stories marked "Don't show in Google" are noindex.
  - Nothing is indexable while `site.indexable` is false (staging).
- **Sitemaps.**
  - `SitemapService` builds the index and its shards (`pages`, `politics`, `articles-N`); `news-sitemap.xml` covers the last two days, at most 1,000 entries.
  - A page is listed exactly when it is indexable.
  - Image entries come only from approved public media.
  - Movement websites are never listed.
- **Feeds.** `/feed.xml`, `/feed-index.xml`, the podcast feed, and one feed per section (PR 65).

## Structured data

`App\Services\Seo\SchemaBuilder` builds every JSON-LD block, and `partials/json-ld.blade.php` prints it:

- NewsArticle and its subtypes on stories;
- Organization and WebSite;
- Person or Organization authors;
- BreadcrumbList;
- WebPage, CollectionPage and PodcastSeries (PR 66).

Every URL passes `MovementUrlGuard` (PR 66). Specification: `STRUCTURED-DATA-SPECIFICATION.md`.

## Quality checks

| Layer | Class | Where it shows | Effect |
|---|---|---|---|
| Per story | `ArticleSeoInspector` (PR 67) | Editor "Search checks", `/admin/seo` | advice only |
| Site configuration | `SeoAuditor` | `/admin/seo` | advice |
| Whole site, as Google reads it | `SiteChecker` and `seo:audit` (PR 68) | reports on disk, Admin → SEO reports (PR 70) | report; `--fail-on` exit code |
| Newsroom submissions | `EditorialGates` G7 | newsroom API | refuses a package that fails |

## Data from Google

`GoogleClient` handles read-only OAuth with an encrypted refresh token. `SyncGoogleData`, run daily by `analytics:sync`, imports:

- Search Console pages;
- Search Console queries, devices and countries, and sitemap status (PR 69);
- GA4.

`PageSpeedClient` and `seo:pagespeed` take weekly readings once a key is saved (PR 69). Admin → Analytics shows each source with its own definition and date.

## Places

- **Countries:** `config/coverage.php`, `App\Support\Coverage`, `/countries/<slug>`.
- **Nigerian states and the FCT:** `config/nigeria.php`, `App\Support\NigerianStates`, `/countries/nigeria/states` and `/countries/nigeria/<state>` (PR 71).
- **Hubs:** `config/hubs.php`.
- **Igbo News:** `config/igbo.php`.

All are built on the one topic (tag) system.
