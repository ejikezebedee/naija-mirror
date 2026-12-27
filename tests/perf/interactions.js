// How long the page takes to answer a tap (tests/perf/README.md). LAB numbers from one machine, not field data.
// Usage: node tests/perf/interactions.js http://127.0.0.1:8030 [out.json]   (a server with the pretend shop, E2eShopSeeder)
// The same slowed phone as lab.js (CPU 4x). Each tap is done 5 times on a fresh page; the slowest and the median are reported:
// the time from the tap to the next picture on the screen, as the browser counts it for Interaction to Next Paint.
const { chromium, fillCart } = require('./browser');

const base = (process.argv[2] || 'http://127.0.0.1:8030').replace(/\/$/, '');
const RUNS = Number(process.env.LAB_RUNS || 5);
const shirt = '/shop/example-front-and-back-shirt';
const taps = [
  ['/shop', 'another currency', 'input[data-currency][value="NGN"]'],
  ['/shop', 'open the filters', '.shop-find summary'],
  ['/shop', 'quick look', '[data-quick] >> nth=0'],
  [shirt, 'choose a size', '.size-choice input[value="M"]'],
  [shirt, 'one more', '.buy-form .steps button >> nth=1'],
  [shirt, 'the picture of the back', '.gallery-previews a >> nth=1'],
  [shirt, 'the large picture', '[data-zoom] >> nth=0'],
  ['/cart', 'one more', '.cart-lines .steps button >> nth=1'],
  ['/cart', 'another currency', '.member-form input[data-currency][value="NGN"]'],
];

(async () => {
  const browser = await chromium.launch({ channel: process.env.E2E_CHANNEL || undefined });
  const report = { base, when: new Date().toISOString(), runs: RUNS, profile: '390x844 DPR3, CPU x4', taps: [] };
  for (const [url, name, selector] of taps) {
    const times = [];
    for (let i = 0; i < RUNS; i++) {
      const context = await browser.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 3, isMobile: true, hasTouch: true });
      if (url === '/cart') await fillCart(context, base, shirt);
      const page = await context.newPage();
      await (await context.newCDPSession(page)).send('Emulation.setCPUThrottlingRate', { rate: 4 });
      await page.addInitScript(() => {
        window.__events = [];
        new PerformanceObserver((list) => { for (const e of list.getEntries()) if (e.interactionId) window.__events.push(e.duration); }).observe({ type: 'event', buffered: true, durationThreshold: 16 });
      });
      await page.goto(base + url, { waitUntil: 'load' });
      await page.locator(selector).tap();
      await page.waitForFunction(() => window.__events.length > 0);
      times.push(await page.evaluate(() => Math.max(...window.__events)));
      await context.close();
    }
    times.sort((a, b) => a - b);
    report.taps.push({ page: url, tap: name, medianMs: times[Math.floor(times.length / 2)], slowestMs: times[times.length - 1] });
    console.log(`${url}  ${name}: median ${times[Math.floor(times.length / 2)]} ms, slowest ${times[times.length - 1]} ms`);
  }
  await browser.close();
  if (process.argv[3]) require('fs').writeFileSync(process.argv[3], JSON.stringify(report, null, 2) + '\n');
})();
