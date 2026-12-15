# SEO baseline audit (Phase One)

Date: **2026-12-14**. Site: https://thenaijamirror.com, live image `sha-ff125949a93c` (PR 62). Requirements: the owner's
"Enterprise SEO, Editorial Authority & Organic Growth Engineering Programme" (24 pages, phases 1 to 15).
Machine-readable register: [`issues.json`](issues.json) (21 issues). Raw evidence: [`evidence/`](evidence/).

## In one paragraph (for the owner)

The site is in good technical shape for search. It is fast (the server answers in about 0.2 seconds; on a simulated slow
phone the main content appears in 0.8 to 1.6 seconds), every story has valid news markup, the sitemaps and the Google
News sitemap follow Google's current rules, nothing broken was found among the links checked, and no movement website is linked
anywhere. The biggest search gaps are **content, not code**: about 3 in 10 stories have no photograph, and 1 in 8 of the
photos is smaller than the 1,200 pixels Google Discover asks for. The code fixes found (pages not asking for large
image previews, empty pages open to Google, a duplicate address with a trailing slash) are in the first pull request. Some
things only the owner can supply: who owns and funds the site, an editorial board, real staff profiles, a contact
address.

## 1. How the audit was done

| What | How | Kind of evidence |
|---|---|---|
| Existing code | Read `app/Services/Seo/*` (SchemaBuilder, SitemapService, SeoAuditor, RedirectValidator), `FeedController`, `App\Support\{Hubs,PoliticsSitemap,ListingPaginator,ShareImage}`, every public template's robots/canonical, `docs/editorial/*`, `docs/ARCHITECTURE.md` ADR-11/12 | targeted source inspection |
| Live crawl | `tools/seo/baseline-crawl.py`: GET only, **one request per second**, generic user agent, no forms, no admin. robots.txt, sitemap index and all 3 shards, news sitemap, 3 feeds, 13 infrastructure files, **318 pages** (every sitemap URL plus 14 fixed pages), 17 edge cases, and **400 of 503** further internal links found on those pages. 2026-12-14 12:17 to 12:32 UTC. It does not obey robots.txt: `/search` and `/search?q=nigeria`, both disallowed there, were fetched once each to see their noindex. The committed evidence file is the analysed summary; the raw responses (headers, page text) were not kept | runtime observation |
| Analysis | `tools/seo/baseline-analyze.py` on the crawl: status, redirects, canonical, robots, titles, descriptions, H1, lang, Open Graph, JSON-LD validity and types, Article properties, image width, visible dates, image alt/dimensions, duplicate titles/descriptions, links to movement websites | static analysis of crawl output |
| Lab speed | `tests/perf/lab.js` (Playwright, 390x844 phone, CPU 4x slower, 1.6 Mbit/s, 150 ms RTT, median of 3) against 5 live pages | lab measurement (**not field data**) |
| Google rules | Google Search Central pages read on 2026-12-14 (list in section 6) | documentation |

