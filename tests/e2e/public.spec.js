// @ts-check
const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;

/** On a phone the theme, language and sign-in stand behind the Menu button (site.js): open it as a reader does. */
async function openMenu(page) {
  const menu = page.locator('[data-site-menu]');
  if (await menu.isVisible() && await menu.getAttribute('aria-expanded') === 'false') await menu.click();
}

/** Pages checked for WCAG 2.2 A/AA rules that axe can detect automatically (not a full audit). */
const pages = ['/', '/reader', '/politics', '/politics/data', '/search?q=governance', '/about', '/editorial-policy', '/corrections', '/contact', '/privacy', '/cookies', '/politics/data/search?q=test', '/login', '/no-such-page', '/podcast',
  // Editorial sections (register item ENG-07): one open (the seeded analysis stories), one not open yet; the sections index;
  // a story page with its related reporting (ENG-08).
  '/sections/beyond-the-headlines', '/sections/science-and-innovation', '/sections', '/news/demo-politics'];

for (const path of pages) {
  test(`axe WCAG A/AA: ${path}`, async ({ page }) => {
    await page.goto(path);
    const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
    const summary = results.violations.map((v) => `${v.id} (${v.impact}): ${v.nodes.length} node(s)`);
    expect(summary, summary.join('\n')).toEqual([]);
  });
}

test('dark theme persists across reloads without a flash', async ({ page }) => {
  await page.goto('/');
  const toggle = page.locator('[data-theme-toggle]').first();
  await openMenu(page);
  await toggle.click(); // system -> light
  await toggle.click(); // light -> dark
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  await page.reload();
  // theme-init.js runs synchronously in <head>, so the attribute is present at first paint.
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  await expect(toggle).toHaveText('Theme: dark');
  const background = await page.evaluate(() => getComputedStyle(document.body).backgroundColor);
  expect(background).toBe('rgb(18, 21, 18)');
});

test('the menu of a phone opens, closes with Escape and passes axe', async ({ page, isMobile }) => {
  test.skip(!isMobile, 'The Menu button is for phones');
  await page.goto('/');
  const menu = page.locator('[data-site-menu]');
  await expect(page.locator('[data-theme-toggle]').first()).toBeHidden();
  await menu.click();
  await expect(menu).toHaveAttribute('aria-expanded', 'true');
  await expect(page.locator('[data-theme-toggle]').first()).toBeVisible();
  const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
  expect(results.violations.map((v) => v.id)).toEqual([]);
  await page.keyboard.press('Escape');
  await expect(menu).toHaveAttribute('aria-expanded', 'false');
  await expect(menu).toBeFocused();
});

test('dark mode passes axe colour contrast', async ({ page }) => {
  await page.addInitScript(() => localStorage.setItem('mirror-theme', 'dark'));
  await page.goto('/');
  const results = await new AxeBuilder({ page }).withRules(['color-contrast']).analyze();
  expect(results.violations.map((v) => v.id)).toEqual([]);
});

test('skip link is the first focusable element and moves focus to main', async ({ page, isMobile }) => {
  test.skip(isMobile, 'Keyboard journey is desktop-only');
  await page.goto('/');
  await page.keyboard.press('Tab');
  const skip = page.locator('a.skip');
  await expect(skip).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/#main$/);
});

test('no horizontal overflow on any key page', async ({ page }) => {
  for (const path of ['/', '/reader', '/politics', '/politics/data', '/contact', '/privacy', '/cookies', '/login', '/podcast', '/sections/beyond-the-headlines', '/sections/science-and-innovation', '/news/demo-politics']) {
    await page.goto(path);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow, `${path} overflows by ${overflow}px`).toBeLessThanOrEqual(0);
  }
});

test('security headers and no inline script execution', async ({ page }) => {
  const response = await page.goto('/');
  const headers = response.headers();
  expect(headers['content-security-policy']).toContain("script-src 'self'");
  expect(headers['x-frame-options']).toBe('DENY');
  const errors = [];
  page.on('console', (m) => m.type() === 'error' && errors.push(m.text()));
  await page.reload();
  expect(errors.filter((e) => /Content Security Policy/i.test(e))).toEqual([]);
});

test('404 page is branded and noindex', async ({ page }) => {
  const response = await page.goto('/no-such-page');
  expect(response.status()).toBe(404);
  await expect(page.locator('h1')).toHaveText('We could not find that page');
  expect(response.headers()['x-robots-tag']).toContain('noindex');
});

test('newsletter sign-up gives a neutral confirmation message', async ({ page }) => {
  await page.goto('/');
  await page.fill('#newsletter-email', `e2e-${Date.now()}@example.invalid`);
  await page.click('#newsletter button');
  await expect(page.locator('#newsletter [role=status]')).toContainText('If this address can be subscribed');
});

test('every footer link is reachable by keyboard and opens a working page', async ({ page }) => {
  await page.goto('/');
  const links = page.locator('nav[aria-label="Footer"] a');
  // "Withdraw from an order" is there because the pretend shop (E2eShopSeeder) has orders.
  await expect(links).toHaveText(['About', 'Editorial policy', 'Corrections', 'Contact', 'Privacy', 'Withdraw from an order', 'Political database', 'RSS', 'Cookie settings']);
  const hrefs = await links.evaluateAll((els) => els.map((a) => a.getAttribute('href')));
  for (const href of hrefs) {
    const response = await page.request.get(href);
    expect(response.status(), href).toBe(200);
  }
  await links.last().focus();
  await expect(links.last()).toBeFocused();
});

