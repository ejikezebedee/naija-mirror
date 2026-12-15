"""Turn crawl-results.json into grouped findings (printed as JSON) for the baseline audit."""
import json, re, sys, statistics
from collections import Counter, defaultdict
from urllib.parse import urlparse

data = json.load(open(sys.argv[1]))
BASE = data["base"]
pages = data["pages"]
F = defaultdict(list)  # check -> list of (url, detail)


def add(check, url, detail=""):
    F[check].append((url, detail))


def types_in(ld):
    out = []
    def walk(n):
        if isinstance(n, dict):
            t = n.get("@type")
            if t:
                out.extend(t if isinstance(t, list) else [t])
            for v in n.values():
                walk(v)
        elif isinstance(n, list):
            for v in n:
                walk(v)
    walk(ld)
    return out


def find_nodes(ld, wanted):
    res = []
    def walk(n):
        if isinstance(n, dict):
            t = n.get("@type")
            ts = t if isinstance(t, list) else [t]
            if any(x in wanted for x in ts):
                res.append(n)
            for v in n.values():
                walk(v)
        elif isinstance(n, list):
            for v in n:
                walk(v)
    walk(ld)
    return res


ARTICLE_TYPES = {"NewsArticle", "Article", "OpinionNewsArticle", "AnalysisNewsArticle", "BackgroundNewsArticle", "LiveBlogPosting", "AdvertiserContentArticle", "ReportageNewsArticle", "PodcastEpisode"}
titles = defaultdict(list); descs = defaultdict(list)
ttfbs = []; sizes = []
type_counter = Counter()
sitemap_set = set(data.get("sitemap_urls", []))
for url, r in pages.items():
    st = r.get("status")
    if r.get("error"):
        add("fetch-error", url, r["error"]); continue
    if r.get("chain"):
        add("sitemap-or-page-redirects", url, " -> ".join(f"{c['status']} {c['location']}" for c in r["chain"]))
    if st != 200:
        add("non-200", url, str(st)); continue
    ttfbs.append(r.get("ttfb", 0)); sizes.append(r.get("bytes", 0))
    h = r.get("headers", {})
    if "html" not in h.get("content-type", ""):
        continue
    if not h.get("content-encoding"):
        add("no-compression", url, h.get("content-type"))
    meta = r.get("meta", {})
    robots = (meta.get("robots") or "")
    in_sm = url in sitemap_set
    if in_sm and "noindex" in robots:
        add("sitemap-lists-noindex", url, robots)
    if in_sm and "noindex" in h.get("x-robots-tag", ""):
        add("sitemap-lists-noindex-header", url, h.get("x-robots-tag"))
    if "noindex" not in robots and "max-image-preview:large" not in robots:
        add("indexable-without-max-image-preview-large", url, robots)
    can = r.get("canonical") or []
    if len(can) != 1:
        add("canonical-count", url, str(can))
    elif can[0] != url and in_sm:
        add("sitemap-url-not-canonical", url, can[0])
    t = r.get("title") or ""
    if not t:
        add("missing-title", url)
    titles[t].append(url)
    d = meta.get("description") or ""
    if not d:
        add("missing-description", url)
    descs[d].append(url)
    if r.get("h1_count") != 1:
        add("h1-count", url, str(r.get("h1_count")))
    if r.get("lang") != "en":
        add("html-lang", url, str(r.get("lang")))
    if not meta.get("og:image"):
        add("missing-og-image", url)
    lds = r.get("jsonld", [])
    for ld in lds:
        if "_invalid" in ld:
            add("jsonld-invalid", url, ld["_invalid"])
    tys = [x for ld in lds for x in types_in(ld)]
    for x in set(tys):
        type_counter[x] += 1
    path = urlparse(url).path
    is_article = path.startswith("/news/") or path.startswith("/podcast/") and path != "/podcast"
    if not lds and "noindex" not in robots:
        add("indexable-page-without-structured-data", url, path)
    if is_article:
        nodes = [n for ld in lds for n in find_nodes(ld, ARTICLE_TYPES)]
        if not nodes:
            add("article-without-article-schema", url); continue
        n = nodes[0]
        for prop in ("headline", "datePublished", "dateModified", "author", "publisher", "mainEntityOfPage"):
            if prop not in n and not (prop == "headline" and "name" in n):
                add(f"article-schema-missing-{prop}", url)
        if "image" not in n:
            add("article-schema-missing-image", url)
        else:
            imgs = n["image"] if isinstance(n["image"], list) else [n["image"]]
            widths = [i.get("width", 0) for i in imgs if isinstance(i, dict)]
            if widths and max(widths) < 1200:
                add("article-image-under-1200", url, str(max(widths)))
        authors = n.get("author") or []
        authors = authors if isinstance(authors, list) else [authors]
        for a in authors:
            if isinstance(a, dict) and not a.get("url"):
                add("article-author-without-url", url, a.get("name"))
        # visible dates vs schema
        if not r.get("times"):
            add("article-no-visible-time", url)
        elif n.get("datePublished") and n["datePublished"] not in r["times"]:
            add("article-visible-date-differs-from-schema", url, f"{n['datePublished']} vs {r['times'][:3]}")
        imgs = r.get("images", [])
        content_imgs = [i for i in imgs if i.get("src") and "/brand/" not in (i.get("src") or "")]
        if content_imgs:
            first = content_imgs[0]
            if first.get("loading") == "lazy":
                add("lcp-image-lazy-loaded", url, first.get("src"))
            if not first.get("srcset"):
                add("lead-image-no-srcset", url, first.get("src"))
        # movement-domain guard: any external link reaching a known movement domain
    for i in r.get("images", []):
        if i.get("alt") is None:
            add("img-missing-alt", url, i.get("src"))
        if not i.get("width") or not i.get("height"):
            add("img-missing-dimensions", url, i.get("src"))
    for l in r.get("external_links", []):
        if re.search(r"ipob|biafra|radiobiafra|ambazon", l, re.I):
            add("external-link-possible-movement-domain", url, l)

for t, us in titles.items():
    if t and len(us) > 1:
        add("duplicate-title", us[0], f"{len(us)} pages: {t[:90]} | {us[:4]}")
for d, us in descs.items():
    if d and len(us) > 1:
        add("duplicate-description", us[0], f"{len(us)} pages: {d[:90]} | {us[:4]}")

for name, l in data.get("links", {}).items():
    st = l.get("status")
    if st and st >= 400:
        add("internal-link-broken", name, f"{st} on {l.get('found_on')}")
    if l.get("chain"):
        add("internal-link-redirects", name, " -> ".join(f"{c['status']} {c['location']}" for c in l["chain"]) + f" (on {l.get('found_on')})")

out = {
    "pages_fetched": len(pages), "sitemap_urls": len(sitemap_set), "links_checked": len(data.get("links", {})),
    "unlisted_internal": data.get("unlisted_internal_count"),
    "ttfb": {"median": statistics.median(ttfbs) if ttfbs else None, "p75": sorted(ttfbs)[int(len(ttfbs) * .75)] if ttfbs else None, "max": max(ttfbs) if ttfbs else None},
    "html_bytes": {"median": statistics.median(sizes) if sizes else None, "max": max(sizes) if sizes else None},
    "schema_types": type_counter.most_common(),
    "findings": {k: {"count": len(v), "examples": v[:6]} for k, v in sorted(F.items())},
}
print(json.dumps(out, indent=1))
