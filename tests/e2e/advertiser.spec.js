// @ts-check
const fs = require('fs');
const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const { STATE } = require('./global-setup');

/**
 * Advertiser portal pages, signed in as the throw-away e2e advertiser: WCAG 2.2 A/AA rules axe can detect, no
 * horizontal overflow on phones, the dark theme, and no way into the newsroom. Skipped when the e2e advertiser was
 * not seeded (see global-setup.js).
 */
test.describe('advertiser portal', () => {
  test.skip(() => !fs.existsSync(STATE), 'e2e advertiser not seeded (php artisan db:seed --class=E2eAdvertiserSeeder)');
  test.use({ storageState: fs.existsSync(STATE) ? STATE : undefined });

  const pages = ['/advertiser', '/advertiser/campaigns/create', '/advertiser/sponsored', '/advertiser/invoices', '/advertiser/security'];

  for (const path of pages) {
    test(`axe WCAG A/AA: ${path}`, async ({ page }) => {
      await page.goto(path);
      await expect(page.locator('h1')).toBeVisible();
      const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
      const summary = results.violations.map((v) => `${v.id} (${v.impact}): ${v.nodes.length} node(s)`);
      expect(summary, summary.join('\n')).toEqual([]);
    });
  }

  test('campaign page passes axe and does not overflow', async ({ page }) => {
    await page.goto('/advertiser');
    await page.getByRole('link', { name: 'E2E draft campaign' }).click();
    await expect(page.locator('h1')).toHaveText('E2E draft campaign');
    const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
    expect(results.violations.map((v) => v.id)).toEqual([]);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow).toBeLessThanOrEqual(0);
  });

  test('no horizontal overflow and dark mode contrast', async ({ page }) => {
    for (const path of pages) {
      await page.goto(path);
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      expect(overflow, `${path} overflows by ${overflow}px`).toBeLessThanOrEqual(0);
    }
    await page.addInitScript(() => localStorage.setItem('mirror-theme', 'dark'));
    await page.goto('/advertiser');
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    const results = await new AxeBuilder({ page }).withRules(['color-contrast']).analyze();
    expect(results.violations.map((v) => v.id)).toEqual([]);
  });

  test('the newsroom stays closed to an advertiser', async ({ page }) => {
    const response = await page.goto('/admin');
    expect(response?.status()).toBe(403);
  });
});
