// @ts-check
const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;

/** Pages checked for WCAG 2.2 A/AA rules that axe can detect automatically (not a full audit). */
const pages = ['/', '/politics', '/politics/data', '/search?q=governance', '/about', '/corrections', '/login', '/no-such-page'];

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
  await toggle.click(); // system -> light
  await toggle.click(); // light -> dark
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  await page.reload();
  // theme-init.js runs synchronously in <head>, so the attribute is present at first paint.
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  await expect(toggle).toHaveText('Theme: dark');
  const background = await page.evaluate(() => getComputedStyle(document.body).backgroundColor);
  expect(background).toBe('rgb(23, 27, 24)');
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
  for (const path of ['/', '/politics', '/politics/data', '/login']) {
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
