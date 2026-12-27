// Lab page-weight and LCP measurement (tests/perf/README.md). LAB numbers from one machine, not field data.
// Usage: node tests/perf/lab.js http://127.0.0.1:8000 out.json   (needs tests/e2e/node_modules: cd tests/e2e && npm ci)
// Emulates a mid-range phone: 390 x 844 viewport, DPR 3, 4x CPU slowdown, ~1.6 Mbps down / 750 kbps up / 150 ms RTT
// (the same network profile Lighthouse uses for "mobile"). Each page: 3 cold runs (empty cache, fresh browser
// context) and 3 warm runs (reload in the same context); the median of each is reported.
// LAB_CART=<address of a product> puts it into the cart before each run, for /cart. E2E_CHANNEL=msedge uses an installed browser.
const { chromium, fillCart } = require('./browser');

const base = (process.argv[2] || 'http://127.0.0.1:8000').replace(/\/$/, '');
const out = process.argv[3];
const RUNS = Number(process.env.LAB_RUNS || 3);
const pages = (process.env.LAB_PAGES || '/,/news/lab-nigeria-2,/news/lab-opinion-1,/sections/world,/authors/ada-okafor,/search?q=budget,/podcast').split(',');

const median = (xs) => { const s = [...xs].sort((a, b) => a - b); return s[Math.floor(s.length / 2)]; };

async function measure(context, url) {
  const page = await context.newPage();
  const cdp = await context.newCDPSession(page);
  await cdp.send('Network.enable');
  await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 150, downloadThroughput: 1.6 * 1024 * 1024 / 8, uploadThroughput: 750 * 1024 / 8 });
  await cdp.send('Emulation.setCPUThrottlingRate', { rate: 4 });
  let requests = 0; let bytes = 0; let fromCache = 0; const images = [];
  const urls = new Map();
  cdp.on('Network.requestWillBeSent', (e) => { requests++; urls.set(e.requestId, e.request.url); });
  cdp.on('Network.requestServedFromCache', () => { fromCache++; });
  cdp.on('Network.responseReceived', (e) => { if (e.response.fromDiskCache || e.response.fromMemoryCache) fromCache++; });
  cdp.on('Network.loadingFinished', (e) => { bytes += e.encodedDataLength; const u = urls.get(e.requestId) || ''; if (/\.(png|jpe?g|webp|avif|svg)(\?|$)/.test(u)) images.push([u.replace(base, ''), e.encodedDataLength]); });
  await page.addInitScript(() => {
    window.__lcp = null;
    new PerformanceObserver((list) => { for (const e of list.getEntries()) window.__lcp = e; }).observe({ type: 'largest-contentful-paint', buffered: true });
    window.__cls = 0;
    new PerformanceObserver((list) => { for (const e of list.getEntries()) if (!e.hadRecentInput) window.__cls += e.value; }).observe({ type: 'layout-shift', buffered: true });
  });
  const response = await page.goto(base + url, { waitUntil: 'load', timeout: 120000 });
  await page.waitForTimeout(1500);
  const result = await page.evaluate(() => {
    const e = window.__lcp;
    const el = e && e.element;
    const describe = el ? (el.tagName.toLowerCase() + (el.className && typeof el.className === 'string' ? '.' + el.className.trim().split(/\s+/).join('.') : '') + (el.currentSrc ? ' ' + new URL(el.currentSrc).pathname : '') + (el.tagName !== 'IMG' ? ' "' + (el.textContent || '').trim().slice(0, 40) + '"' : '')) : null;
    const nav = performance.getEntriesByType('navigation')[0];
    return { lcp: e ? Math.round(e.startTime) : null, lcpElement: describe, cls: Math.round(window.__cls * 1000) / 1000, ttfb: nav ? Math.round(nav.responseStart) : null };
  });
  const headers = response.headers();
  await page.close();
  return { ...result, requests, bytes, fromCache, status: response.status(), cacheControl: headers['cache-control'] || '', setCookie: Boolean(headers['set-cookie']), images };
}

(async () => {
  const browser = await chromium.launch({ channel: process.env.E2E_CHANNEL || undefined });
  const report = { base, when: new Date().toISOString(), runs: RUNS, profile: '390x844 DPR3, CPU x4, 1.6Mbps/750kbps, 150ms RTT', pages: {} };
  for (const url of pages) {
    const cold = []; const warm = [];
    for (let i = 0; i < RUNS; i++) {
      const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 3, isMobile: true, hasTouch: true });
      if (process.env.LAB_CART) await fillCart(ctx, base, process.env.LAB_CART);
      cold.push(await measure(ctx, url));
      warm.push(await measure(ctx, url));
      await ctx.close();
    }
    const sum = (rs) => ({ requests: median(rs.map((r) => r.requests)), kb: Math.round(median(rs.map((r) => r.bytes)) / 1024), lcpMs: median(rs.map((r) => r.lcp ?? 0)), cls: median(rs.map((r) => r.cls)), ttfbMs: median(rs.map((r) => r.ttfb ?? 0)) });
    report.pages[url] = { status: cold[0].status, cacheControl: cold[0].cacheControl, setCookie: cold[0].setCookie, lcpElement: cold[cold.length - 1].lcpElement, cold: sum(cold), warm: sum(warm), images: cold[0].images };
    const p = report.pages[url];
    console.log(`${url}  ${p.status}  cold: ${p.cold.requests} req ${p.cold.kb} KB LCP ${p.cold.lcpMs} ms CLS ${p.cold.cls} | warm: ${p.warm.requests} req ${p.warm.kb} KB LCP ${p.warm.lcpMs} ms | LCP el: ${p.lcpElement} | ${p.cacheControl}`);
  }
  await browser.close();
  if (out) require('fs').writeFileSync(out, JSON.stringify(report, null, 2));
})();
