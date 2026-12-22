// @ts-check
/**
 * The offline page (public/sw.js, public/offline.html): shown when a public page cannot be loaded, never in place of a
 * page that can, and never on sign-in, reader or staff pages. The last tests use a small server of their own, so that
 * the worker file can be changed as a release would change it.
 */
const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const fs = require('fs');
const http = require('http');
const path = require('path');

const OFFLINE = 'We could not load this page';
const ROOT = path.join(__dirname, '..', '..');
const KEPT = ['/assets/offline.css?offline', '/assets/theme-init.js?offline', '/offline.html'];

/** Resolves when the page's service worker is installed and in charge of the next page opened. */
const workerReady = (page) => page.evaluate(() => navigator.serviceWorker.ready.then((r) => r.active !== null));

/** Every address kept on the device, by cache name. */
const kept = (page) => page.evaluate(async () => {
  const all = {};
  for (const name of await caches.keys()) {
    all[name] = (await (await caches.open(name)).keys()).map((r) => r.url.replace(location.origin, '')).sort();
  }
  return all;
});

test('without a connection a public page shows the offline page, and the live page when back', async ({ page, context }) => {
  await page.goto('/');
  await workerReady(page);
  await context.setOffline(true);

  // A page never opened before, and one that was: both say so plainly; neither shows an old copy.
  for (const address of ['/politics', '/']) {
    await page.goto(address);
    await expect(page.locator('h1')).toHaveText(OFFLINE);
    expect(new URL(page.url()).pathname).toBe(address);
  }
  await page.getByRole('link', { name: 'Try again' }).click();
  await expect(page.locator('h1')).toHaveText(OFFLINE);

  await page.goto('/about?from=test');
  await context.setOffline(false);
  await page.getByRole('link', { name: 'Try again' }).click();
  await expect(page.locator('header.site-header')).toBeVisible();
  expect(page.url()).toContain('/about?from=test');
});

test('only the offline page and its two files are ever kept on the device', async ({ page }) => {
  await page.goto('/');
  await workerReady(page);
  for (const address of ['/politics', '/news/demo-governance', '/search?q=governance', '/']) {
    const response = await page.goto(address);
    expect(response.fromServiceWorker(), address).toBe(true);
    expect(response.status(), address).toBe(200);
  }
  expect(Object.values(await kept(page))).toEqual([KEPT]);
  // The site's own files are not handled, even those the offline page also has a copy of.
  const file = page.waitForResponse((r) => r.url().includes('/assets/theme-init.js'));
  await page.reload();
  expect((await file).fromServiceWorker()).toBe(false);
});

test('sign-in, reader, preview and staff pages are never handled', async ({ page, context }) => {
  await page.goto('/reader');
  await page.waitForTimeout(500);
  expect(await page.evaluate(() => navigator.serviceWorker.getRegistrations().then((all) => all.length))).toBe(0);

  await page.goto('/');
  await workerReady(page);
  const addresses = ['/login', '/reader', '/admin', '/advertiser', '/newsletter/confirm/' + 'a'.repeat(40), '/preview/1', '/invitations/' + 'a'.repeat(40)];
  for (const address of addresses) {
    expect((await page.goto(address)).fromServiceWorker(), address).toBe(false);
  }
  await page.goto('/');
  await context.setOffline(true);
  for (const address of addresses) {
    await expect(page.goto(address), address).rejects.toThrow(/ERR_INTERNET_DISCONNECTED/);
  }
});

test('a form sent without a connection is left to the browser', async ({ page, context }) => {
  await page.goto('/');
  await workerReady(page);
  await page.goto('/');
  await page.fill('#newsletter-email', 'e2e-offline@example.invalid');
  await context.setOffline(true);
  const failed = page.waitForEvent('requestfailed', (r) => r.method() === 'POST' && r.isNavigationRequest());
  await page.click('#newsletter button');
  await failed;
  await expect(page.locator('h1', { hasText: OFFLINE })).toHaveCount(0);
});