test('contact form sends a message and confirms it with a reference', async ({ page }) => {
  await page.goto('/contact?category=news_tip');
  await expect(page.locator('#contact-category')).toHaveValue('news_tip');
  await page.fill('#contact-subject', 'E2E tip');
  await page.fill('#contact-message', 'An automated end-to-end test message.');
  await page.click('.contact-form button.primary');
  await expect(page.locator('#contact-result')).toContainText(/Your reference is NM-[A-Z2-9]{8}/);
  await expect(page.locator('#contact-result')).toBeFocused();
});

test('cookie settings loads nothing from third parties without analytics configured', async ({ page }) => {
  const external = [];
  const origin = new URL(process.env.E2E_BASE_URL || 'http://127.0.0.1:8000').origin;
  page.on('request', (r) => { if (!r.url().startsWith(origin)) external.push(r.url()); });
  await page.goto('/cookies');
  await expect(page.locator('[role=note]').first()).toContainText('does not currently use any optional cookies');
  await expect(page.locator('[data-consent]')).toHaveCount(0);
  expect(external).toEqual([]);
});

test('logo switches with the colour theme and icons are linked', async ({ page }) => {
  await page.goto('/');
  await expect(page.locator('.masthead .logo-light img')).toBeVisible();
  await expect(page.locator('.masthead .logo-dark img')).toBeHidden();
  await page.evaluate(() => { document.documentElement.dataset.theme = 'dark'; });
  await expect(page.locator('.masthead .logo-dark img')).toBeVisible();
  await expect(page.locator('.masthead .logo-light img')).toBeHidden();
  for (const href of await page.locator('link[rel="icon"], link[rel="apple-touch-icon"], link[rel="manifest"]').evaluateAll((els) => els.map((l) => l.getAttribute('href')))) {
    expect((await page.request.get(href)).status(), href).toBe(200);
  }
});

test('podcast hub links its feed and the feed is RSS', async ({ page, request }) => {
  await page.goto('/podcast');
  await expect(page.locator('link[rel="alternate"][href$="/podcast/feed.xml"]')).toHaveCount(1);
  const feed = await request.get('/podcast/feed.xml');
  expect(feed.status()).toBe(200);
  expect(feed.headers()['content-type']).toContain('application/rss+xml');
  expect(await feed.text()).toContain('xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd"');
});

test('an editorial section opens only with stories and stays out of search indexes until then', async ({ page }) => {
  // Twelve seeded analysis stories: Beyond the Headlines is open and listed on /sections.
  await page.goto('/sections/beyond-the-headlines');
  await expect(page.locator('h1')).toHaveText('Beyond the Headlines');
  await expect(page.locator('[data-area="Section: Lead story"]')).toBeVisible();
  await page.goto('/sections');
  await expect(page.locator('#editorial a', { hasText: 'Beyond the Headlines' })).toBeVisible();
  // No seeded story is filed in an investigations section: Global Investigations has not opened.
  await page.goto('/sections/global-investigations');
  await expect(page.locator('h1')).toHaveText('Global Investigations');
  await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', /noindex/);
  await expect(page.getByText('The first stories for this section are being prepared.')).toBeVisible();
  await expect(page.locator('#editorial a', { hasText: 'Global Investigations' })).toHaveCount(0);
});

test('editorial sections pass axe colour contrast in dark mode', async ({ page }) => {
  await page.addInitScript(() => localStorage.setItem('mirror-theme', 'dark'));
  for (const path of ['/sections/beyond-the-headlines', '/news/demo-politics']) {
    await page.goto(path);
    const results = await new AxeBuilder({ page }).withRules(['color-contrast']).analyze();
    expect(results.violations.map((v) => v.id), path).toEqual([]);
  }
});

test('reader entry is on every page, behind Menu on a phone, and keeps the newsroom separate', async ({ page }) => {
  await page.goto('/');
  const login = page.locator('.site-header .reader-link');
  await openMenu(page);
  await expect(login).toBeVisible();
  await login.click();
  await expect(page).toHaveURL(/\/reader$/);
  await expect(page.locator('#reader-email')).toBeVisible();
  await expect(page.locator('form[action$="/reader/code"]')).toHaveCount(1);
  await expect(page.locator('input[type="password"]')).toHaveCount(0);
  await expect(page.getByRole('link', {name:'Continue reading'})).toBeVisible();
});

test('a headline without spaces stays inside its column in the ranked list', async ({ page }) => {
  await page.goto('/');
  // The seeded site has no readers, so no "Most read": the list is added here as the templates write it. The front page
  // numbers it (home.blade.php); under a story it has no rank numbers (partials/most-read.blade.php).
  for (const [tag, name, numbered] of [['ol', 'ranked-list', true], ['ul', 'ranked-list unnumbered', false]]) {
    await page.evaluate(([element, className]) => {
      document.querySelector('#ranked-test')?.remove();
      const list = document.createElement(element);
      list.id = 'ranked-test';
      list.className = className;
      for (const headline of ['https://www.example.invalid/' + 'averylongaddress'.repeat(6), 'Senate passes budget']) {
        const link = document.createElement('a');
        link.href = '/';
        link.textContent = headline;
        list.appendChild(document.createElement('li')).appendChild(link);
      }
      document.querySelector('main').appendChild(list);
    }, [tag, name]);
    for (const width of [390, 768, 1300]) {
      await page.setViewportSize({ width, height: 844 });
      const past = await page.locator('#ranked-test a').first().evaluate((link) => Math.max(
        link.getBoundingClientRect().right - link.parentElement.getBoundingClientRect().right,
        document.documentElement.scrollWidth - document.documentElement.clientWidth));
      expect(past, `${name} at ${width} px`).toBeLessThanOrEqual(1);
    }
    const marker = await page.locator('#ranked-test li').first().evaluate((item) => getComputedStyle(item, '::before').content);
    expect(marker !== 'none', name).toBe(numbered);
  }
});
