# Competitor analysis (public evidence only)

SEO programme, phase 10. This page compares technical practice only. It contains:

- no traffic, ranking or "authority" figures;
- no third-party SEO data;
- no paid tools.

Every row is labelled. **Measured** means fetched from the public site on 2026-12-14 (UTC). **Not observed** means it was not seen, not that it is absent.

**Not reproducible from this repository.** The fetched responses (robots.txt files, the Premium Times story HTML) were read once and not saved, so no copy of them is committed: the "Measured" rows record what was seen then, and the sites may have changed since. To check a row again, fetch the same public address yourself.

## How it was gathered

- On 2026-12-14 between about 13:40 and 13:50 UTC, at most five requests per site, with no retries.
- After a block, no workaround was tried. Sites that refused automated requests are recorded as **blocked**.
- One raw HTML copy of a Premium Times story was read for its head tags and JSON-LD (13:49 UTC). The copy was not republished.

## Findings

| | Premium Times | Punch | Vanguard | TheCable | Channels TV |
|---|---|---|---|---|---|
| robots.txt | Measured: allows all, `crawl-delay: 10`; blocks two Meta crawlers from `/tag/` | Could not be fetched | Measured: crawl-delay 10 and 30; disallows WordPress admin, `/search/`, `?s=` | Measured: allows search engines; disallows AI-training crawlers (GPTBot, CCBot, Google-Extended, ClaudeBot and others); `Content-Signal: search=yes, ai-train=no` | Measured: crawl-delay 30; disallows WordPress admin paths |
| Sitemaps in robots.txt | Measured: sitemap index with `lastmod` (hundreds of post shards) | Not observed | Measured: `news-sitemap.xml` and `sitemap_index.xml` listed; both blocked (403) | Not observed (no Sitemap line) | Not observed (no Sitemap line) |
| News sitemap | Mentioned in its index; not fetched | Not observed | Listed; blocked | Not observed | Not observed |
| Story page fetched | Measured (200) | No | Blocked (403) | Blocked (403) | Blocked (403) |
| Canonical | Measured: self-referencing | — | — | — | — |
| Robots meta | Measured: `index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1` | — | — | — | — |
| JSON-LD | Measured: one `@graph` with Article, WebPage, ImageObject, BreadcrumbList, WebSite, Organization, Person | — | — | — | — |
| Article fields | Measured: headline, datePublished, dateModified, author (a Person by `@id`), publisher, image, articleSection, keywords, wordCount | — | — | — | — |
| Author | Measured: a named reporter with a profile page link | — | — | — | — |
| Organization sameAs | Measured: 5 profiles | — | — | — | — |
| AMP | Measured: none | — | — | — | — |
| RSS | Measured: site feed, comments feed, per-story comments feed | — | — | — | — |
| og:image width | Measured: 480 | — | — | — | — |
| Corrections / ethics / ownership link in footer | Not observed (footer text showed About, Contact, Advert rates, Store) | — | — | — | — |

## The Naija Mirror on the same points

Measured on the live site in the baseline crawl of 2026-12-14 (`docs/seo/BASELINE-AUDIT.md`, added by the indexing-directives pull request, PR 65; this link works once that is merged). "After PR" means the change is waiting for review and is not yet live.

| Point | The Naija Mirror |
|---|---|
| robots.txt | Allows crawling; lists `sitemap.xml` and `news-sitemap.xml`; `/search` disallowed. No crawl-delay. |
| News sitemap | Yes: last two days, up to 1,000 entries, first-publication date. |
| Canonical | Self-referencing on every page checked; one address per page after PR 65 (trailing slash). |
| Robots meta | Stories already ask for large image previews. All indexable pages do after PR 65. |
| JSON-LD | Stories: NewsArticle (or a subtype) with BreadcrumbList, Organization and a Person or Organization author with a URL. Every other page type after PR 66. |
| Author | The newsroom's collective byline with its profile page. No invented people (owner rule). |
| Organization sameAs | None live. The owner has not yet supplied official profiles; PR 66 keeps movement sites out of it. |
| AMP | None (not needed for Top stories since 2021). |
| RSS | Site feed, search feed, podcast feed; per-section feeds after PR 65. |
| Share image | The lead image is served at up to 1,600 px. 23 of 187 lead photos are under 1,200 px (SEO-006, editorial). |
| Corrections, ethics, ownership | Corrections page and policy pages exist and are linked. Ownership and funding wait on the owner (SEO-017). |

## What this suggests (estimate, not measurement)

1. **Ownership and funding transparency.** Publishing it would set the site apart: no footer link to it was seen on the one competitor page that could be read. It is owner input (SEO-017).
2. **Named, real reporters with profile pages** are what Premium Times does. The Naija Mirror must not invent people. Real staff bios, when the owner supplies them, are the honest route.
3. **Organization `sameAs`** (5 profiles at Premium Times) is cheap once the owner lists the official social accounts. The guard in PR 66 already filters them.
4. **AI-crawler policy.** TheCable states one in robots.txt; the others do not. Whether The Naija Mirror wants such rules is an owner decision. Nothing has been changed.
5. **Crawl-delay** (used by three competitors) is ignored by Google. There is no reason to add it.

## Limits

- Four of five sites could not be read beyond robots.txt (blocks or fetch failures). This is a one-site comparison for page-level points.
- A fuller comparison needs the owner's permission to use a browser-based check, or a paid tool. Neither was used.
