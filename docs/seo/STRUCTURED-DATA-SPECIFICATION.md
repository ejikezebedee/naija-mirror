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
| Podcast hub `/podcast` | `CollectionPage` + `PodcastSeries` (`<site>/podcast#series`, the same `@id` episodes name) | `podcastSeries()` | **new**; the `CollectionPage` `url` and `@id` are the page's canonical address (`/podcast?page=N` on later pages, as every listing); the series keeps one `@id` and `url` on every page |
| Section, sub-section, Politics, topic, country `/sections/..`, `/politics`, `/topics/..`, `/countries/..` | `CollectionPage` with `breadcrumb` and `mainEntity` = `ItemList` of the stories on that page (URLs only) | `collectionPage()` | **new**; trail = Home, parent section or region (as the page's kicker shows), page; stories marked "Don't show in Google" are left out of the list (see below) |
| Autonomist Movements hub and its country pages | `CollectionPage` | `collectionPage()` | **new**; lists only this site's story URLs, and none marked "Don't show in Google" |
| All sections `/sections` | `CollectionPage` | `collectionPage()` | **new** |
| About | `AboutPage` | `webPage()` | **new**; `dateModified` = the "last updated" date the page shows |
| Editorial policy, privacy, corrections | `WebPage` | `webPage()` | **new** |
| Contact | `ContactPage` | `webPage()` | **new** |
| Author profile `/authors/<slug>` | `ProfilePage` with `Person` (journalist) or `Organization` (newsroom desk) | `author.blade.php` | `sameAs` now passes the MV-10 guard |
| Coverage hub `/hubs/<slug>` | `CollectionPage` with `breadcrumb` | `collectionPage()` | now built in the same place: website and publisher named by `@id` (`#website`, `#publisher`), so the publisher is one entity, not a second unnamed copy |
| Search `/search` | none | | noindex |

## Stories kept out of Google

A story marked "Don't show in Google" (`articles.indexable = false`) is never in a listing's `ItemList`, on any listing
page (section, sub-section, Politics, topic, country, Autonomist Movements and its country pages). It is left out of the
list the same way it is left out of `sitemap.xml`, its shards, `news-sitemap.xml` and `/feed-index.xml` (the
`indexable()` scope). Readers still see it on the listing page; only the structured data leaves it out. The remaining
stories keep their order and are numbered 1, 2, 3 ... with no gaps (`position`), and `numberOfItems` counts only them.
Built in `SchemaBuilder::collectionPage()`; tested in `StructuredDataPagesTest`.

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

Cost: the list of marked websites is read from the marked sources' addresses only (`article_sources.on_movement_site`,
indexed), and only when a page has an address to check. It is kept in `ContentCache` under the content version, so a
page view does not read it again; adding, changing or removing a marked source bumps the version (`ArticleSource`
model events), also when the story is not public yet, so a new mark counts from the next page view.

## Validation

* Automated: `tests/Feature/StructuredDataPagesTest.php` parses every JSON-LD block and checks types, trails, list
  contents, the series `@id`, and the MV-10 cases. Story markup: `SeoAndPublicTest`, `SearchSignalsTest`.
* Live baseline: the crawl of the live site that parses every JSON-LD block and checks story properties is
  `docs/seo/BASELINE-AUDIT.md`, which comes with PR 65 (not on this branch). This branch's own evidence is the automated
  tests above.
* Google's Rich Results Test and the Schema.org validator need a browser on Google's site; run them on staging after
  release (owner or reviewer): one story, one section, `/about`, `/podcast`. Not done by this session.

## Not done (and why)

* Cropped 16x9 / 4x3 / 1x1 copies of story images: needs focal-point cropping (deferred in ADR "Not built").
* `VideoObject` for story videos: videos are self-hosted with captions; to be added with the video sitemap once a video is
  published (none is today).
* `Person` details beyond what a profile page shows (credentials, education): only with real, owner-approved staff bios.
