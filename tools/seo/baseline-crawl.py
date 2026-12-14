"""Polite read-only crawl of thenaijamirror.com for the SEO baseline audit.

One request per second, generic user agent, GET only, no forms, no admin paths.
Writes its results to the file named as the first argument, or to crawl-results.json in the current folder (not
next to this script).

It does not read or obey robots.txt. Two addresses that robots.txt disallows were fetched on purpose, once each, to
see the noindex they send: /search (edge case "search_empty") and /search?q=nigeria (one of the fixed pages). Remove
both from `extra` and `edge` below for a crawl that keeps to robots.txt.
"""
import gzip, json, re, sys, time, zlib
import urllib.request, urllib.error
from html.parser import HTMLParser
from urllib.parse import urljoin, urlparse
import xml.etree.ElementTree as ET

BASE = "https://thenaijamirror.com"
UA = "Mozilla/5.0 (compatible; NaijaMirror-SEO-baseline/1.0; read-only audit)"
DELAY = 1.0
OUT = sys.argv[1] if len(sys.argv) > 1 else "crawl-results.json"
_last = [0.0]


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


opener = urllib.request.build_opener(NoRedirect)


def fetch(url, max_redirects=5):
    chain = []
    for _ in range(max_redirects + 1):
        wait = DELAY - (time.time() - _last[0])
        if wait > 0:
            time.sleep(wait)
        req = urllib.request.Request(url, headers={"User-Agent": UA, "Accept-Encoding": "gzip, deflate", "Accept": "text/html,application/xml;q=0.9,*/*;q=0.8"})
        t0 = time.time()
        try:
            resp = opener.open(req, timeout=30)
            status = resp.status
        except urllib.error.HTTPError as e:
            resp = e
            status = e.code
        except Exception as e:  # network error
            _last[0] = time.time()
            return {"url": url, "error": str(e), "chain": chain}
        ttfb = time.time() - t0
        raw = resp.read()
        _last[0] = time.time()
        headers = {k.lower(): v for k, v in resp.headers.items()}
        enc = headers.get("content-encoding", "")
        body = raw
        try:
            if enc == "gzip":
                body = gzip.decompress(raw)
            elif enc == "deflate":
                body = zlib.decompress(raw)
        except Exception:
            pass
        if status in (301, 302, 303, 307, 308) and "location" in headers:
            chain.append({"url": url, "status": status, "location": headers["location"]})
            url = urljoin(url, headers["location"])
            continue
        return {"url": url, "status": status, "headers": headers, "ttfb": round(ttfb, 3), "bytes_wire": len(raw), "bytes": len(body), "body": body.decode("utf-8", "replace"), "chain": chain}
    return {"url": url, "error": "too many redirects", "chain": chain}


