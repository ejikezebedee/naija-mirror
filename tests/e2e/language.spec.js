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
  // Our own German words where we have them, a machine's for the rest. What a machine sends is text, never HTML.
  await expect(page.locator('.reader-panel p').first()).toHaveText('The Naija Mirror · Leser');
  await expect(page.locator('.reader-panel p').filter({hasText:'DE Read every story'})).toContainText('<i>Test</i>');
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

test('a translated page covers nothing in the top line and does not run off the screen', async ({page}) => {
  await page.route('**/edition/text', r=>r.fulfill({json:{translations:r.request().postDataJSON().texts}}));
  for (const lang of ['de','ar']) {
    await page.unroute('**/edition/language');
    await page.route('**/edition/language', r=>r.fulfill({json:{language:lang}}));
    await page.goto('/reader');
    await expect(page.locator('html')).toHaveAttribute('lang',lang);
    await expect(page.locator('#mirror-languages button')).toBeVisible();
    const [covered,wide]=await page.evaluate(()=>{
      const box=e=>e.getBoundingClientRect(), bar=document.querySelector('#mirror-languages');
      const shown=e=>box(e).width>0&&!e.children.length;
      const others=[...document.querySelectorAll('.topline *')].filter(shown);
      return [[...bar.querySelectorAll('span,button')].filter(shown).some(a=>others.some(o=>{const p=box(a),q=box(o);return p.left<q.right-1&&q.left<p.right-1&&p.top<q.bottom-1&&q.top<p.bottom-1})),
        document.documentElement.scrollWidth-document.documentElement.clientWidth];
    });
    expect(covered,lang).toBe(false);
    expect(wide,lang).toBeLessThanOrEqual(1);
  }
});

test('the shop speaks German in our own words, the machine is not asked for them', async ({page}) => {
  const asked=[];
  await page.route('**/edition/language', r=>r.fulfill({json:{language:'de'}}));
  await page.route('**/edition/text', r=>{const {texts}=r.request().postDataJSON();asked.push(...texts);return r.fulfill({json:{translations:texts.map(()=>'MASCHINE')}})});
  await page.goto('/cart');
  await expect(page.locator('main h1')).toHaveText('Ihr Warenkorb');
  await expect(page.locator('main')).toContainText('Ihr Warenkorb ist leer.');
  expect(asked).not.toContain('Your cart is empty.');
});
