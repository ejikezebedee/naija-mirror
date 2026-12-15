const { test, expect } = require('@playwright/test');
test('automatic language, plain text, persistent override and original', async ({page}) => {
  await page.route('**/edition/language', r=>r.fulfill({json:{language:'de'}}));
  await page.route('**/edition/text', r=>{
    const {texts}=r.request().postDataJSON();
    return r.fulfill({json:{translations:texts.map(t=>'DE '+t+' <i>Test</i>')}});
  });
  await page.goto('/reader');
  await expect(page.locator('.reader-panel h1')).toHaveText('Kostenlos anmelden oder registrieren');
  await expect(page.locator('.reader-panel p').first()).toContainText('<i>Test</i>');
  await expect(page.locator('.reader-panel i')).toHaveCount(0);
  await page.locator('#reader-email').fill('reader@example.org');
  await page.locator('#mirror-languages button').click();
  await expect(page.locator('#reader-email')).toHaveValue('reader@example.org');
  await expect(page.locator('.reader-panel h1')).toHaveText('Sign in or join free');
  await page.reload();
  await expect(page.locator('#edition-language')).toHaveValue('en');
  await expect(page.locator('#edition-language option[value="ns"]')).toHaveAttribute('lang','nso');
  await page.selectOption('#edition-language','ar');
  await expect(page.locator('html')).toHaveAttribute('dir','rtl');
  await page.selectOption('#edition-language','auto');
  await expect(page.locator('html')).toHaveAttribute('lang','de');
});
