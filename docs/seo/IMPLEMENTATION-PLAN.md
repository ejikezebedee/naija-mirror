# SEO programme: implementation plan and status

Status per phase of the owner's programme, on 2026-12-14.

**Done (PR n)** means the change is in that pull request (author self-review plus the coordinating session's independent AI review, findings fixed), not yet merged or deployed. Owner decisions that override the programme are kept: publishing stays automatic, there is no per-story AI label, MV-10 stays, and no people are invented.

| Phase | Scope | Status |
|---|---|---|
| 1 Technical audit | Crawl, issues register, evidence | **Done (PR 65)**: `BASELINE-AUDIT.md`, `issues.json`, `evidence/`, `tools/seo/` |
| 2 Crawling and indexing | robots, sitemaps, canonicals, redirects, empty pages, feeds | **Done (PR 65)**. The sitemap index, news sitemap, redirects with cycle detection and 404/410 already existed |
| 3 Structured data | Schema for every page type, publisher and author identity | **Done (PR 66)**: `STRUCTURED-DATA-SPECIFICATION.md`. Organization `sameAs` waits on the owner's official profiles |
| 4 SEO admin centre | Audit UI, history, filters, export, audit log | **Done (PRs 68, 70)**. The existing `/admin/seo` page is kept; Admin → SEO reports is new |
| 5 Article-level SEO | Preview, per-story checks, title and description rules | **Done (PR 67)**: advice only, never a gate. A separate social headline is deferred (SEO-015) |
| 6 Google News and Discover | News sitemap, large image previews, image width | **Done**: news sitemap (existing), `max-image-preview:large` everywhere (PR 65), 1,200 px warning (PR 67); "Google Discover readiness" on the SEO page, approved photos in a story's text in the image sitemap and accurate "last changed" dates (PR 75). Missing or small photos are editorial (SEO-005, SEO-006) |
| 7 Editorial authority and transparency | Bylines, corrections, policies, ownership | Corrections, policies and the how-we-work page exist. **Blocked on owner:** ownership and funding, editorial board, staff bios (SEO-017) |
| 8 Nigerian topical architecture | 36 states and the FCT in the existing taxonomy, noindex until real content | **Done (PR 71)**. Existing sections, hubs and country pages cover the subject list |
| 9 AI editorial intelligence | Source checks, claim mapping, verification, corrections | **Existed before the programme**: newsroom gates G1 to G8 (`docs/newsroom/ARCHITECTURE.md`). Human approval is replaced by automatic publishing (owner's decision NR-D1); see `EDITORIAL-QUALITY-STANDARDS.md` |
| 10 Competitive intelligence | Public evidence only | **Done (PR 68)**: `COMPETITOR-ANALYSIS.md`. Four of five sites blocked automated reading |
| 11 Performance | Core Web Vitals | **Measured (lab)**: `PERFORMANCE-REPORT.md`. Field data is built (PR 69) and waits on the owner's key or Google connection |
| 12 Google ecosystem | Search Console, GA4, PageSpeed | **Built (PR 69)**, not activated: `GOOGLE-INTEGRATION.md` |
| 13 Automated SEO operations | Scheduled checks, reports, alerts | **Done (PR 68)**: daily 05:10, and `--fail-on` for alerts or CI |
| 14 Security and privacy | SSRF, secrets, authorization, audit | **Reviewed**: `SECURITY-REVIEW.md` |
| 15 Testing and acceptance | Tests, evidence, readiness | **Done**: `TEST-EVIDENCE.md`, `PRODUCTION-READINESS.md` |

## Open items

| Item | Owner of the next step |
|---|---|
| SEO-005 and SEO-006: photos missing or too small | newsroom and editors |
| SEO-010: manifest MIME type (nginx) | engineering, on the server through staging |
| SEO-015: social headline field | deferred |
| SEO-017, SEO-018, SEO-019: ownership, HSTS, security contact | owner |
| Google connection and PageSpeed key | owner |
| Newsroom tagging stories with state topics (`imo-state`), so state pages fill | newsroom plugin |
| Staff profile links accepting movement sites on the author page | the session handling MV-10 |
