# Structured data specification (Phase 3)

All JSON-LD comes from one class, `App\Services\Seo\SchemaBuilder`, and is written by `resources/views/partials/json-ld.blade.php`
(HTML-safe encoding, so no value can close the `<script>` element). Rules: markup describes only what the page shows
(Google: structured data must match visible content); nothing is invented (no ratings, reviews, credentials, authors or
dates the page does not show); one publisher entity per page (`<site>#publisher`), referenced by `@id`.

## Page types

| Page | Types | Built by | Notes |
|---|---|---|---|
| Home `/` | `WebSite` + `NewsMediaOrganization` | `website()` | No SearchAction (Google retired the sitelinks search box in 2024) |
| Story `/news/<slug>` | `NewsArticle` / `OpinionNewsArticle` / `AnalysisNewsArticle` / `BackgroundNewsArticle` / `LiveBlogPosting` / `AdvertiserContentArticle`, `BreadcrumbList`, publisher; `ClaimReview` for signed-off fact checks | `article()` | headline = visible H1; `datePublished` = first publication; `dateModified` only after a real content change; author = public profile (the newsroom desk is an `Organization`, never a `Person`); `image` only for an approved photo (the section illustration is never offered as the story's image) |
| Podcast episode | `PodcastEpisode` with `AudioObject`, `partOfSeries` | `podcastEpisode()` | |
| Podcast hub `/podcast` | `CollectionPage` + `PodcastSeries` (`<site>/podcast#series`, the same `@id` episodes name) | `podcastSeries()` | **new** |
| Section, sub-section, Politics, topic, country `/sections/..`, `/politics`, `/topics/..`, `/countries/..` | `CollectionPage` with `breadcrumb` and `mainEntity` = `ItemList` of the stories on that page (URLs only) | `collectionPage()` | **new**; trail = Home, parent section or region (as the page's kicker shows), page |
| Autonomist Movements hub and its country pages | `CollectionPage` | `collectionPage()` | **new**; lists only this site's story URLs |
| All sections `/sections` | `CollectionPage` | `collectionPage()` | **new** |
| About | `AboutPage` | `webPage()` | **new**; `dateModified` = the "last updated" date the page shows |
| Editorial policy, privacy, corrections | `WebPage` | `webPage()` | **new** |
| Contact | `ContactPage` | `webPage()` | **new** |
| Author profile `/authors/<slug>` | `ProfilePage` with `Person` (journalist) or `Organization` (newsroom desk) | `author.blade.php` | `sameAs` now passes the MV-10 guard |
| Coverage hub `/hubs/<slug>` | `CollectionPage` + `BreadcrumbList` | `hub.blade.php` | unchanged |
| Search `/search` | none | | noindex |

## MV-10 guard

Every address that comes from typed values goes through `App\Services\Seo\MovementUrlGuard` before it is put into JSON-LD:
the publisher's `sameAs` (Publisher settings), a person's profile links (`sameAs`), and a fact check's claim address
(`ClaimReview.itemReviewed.appearance`). An address is left out when:

* it is not a plain `http`/`https` address;
* its host is on the known movement list (`config/autonomist_movements.php`) or is any part of a website a story's source
  marks as a movement's (newsroom or staff "Yes"; the same rule as readers' pages: `ArticleSource::movementDomainsIn`,
  `readerAddresses`);
* it carries such an address in its path, query or user part (`PublicCopy::namedInAddress`, e.g. `?ref=ipob.org`).

Story addresses, section addresses and the publisher's own pages are this site's own and are not filtered.

## Validation

* Automated: `tests/Feature/StructuredDataPagesTest.php` parses every JSON-LD block and checks types, trails, list
  contents, the series `@id`, and the MV-10 cases. Story markup: `SeoAndPublicTest`, `SearchSignalsTest`.
* Live baseline (2026-12-14): all JSON-LD on 318 pages parsed; story properties checked (`BASELINE-AUDIT.md`).
* Google's Rich Results Test and the Schema.org validator need a browser on Google's site; run them on staging after
  release (owner or reviewer): one story, one section, `/about`, `/podcast`. Not done by this session.

## Not done (and why)

* Cropped 16x9 / 4x3 / 1x1 copies of story images: needs focal-point cropping (deferred in ADR "Not built").
* `VideoObject` for story videos: videos are self-hosted with captions; to be added with the video sitemap once a video is
  published (none is today).
* `Person` details beyond what a profile page shows (credentials, education): only with real, owner-approved staff bios.
