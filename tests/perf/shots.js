// First-screen screenshots at 320, 390, 768 and 1280 px wide, light and dark (tests/perf/README.md).
// Usage: node tests/perf/shots.js http://127.0.0.1:8030 docs/perf/screenshots/after
const fs = require('fs');
const path = require('path');
const { chromium } = require(path.join(__dirname, '..', 'e2e', 'node_modules', 'playwright'));

const base = (process.argv[2] || 'http://127.0.0.1:8030').replace(/\/$/, '');
const dir = process.argv[3] || 'shots';
const pages = (process.env.SHOT_PAGES || 'home=/,article=/news/lab-nigeria-2').split(',').map((p) => p.split('='));
const widths = [[320, 640], [390, 844], [768, 1024], [1280, 900]];

(async () => {
  fs.mkdirSync(dir, { recursive: true });
  const browser = await chromium.launch();
  for (const theme of ['light', 'dark']) {
    for (const [w, h] of widths) {
      const ctx = await browser.newContext({ viewport: { width: w, height: h }, deviceScaleFactor: 1, colorScheme: theme, isMobile: w < 768, hasTouch: w < 768 });
      await ctx.addInitScript((t) => localStorage.setItem('mirror-theme', t), theme);
      const page = await ctx.newPage();
      for (const [name, url] of pages) {
        await page.goto(base + url, { waitUntil: 'load' });
        await page.waitForTimeout(300);
        const file = path.join(dir, `${name}-${w}-${theme}.jpg`);
        await page.screenshot({ path: file, type: 'jpeg', quality: 70 });
        console.log(file);
      }
      await ctx.close();
    }
  }
  await browser.close();
})();
