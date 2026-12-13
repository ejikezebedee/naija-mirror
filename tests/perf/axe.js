// axe-core WCAG 2.2 A/AA scan of the core templates at 320, 390, 768 and 1280 px, light and dark (tests/perf/README.md).
// Usage: node tests/perf/axe.js http://127.0.0.1:8030 [out.json]. Lists every violation; exits 1 on serious/critical.
const path = require('path');
const nm = path.join(__dirname, '..', 'e2e', 'node_modules');
const { chromium } = require(path.join(nm, 'playwright'));
const AxeBuilder = require(path.join(nm, '@axe-core', 'playwright')).default;

const base = (process.argv[2] || 'http://127.0.0.1:8030').replace(/\/$/, '');
const pages = (process.env.AXE_PAGES || '/,/news/lab-nigeria-2,/news/lab-opinion-1,/sections/world,/authors/ada-okafor,/search?q=budget,/search,/podcast').split(',');
const widths = [320, 390, 768, 1280];

(async () => {
  const browser = await chromium.launch();
  const found = []; let blocking = 0;
  for (const theme of ['light', 'dark']) {
    for (const w of widths) {
      const ctx = await browser.newContext({ viewport: { width: w, height: 900 }, colorScheme: theme });
      await ctx.addInitScript((t) => localStorage.setItem('mirror-theme', t), theme);
      const page = await ctx.newPage();
      for (const url of pages) {
        await page.goto(base + url, { waitUntil: 'load' });
        const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
        for (const v of r.violations) {
          if (v.impact === 'serious' || v.impact === 'critical') blocking++;
          found.push({ theme, width: w, url, id: v.id, impact: v.impact, nodes: v.nodes.length, sample: v.nodes[0] && v.nodes[0].target.join(' ') });
        }
      }
      await ctx.close();
    }
  }
  await browser.close();
  for (const f of found) console.log(`${f.theme} ${f.width} ${f.url}  ${f.id} (${f.impact}) x${f.nodes}  ${f.sample}`);
  console.log(`${found.length} violation group(s), ${blocking} serious/critical, over ${pages.length} pages x ${widths.length} widths x 2 themes`);
  if (process.argv[3]) require('fs').writeFileSync(process.argv[3], JSON.stringify(found, null, 2));
  process.exit(blocking ? 1 : 0);
})();
