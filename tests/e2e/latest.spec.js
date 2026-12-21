// @ts-check
const { test, expect } = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;

test('latest edition is accessible and filterable without losing a selection on update', async ({ page }) => {
  await page.goto('/latest');
  await expect(page.getByRole('heading', { name: 'Latest updates', level: 1 })).toBeVisible();
  await page.getByLabel('Section', { exact: true }).selectOption('business');
  await page.getByRole('button', { name: 'Show stories' }).click();
  await expect(page.locator('.updates article')).toHaveCount(1);
  await expect(page.locator('.updates article')).toContainText('resilient local economy');
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
  expect(result.violations.map(v => v.id)).toEqual([]);
  // Simulate a changed edition without writing to the database.
  await page.route('**/latest?check=1', route => route.fulfill({ contentType: 'text/plain', body: 'a'.repeat(64) }));
  await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
  const refresh = page.getByRole('link', { name: 'Show new updates' });
  await expect(refresh).toBeVisible();
  await expect(refresh).toHaveAttribute('href', /latest\?desk=business$/);
  await expect(page.locator('.updates article')).toHaveCount(1);
});

test('latest section filter also works without script', async ({ browser, baseURL }) => {
  const page = await browser.newPage({ baseURL, javaScriptEnabled: false });
  try {
    await page.goto('/latest?desk=business');
    await expect(page.locator('.updates article')).toHaveCount(1);
    await expect(page.locator('.updates time')).toContainText('WAT');
  } finally {
    await page.close();
  }
});
