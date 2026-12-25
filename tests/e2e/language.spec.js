const { test, expect } = require('@playwright/test');

/** On a phone the theme, language and sign-in stand behind the Menu button (site.js): open it as a reader does. */
async function openMenu(page) {
  const menu = page.locator('[data-site-menu]');
  if (await menu.isVisible() && await menu.getAttribute('aria-expanded') === 'false') await menu.click();
}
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
  // The warning and the way back stay in sight, also while the menu of a phone is closed.
  await expect(page.locator('#mirror-languages [role=status]')).toBeVisible();
  await expect(page.locator('#mirror-languages button')).toBeVisible();
  await page.locator('#reader-email').fill('reader@example.org');
  await openMenu(page);
  await page.locator('#mirror-languages button').click();
  await expect(page.locator('#reader-email')).toHaveValue('reader@example.org');
  await expect(page.locator('.reader-panel h1')).toHaveText('Sign in or join free');
  await page.reload();
  await expect(page.locator('#edition-language')).toHaveValue('en');
  await openMenu(page);
  await expect(page.locator('#edition-language option[value="ns"]')).toHaveAttribute('lang','nso');
  await page.selectOption('#edition-language','ar');
  await expect(page.locator('html')).toHaveAttribute('dir','rtl');
  await page.selectOption('#edition-language','auto');
  await expect(page.locator('html')).toHaveAttribute('lang','de');
});

test('unverified money amounts remain original and a known index decline keeps its direction', async ({page}) => {
  await page.route('**/edition/language', r=>r.fulfill({json:{language:'en'}}));
  await page.route('**/edition/text', r=>r.fulfill({json:{translations:r.request().postDataJSON().texts.map(()=> 'Untrusted rendering')}}));
  await page.goto('/reader');
  await page.evaluate(()=>{
    document.querySelector('.reader-panel h1').textContent='Nigerian equities fall as NGX All-Share Index slips 0.25% to 225,958.05';
    document.querySelector('.reader-panel p').textContent='The budget is N13.84 trillion.';
  });
  await openMenu(page);
  await page.selectOption('#edition-language','fr');
  await expect(page.locator('.reader-panel h1')).toContainText('baisse de 0,25 %');
  await expect(page.locator('.reader-panel p').first()).toHaveText('The budget is N13.84 trillion.');
  await page.locator('#mirror-languages button').click();
  await expect(page.locator('.reader-panel h1')).toContainText('slips 0.25%');
});