**Not examined**: Search Console data (no access from this session; the property is verified, see
`GOOGLE-INTEGRATION.md`), real-user Core Web Vitals (PageSpeed Insights' keyless daily quota was used up: "Quota exceeded
... Queries per day"; no Chrome UX Report access), Google's Rich Results Test (needs a browser session on Google's site;
JSON-LD was parsed and checked against Google's documented properties instead), 103 internal links beyond the crawl cap,
the podcast (no episode is published yet).

## 2. What already works (checked, not rebuilt)

| Area | Finding | Evidence |
|---|---|---|
| robots.txt | Valid, 200, `text/plain`; disallows admin, login, search, previews, invitations, newsletter, ad clicks; lists `sitemap.xml` and `news-sitemap.xml`. Staging answers 401 (password) and its app sends `Disallow: /` | crawl `xml./robots.txt`, `edge.staging_*` |
| Sitemap index | 3 shards (pages 47 URLs, politics 2, articles-0 261 with 187 image entries); all well-formed; every listed URL answered 200 with a self-referencing canonical and no noindex | crawl findings: none of `non-200`, `sitemap-lists-noindex`, `sitemap-url-not-canonical` |
| News sitemap | 152 entries, oldest 2026-12-12 12:32 UTC (inside Google's 2-day window), below the 1,000 cap, all required `news:` tags | crawl `xml./news-sitemap.xml` |
| Feeds | `/feed.xml` and `/feed-index.xml` 30 items each, well-formed, conditional requests (ETag); `/rss.xml` is a 301 to `/feed.xml`; byline in feeds is the public desk name | crawl |
| Redirects | http and www → https in **one** 301; `/article/<slug>` → `/news/<slug>` in one 301; `/index.php/...` → one 301 (with a trailing slash too, since this PR) | crawl `edge.index_php*`; `SeoIndexingDirectivesTest` |
| Status codes | Missing story and missing page: real **404** with `noindex`; page 999 of a listing: 404 | crawl `edge` |
| Canonicals | 318 of 318 pages have exactly one canonical; tracking parameters (`?utm_source=`) keep the plain canonical; listing page 2 is self-canonical | crawl |
| Stories' structured data | 261 story pages: `NewsArticle` (or Opinion/Analysis subtypes) with headline, dates with time zone, author with profile URL (the newsroom desk as an `Organization`, never an invented person), publisher, section, language, BreadcrumbList; all JSON-LD parses | crawl `schema_types` |
| Visible dates | Every story shows a `<time>` publication date equal to `datePublished`; "Updated" shown only after a real change | crawl (no `article-visible-date-differs-from-schema`) |
| Titles, descriptions, H1 | No missing title or description, one H1 per page, no duplicate titles or descriptions (the only "duplicate" was `/` and its own canonical spelling) | crawl |
| Images | Every `<img>` has `alt`, `width` and `height`; the lead photo is never lazy-loaded; derivatives in AVIF/WebP/JPEG with `srcset` | crawl, `lcp-image-lazy-loaded` none |
| MV-10 | No link to any movement website on 318 pages; the 12 external links naming IPOB or Biafra were reviewed by hand and are independent outlets or share buttons (the 6 kept as examples in the evidence file: The Whistler, ThisDay, and Telegram, WhatsApp, Facebook and LinkedIn share links) | crawl `findings.external-link-possible-movement-domain` (count 12) |
| Speed (server) | Time to first byte: median 0.19 s, p75 0.22 s, max 0.66 s over 318 pages; HTML gzip-compressed; median HTML 32 KB | crawl |
| Speed (lab) | LCP 1.6 s home, 1.0 s story, 0.8 s section, 1.2 s author, 1.0 s country (cold, slow phone); CLS 0 everywhere | `evidence/baseline-lab-live-2026-12-14.json` |
| Security headers | CSP `script-src 'self'`, X-Frame-Options DENY, nosniff, Referrer-Policy, Permissions-Policy, COOP | seen in the crawl's raw responses, which are not in the committed evidence file; the values are set in `app/Http/Middleware/ResponseHeaders.php`. Re-check with `curl -sI https://thenaijamirror.com/` |

## 3. Issues found

Severity: **critical** blocks indexing or breaks law/safety; **high** materially limits eligibility; **medium** limits a
search feature for many pages; **low** small or few pages; **info** recorded, no change needed.

| ID | Severity | Issue | Root cause | Fix | Status |
|---|---|---|---|---|---|
| SEO-001 | medium | 42 indexable pages (sections, topics, countries, authors, About, policies, Politics) do not allow large image previews | each template wrote its own robots string | one value for every indexable page | fixed in PR `seo-indexing-directives` |
| SEO-002 | medium | Empty pages open to Google: `/accountability` and 3 of its trackers, `/data`, `/politics/data`, `/politics/data/legislation` (the last two also in the sitemap) | no empty-state rule | noindex while empty; out of the sitemap until a verified record exists | fixed in PR `seo-indexing-directives` |
| SEO-003 | low | `/news/x/` answers 200 (second address) | router ignores the slash; nginx has no rewrite | 301 to `/news/x` | fixed in PR `seo-indexing-directives` |
| SEO-004 | low | No per-section RSS feed | not built | `/sections/<slug>/feed.xml` | fixed in PR `seo-indexing-directives` |
| SEO-005 | medium | 74 of 261 stories (28%) have no photograph, so no image in their news markup | newsroom publishes without a photo when none is licensed | warning to editors and the newsroom; backfill covers; never invent images | open (editorial) |
| SEO-006 | medium | 23 of 187 lead photos are narrower than 1,200 px | originals are small; no upscaling (correct) | warning; prefer larger originals | open (editorial) |
| SEO-007 | low | 51 indexable pages have no structured data (policies, sections, topics, countries, podcast hub) | only stories, home, authors, hubs had it | central builders | planned PR `seo-structured-data` |
| SEO-008 | low | `sameAs` values not filtered against movement websites (a risk for future values) | copied as typed | MV-10 filter on every structured-data URL | planned PR `seo-structured-data` |
| SEO-009 | info | `/search` blocked in robots.txt, so its `noindex` is unseen | deliberate | none (Google's advice for internal search) | won't fix |
| SEO-010 | low | `/site.webmanifest` sent as `application/octet-stream` | nginx MIME map | one nginx location, checked on staging | open |
| SEO-011 | info | `/?page=2` shows the home page | home does not paginate | none (canonical is the home page) | won't fix |
| SEO-012 | medium | No repeatable SEO automation | only an on-demand admin page | `seo:*` commands with reports | planned PR `seo-automation` |
| SEO-013 | medium | SEO admin page has no history, filters or export | renders once per request | SEO centre on stored reports | planned |
| SEO-014 | low | Editor has no result preview or per-story warnings | counters only | preview + recommendation/blocker warnings (never holds an automatic story) | planned |
| SEO-015 | low | No separate social headline/description | not built | two optional fields | deferred |
| SEO-016 | medium | Search Console sync has no query/device/country/sitemap data; no PageSpeed or CrUX | not built | scaffolding; activation is an owner step | planned |
| SEO-017 | high | Ownership and funding, editorial board, staff profiles, postal contact not published | business input missing | owner supplies the facts | blocked: owner input |
| SEO-018 | low | No HSTS header | owner switch off | owner decision | blocked: owner decision |
| SEO-019 | info | No `security.txt` | needs a security contact | owner input | blocked: owner input |
| SEO-020 | low | Story images in one aspect ratio only | no focal-point cropping | deferred (ADR "not built") | deferred |
| SEO-021 | info | 103 internal links beyond the crawl cap not checked | cap of 400 | `seo:check-links` | planned |

No **critical** issue was found.

## 4. Decisions that override the programme (kept)

* Publishing stays automatic (owner, 2026-12-13): no human approval gate; editor warnings never hold a newsroom story.
* No per-story "written by AI" label; the newsroom's collective byline and the general how-we-work page stay.
* MV-10: movement statements are attributed and never linked; no movement address in pages, schema, sitemaps or link checks.
* No paid services; no Search Console, GA4 or PageSpeed activation by engineering; no invented authors, data or scores.

## 5. Reproduce

```sh
python -I tools/seo/baseline-crawl.py crawl-results.json      # about 15 minutes at 1 request per second
python -I tools/seo/baseline-analyze.py crawl-results.json > analysis.json
LAB_PAGES="/,/news/<slug>,/sections/business" node tests/perf/lab.js https://thenaijamirror.com lab.json
```

## 6. Google documentation consulted (2026-12-14)

| Page | Rule used |
|---|---|
| developers.google.com/search/docs/crawling-indexing/sitemaps/news-sitemap | articles from the last 2 days; at most 1,000 `news:news` per sitemap; `publication_date` is first publication; update one sitemap rather than create new ones |
| developers.google.com/search/docs/appearance/structured-data/article | no required properties; images of at least 50,000 pixels in 16x9, 4x3, 1x1; author `Person` or `Organization` with `url`; ISO 8601 dates with time zone |
| developers.google.com/search/docs/appearance/google-discover | images at least 1,200 px wide, `max-image-preview:large`; no clickbait; eligibility is not inclusion |
| developers.google.com/search/docs/crawling-indexing/robots-meta-tag | `max-image-preview:none/standard/large`; a noindex on a robots.txt-blocked URL is not seen |
| developers.google.com/search/docs/crawling-indexing/sitemaps/image-sitemaps | only `image:loc` is supported (caption, title, licence, geo removed) |
| developers.google.com/search/docs/appearance/publication-dates | visible date labelled, consistent with structured data, no future dates |
| developers.google.com/search/docs/appearance/google-news | answered **404** on 2026-12-14; not used |