class PageParser(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.title = None; self._in_title = False
        self.metas = []; self.links = []; self.anchors = []; self.imgs = []
        self.h1 = 0; self.jsonld = []; self._in_ld = False; self._ld = []
        self.lang = None; self.times = []; self.scripts = []; self.styles = []
        self._in_h1 = False; self.h1_text = []

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == "html":
            self.lang = a.get("lang")
        elif tag == "title":
            self._in_title = True; self.title = ""
        elif tag == "meta":
            self.metas.append(a)
        elif tag == "link":
            self.links.append(a)
            if (a.get("rel") or "") == "stylesheet":
                self.styles.append(a.get("href"))
        elif tag == "a" and a.get("href"):
            self.anchors.append(a)
        elif tag == "img":
            self.imgs.append(a)
        elif tag == "h1":
            self.h1 += 1; self._in_h1 = True
        elif tag == "time":
            self.times.append(a.get("datetime"))
        elif tag == "script":
            if (a.get("type") or "") == "application/ld+json":
                self._in_ld = True; self._ld = []
            else:
                self.scripts.append({"src": a.get("src"), "async": "async" in a, "defer": "defer" in a})

    def handle_endtag(self, tag):
        if tag == "title":
            self._in_title = False
        elif tag == "h1":
            self._in_h1 = False
        elif tag == "script" and self._in_ld:
            self._in_ld = False
            self.jsonld.append("".join(self._ld))

    def handle_data(self, data):
        if self._in_title:
            self.title += data
        if self._in_ld:
            self._ld.append(data)
        if self._in_h1:
            self.h1_text.append(data)


def analyse(res):
    body = res.pop("body", "")
    ctype = res.get("headers", {}).get("content-type", "")
    if "html" not in ctype:
        res["body_head"] = body[:400]
        return res
    p = PageParser()
    try:
        p.feed(body)
    except Exception as e:
        res["parse_error"] = str(e)
    meta = {}
    for m in p.metas:
        key = m.get("name") or m.get("property")
        if key:
            meta.setdefault(key, m.get("content"))
    canon = [l.get("href") for l in p.links if (l.get("rel") or "") == "canonical"]
    alternates = [l for l in p.links if (l.get("rel") or "") == "alternate"]
    preloads = [l for l in p.links if (l.get("rel") or "") == "preload"]
    lds = []
    for raw in p.jsonld:
        try:
            lds.append(json.loads(raw))
        except Exception as e:
            lds.append({"_invalid": str(e), "_raw": raw[:200]})
    host = urlparse(BASE).netloc
    internal, external = set(), set()
    for a in p.anchors:
        href = urljoin(res["url"], a["href"].strip())
        u = urlparse(href)
        if u.scheme not in ("http", "https"):
            continue
        clean = href.split("#")[0]
        if u.netloc == host:
            internal.add(clean)
        else:
            external.add(clean)
    imgs = []
    for i in p.imgs:
        imgs.append({k: i.get(k) for k in ("src", "alt", "width", "height", "loading", "srcset", "sizes", "fetchpriority", "decoding")})
    res.update({
        "title": (p.title or "").strip(), "meta": meta, "canonical": canon, "lang": p.lang,
        "h1_count": p.h1, "h1": " ".join(" ".join(p.h1_text).split())[:200], "jsonld": lds,
        "alternates": alternates, "preloads": preloads,
        "internal_links": sorted(internal), "external_links": sorted(external),
        "images": imgs, "times": p.times, "scripts": p.scripts, "styles": p.styles,
        "has_noindex_header": "noindex" in res.get("headers", {}).get("x-robots-tag", ""),
    })
    return res


def sitemap_locs(xml_text):
    try:
        root = ET.fromstring(xml_text)
    except Exception as e:
        return None, str(e)
    ns = {"s": "http://www.sitemaps.org/schemas/sitemap/0.9"}
    return [e.text for e in root.iter("{http://www.sitemaps.org/schemas/sitemap/0.9}loc")], None


def main():
    results = {"started": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()), "base": BASE, "ua": UA, "delay_s": DELAY, "xml": {}, "pages": {}, "edge": {}, "links": {}}
    # 1. XML / text infrastructure
    infra = ["/robots.txt", "/sitemap.xml", "/news-sitemap.xml", "/feed.xml", "/feed-index.xml", "/podcast/feed.xml", "/rss.xml", "/ads.txt", "/llms.txt", "/favicon.ico", "/manifest.json", "/site.webmanifest", "/.well-known/security.txt"]
    for path in infra:
        r = fetch(BASE + path)
        body = r.pop("body", "")
        r["body_head"] = body[:300]
        r["body_len"] = len(body)
        if path.endswith(".xml") and r.get("status") == 200:
            locs, err = sitemap_locs(body)
            r["xml_error"] = err
            r["locs"] = locs
            try:
                ET.fromstring(body)
                r["well_formed"] = True
            except Exception as e:
                r["well_formed"] = False; r["xml_parse_error"] = str(e)
            if path == "/news-sitemap.xml":
                r["news_dates"] = re.findall(r"<news:publication_date>([^<]+)</news:publication_date>", body)
                r["news_titles"] = len(re.findall(r"<news:title>", body))
            if "feed" in path or "rss" in path:
                r["items"] = len(re.findall(r"<item>", body))
                r["item_links"] = re.findall(r"<item>.*?<link>([^<]+)</link>", body, re.S)
        results["xml"][path] = r
        print(path, r.get("status"), flush=True)
    # 2. Sitemap shards
    urls = []
    idx = results["xml"]["/sitemap.xml"].get("locs") or []
    for shard in idx:
        r = fetch(shard)
        body = r.pop("body", "")
        locs, err = sitemap_locs(body)
        r["locs"] = locs; r["xml_error"] = err
        r["image_locs"] = re.findall(r"<image:loc>([^<]+)</image:loc>", body)
        r["lastmods"] = len(re.findall(r"<lastmod>", body))
        results["xml"][shard] = r
        urls.extend(locs or [])
        print(shard, r.get("status"), len(locs or []), flush=True)
    sitemap_urls = list(dict.fromkeys(urls))
    results["sitemap_urls"] = sitemap_urls
    # 3. Pages: home + static pages + all sitemap urls
    extra = ["/", "/about", "/editorial-policy", "/corrections", "/contact", "/privacy", "/podcast", "/sections", "/search?q=nigeria", "/developers", "/data", "/accountability", "/complaints", "/politics"]
    pages = list(dict.fromkeys([BASE + p if p.startswith("/") else p for p in extra] + sitemap_urls))
    for i, url in enumerate(pages):
        r = analyse(fetch(url))
        results["pages"][url] = r
        if i % 20 == 0:
            print("page", i, len(pages), url, r.get("status"), flush=True)
            json.dump(results, open(OUT, "w"), indent=1)
    # 4. Edge cases
    first_article = next((u for u in sitemap_urls if "/news/" in u), None)
    edge = {
        "http_root": "http://thenaijamirror.com/",
        "www_root": "https://www.thenaijamirror.com/",
        "http_www_article": first_article.replace("https://", "http://www.") if first_article else None,
        "missing_article": BASE + "/news/this-story-does-not-exist-seo-audit",
        "missing_page": BASE + "/no-such-page-seo-audit",
        "article_trailing_slash": (first_article + "/") if first_article else None,
        "article_utm": (first_article + "?utm_source=audit&utm_medium=test") if first_article else None,
        "article_uppercase": first_article.replace("/news/", "/NEWS/") if first_article else None,
        "legacy_article_path": first_article.replace("/news/", "/article/") if first_article else None,
        "home_page2": BASE + "/?page=2",
        "index_php": BASE + "/index.php",
        "index_php_article": first_article.replace(BASE, BASE + "/index.php") if first_article else None,
        "search_empty": BASE + "/search",
        "staging_root": "https://staging.thenaijamirror.com/",
        "staging_robots": "https://staging.thenaijamirror.com/robots.txt",
    }
    # a section listing with pagination
    sec = next((u for u in sitemap_urls if re.search(r"/section/|/category/|/politics$|/business$", u)), None)
    if sec:
        edge["section_page2"] = sec + "?page=2"
        edge["section_page999"] = sec + "?page=999"
    for name, url in edge.items():
        if not url:
            continue
        r = analyse(fetch(url))
        results["edge"][name] = r
        print("edge", name, r.get("status"), [c["status"] for c in r.get("chain", [])], flush=True)
    # 5. Internal links found on pages but not in the sitemap: check status (cap)
    seen = set(results["pages"]) | set(sitemap_urls)
    found = {}
    for url, r in results["pages"].items():
        for l in r.get("internal_links", []):
            found.setdefault(l, url)
    todo = [l for l in found if l not in seen and not re.search(r"/(admin|login|ad|preview|invitations|newsletter)(/|$)|/s/|logout", urlparse(l).path)]
    results["unlisted_internal_count"] = len(todo)
    for l in todo[:400]:
        r = fetch(l)
        r.pop("body", None)
        results["links"][l] = {"status": r.get("status"), "chain": r.get("chain"), "error": r.get("error"), "found_on": found[l], "x_robots": r.get("headers", {}).get("x-robots-tag")}
    results["finished"] = time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime())
    json.dump(results, open(OUT, "w"), indent=1)
    print("DONE", len(results["pages"]), len(results["links"]), flush=True)


if __name__ == "__main__":
    main()
