---
name: google-news-seo
description: Google News and technical SEO rules for Naija Mirror stories — headline and summary length, slugs, sections, freshness, structured data expectations and what never to do (keyword stuffing, scaled low-value content). Use when choosing, writing or checking a story's metadata.
---

# Google News and SEO

Google rewards original, accurate, clearly dated, well-sourced reporting from a transparent publisher. The site already outputs NewsArticle structured data, breadcrumbs, a news sitemap (stories under 48 hours) and canonical URLs; your job is the content and metadata.

* **Headline**: the story's real headline, 30–110 characters, complete sentence; key names early. It is also the page title and the structured-data headline, so it must match the content.
* **Summary**: 70–200 characters, used as the meta description and the story summary; factual, no hype.
* **Slug**: 3–8 meaningful lowercase words joined by hyphens, ≤ 60 characters, no dates, no stop-word padding: `senate-confirms-six-inec-commissioners`.
* **Section by subject**: Sports in Sports (never Politics), other African countries in Africa, Nigerian news in its subject section, countries outside Africa in World unless clearly Business/Science/Health/Sports. Nigerian politics in the most specific politics sub-section: `nigeria` (parties, politicians), `elections` (INEC, campaigns, primaries, election cases, the 2027 race), `governance` (federal and state government action, the presidency, governors, National Assembly business), `public-policy` (laws, budgets, policy changes and their effects); plain `politics` only when none fits. Never `fact-check`, `investigations`, `african-politics`, `european-politics`, `international-politics` or `geopolitics` (see `newsroom-package`). A sub-section with stories becomes a page Google can index; an empty one is a noindex page.
* **Freshness**: the server sets publication time; `event_date` must be true. Updates go through corrections/updates, which change the modified time honestly.
* **Images**: at least 1200 px wide preferred (800 minimum), with real alt text; Google shows large previews only for good, licensed images.
* **Never**: keyword stuffing, repeating the same story with different wording, thin rewrites of one source, fake freshness (changing dates without new information), mass-producing pages for search terms ("programmatic SEO"), hidden text, or misleading headlines. These violate Google's spam policies (scaled content abuse) and can remove the whole site from Google News.
* **E-E-A-T signals** the newsroom supports: sources listed and linked, corrections visible, editorial policy page, publisher identity.