for (const theme of ['light', 'dark']) {
  test(`offline page follows the ${theme} theme, fits a phone and passes axe`, async ({ page, context }) => {
    await page.goto('/');
    await workerReady(page);
    await page.evaluate((value) => localStorage.setItem('mirror-theme', value), theme);
    // The device asks for the opposite, so this proves the reader's own choice is followed.
    await page.emulateMedia({ colorScheme: theme === 'dark' ? 'light' : 'dark' });
    await page.setViewportSize({ width: 390, height: 844 });
    await context.setOffline(true);
    await page.goto('/politics');
    await expect(page.locator('h1')).toHaveText(OFFLINE);
    expect(await page.evaluate(() => getComputedStyle(document.body).backgroundColor)).toBe(theme === 'dark' ? 'rgb(23, 27, 24)' : 'rgb(250, 248, 242)');
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
    await page.keyboard.press('Tab');
    await expect(page.getByRole('link', { name: 'Try again' })).toBeFocused();
    const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
    expect(results.violations.map((v) => v.id)).toEqual([]);
  });
}

test('a browser without service workers gets the page as before, without errors', async ({ page }) => {
  await page.addInitScript(() => { delete Object.getPrototypeOf(navigator).serviceWorker; });
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  await page.goto('/');
  expect(await page.evaluate(() => 'serviceWorker' in navigator)).toBe(false);
  await expect(page.locator('header.site-header')).toBeVisible();
  expect(errors).toEqual([]);
});

test.describe('changing the worker', () => {
  const file = (name) => fs.readFileSync(path.join(ROOT, name), 'utf8');
  const types = { '.html': 'text/html', '.css': 'text/css', '.js': 'text/javascript' };
  let server;
  let worker;
  let origin;

  test.beforeEach(async () => {
    worker = file('public/sw.js');
    server = http.createServer((request, response) => {
      const name = new URL(request.url, 'http://localhost').pathname;
      const asset = path.join(ROOT, 'public', name);
      // Kept for a year, as nginx sends static files, except the worker (deploy/nginx/security.conf).
      response.setHeader('Cache-Control', name.startsWith('/assets/') ? 'public, max-age=31536000, immutable' : 'no-cache');
      response.setHeader('Content-Type', types[path.extname(name)] || 'text/html');
      if (name === '/sw.js') response.end(worker);
      else if (types[path.extname(name)] && fs.existsSync(asset)) response.end(fs.readFileSync(asset));
      else response.end('<!doctype html><html lang="en"><title>Live</title><h1>Live page</h1><script src="/assets/site.js"></script></html>');
    });
    await new Promise((done) => server.listen(0, '127.0.0.1', () => done(null)));
    origin = `http://127.0.0.1:${server.address().port}`;
  });

  const stop = () => new Promise((done) => { server.close(done); server.closeAllConnections(); });
  test.afterEach(async () => { if (server.listening) await stop(); });

  test('a new version replaces the kept files and deletes the old ones', async ({ page }) => {
    await page.goto(origin);
    await workerReady(page);
    expect(await kept(page)).toEqual({ 'mirror-offline-v1': KEPT });

    worker = worker.replace("VERSION = 'v1'", "VERSION = 'v2'");
    await page.goto(origin + '/next');
    await expect.poll(() => kept(page)).toEqual({ 'mirror-offline-v2': KEPT });
    await stop();
    await page.goto(origin + '/next');
    await expect(page.locator('h1')).toHaveText(OFFLINE);
  });

  test('the switch-off worker removes itself and everything kept', async ({ page }) => {
    await page.goto(origin);
    await workerReady(page);
    expect((await page.goto(origin + '/next')).fromServiceWorker()).toBe(true);

    worker = file('deploy/service-worker/sw-off.js');
    await page.goto(origin + '/later');
    await expect.poll(() => kept(page)).toEqual({});
    await expect.poll(async () => (await page.goto(origin + '/later')).fromServiceWorker()).toBe(false);
    await expect(page.locator('h1')).toHaveText('Live page');
    await stop();
    await expect(page.goto(origin + '/later')).rejects.toThrow(/ERR_CONNECTION_REFUSED/);
  });
});
