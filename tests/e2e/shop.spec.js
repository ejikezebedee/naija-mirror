// @ts-check
/**
 * The shop as a buyer meets it, on the pretend shop of database/seeders/E2eShopSeeder.php: made-up products, test prices, and the
 * practice payment instead of a payment company (MEMBERSHIP_GATEWAY=practice). SIMULATION: no money moves and Paystack's own page
 * is never opened, so the way to it and back is not proven here.
 */
const base = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const fs = require('fs');
const path = require('path');
const { SHOP, OFFICE, MAIL } = require('./global-setup.js');

// The server of the checks answers one question at a time, so a loaded computer gets more time before something counts as missing.
const expect = base.expect.configure({ timeout: 15_000 });
if (!fs.existsSync(SHOP)) throw new Error('The pretend shop is not there: php artisan db:seed --class=E2eShopSeeder');
const { orders } = JSON.parse(fs.readFileSync(SHOP, 'utf8'));
const shirt = '/shop/example-front-and-back-shirt';
const guide = '/shop/example-digital-guide';
const AA = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];

/** Every test here also fails when a page writes an error to the console or loads something from another site. */
const test = base.test.extend({
  quiet: [async ({ context, baseURL }, use) => {
    const wrong = [];
    context.on('console', (m) => { if (m.type() === 'error') wrong.push(`console: ${m.text()} (${m.location().url})`); });
    context.on('weberror', (e) => wrong.push(`script: ${e.error().message}`));
    context.on('request', (r) => { if (/^https?:/.test(r.url()) && !r.url().startsWith(baseURL + '/')) wrong.push(`from another site: ${r.url()}`); });
    // Every page asks which language to show, at most 120 times a minute from one address. A fast computer opens more pages than that
    // here, so the answer is given at once; language.spec.js and VisitorLanguageTest look at the language itself.
    await context.route('**/edition/language', (r) => r.fulfill({ json: { language: 'en' } }));
    await use(wrong);
    expect(wrong).toEqual([]);
  }, { auto: true }],
});

const orderPage = (state) => '/shop/order/' + orders[state];
const returnPage = orderPage('returning') + '/return/' + orders.return;
const size = (page, name) => page.locator('.product-buy .size-choice label', { hasText: new RegExp(`^\\s*${name}\\b`) });

async function toCart(page, address, option = null) {
  await page.goto(address);
  if (option) await size(page, option).click();
  await page.locator('.product-buy .buy-button').click();
  // With JavaScript the cart slides in and the page stays; without it the cart page opens.
  const slid = page.getByRole('dialog', { name: 'Your cart' });
  await expect(slid.or(page.locator('.cart-added')).first()).toContainText('is in your cart');
  if (!page.url().endsWith('/cart')) await page.goto('/cart');
  await expect(page.locator('#checkout-title')).toBeVisible();
}

async function fillAddress(page, email) {
  await page.locator('#co-name').fill('Example Buyer');
  await page.locator('#co-country').selectOption('NG');
  await page.locator('#co-street').fill('1 Example Street');
  await page.locator('#co-city').fill('Enugu');
  await page.locator('#co-region').fill('Enugu');
  await page.locator('#co-phone').fill('+234 800 000 0000');
  await page.locator('#co-email').fill(email);
}

async function barriers(page) {
  // Not before the style sheets and letters are there: without them everything is smaller and closer together than a visitor sees.
  await page.waitForLoadState('load');
  await page.evaluate(() => document.fonts.ready.then(() => true));
  const results = await new AxeBuilder({ page }).withTags(AA).analyze();
  return results.violations.map((v) => `${v.id} (${v.impact}): ${v.nodes.map((n) => `${n.target} ${n.failureSummary?.split('\n')[1]?.trim()}`).join(' | ')}`);
}

/** What is folded away counts too. */
const unfold = (page) => page.evaluate(() => document.querySelectorAll('main details').forEach((one) => { one.open = true; }));

const sideways = (page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

test.setTimeout(90_000);

test('a shirt is found, seen from both sides, and only a size that is there can be bought', async ({ page }) => {
  await page.goto('/shop');
  await page.locator('.product h2 a, .product h3 a', { hasText: 'Example Front and Back Shirt' }).first().click();
  await expect(page.locator('h1')).toHaveText('Example Front and Back Shirt');

  const [front, back] = [page.locator('#picture-front img'), page.locator('#picture-back img')];
  await expect(front).toBeInViewport();
  await expect.poll(() => front.evaluate((img) => img.naturalWidth)).toBeGreaterThan(0);
  await expect(front).toHaveAttribute('alt', 'Example Front and Back Shirt, front');
  await expect(back).not.toBeInViewport();
  await page.locator('.gallery-previews a', { hasText: 'Back' }).click();
  await expect(back).toBeInViewport();
  await expect(front).not.toBeInViewport();
  await expect.poll(() => back.evaluate((img) => img.naturalWidth)).toBeGreaterThan(0);
  await expect(page.locator('.gallery-previews a', { hasText: 'Back' })).toHaveAttribute('aria-current', 'true');
  await page.locator('#picture-back a').click();
  const large = page.getByRole('dialog', { name: 'Large picture' });
  await expect(large.locator('img')).toHaveAttribute('alt', 'Example Front and Back Shirt, back');
  await page.keyboard.press('Escape');
  await expect(large).toBeHidden();

  await expect(size(page, 'L')).toContainText('sold out');
  await expect(size(page, 'L').locator('input')).toBeDisabled();
  await expect(size(page, 'XL')).toContainText('left');
  // Without a size nothing is sent.
  await page.locator('.product-buy .buy-button').click();
  await expect(page).toHaveURL(new RegExp(shirt + '$'));
  // Somebody who sends the sold-out size anyway is refused.
  const form = page.locator('.product-buy .buy-form');
  const refused = await page.request.post('/cart', { headers: { Referer: page.url() }, form: { _token: await form.locator('[name=_token]').inputValue(), product: await form.locator('[name=product]').inputValue(), option: 'L', quantity: '1' } });
  expect(await refused.text()).toContain('role="alert"');
  await page.goto('/cart');
  await expect(page.locator('main')).toContainText('Your cart is empty.');
});

test('the number in the cart changes, and what is taken out is gone', async ({ page }) => {
  await toCart(page, shirt, 'M');
  const line = page.locator('.cart-lines > li');
  const products = page.locator('.order-lines [data-price-in="USD"]', { hasText: 'Products' }).locator('dd');
  await expect(products).toHaveText('$25');
  await line.getByRole('button', { name: 'One more' }).click();
  await expect(products).toHaveText('$50');
  await expect(page.locator('[data-cart-said]')).toHaveText('Your cart is updated.');
  await expect(line.locator('input[type=number]')).toHaveValue('2');
  // The number stays after the page is opened again, and beside the link to the cart.
  await page.reload();
  await expect(line.locator('input[type=number]')).toHaveValue('2');
  await page.goto('/shop');
  await expect(page.locator('.shop-cart-link')).toContainText('(2)');
  await page.goto('/cart');
  await line.getByRole('button', { name: /^Remove/ }).click();
  await expect(page.locator('main')).toContainText('Your cart is empty.');
});

test('the quick look puts a size into the cart that slides in', async ({ page }) => {
  await page.goto('/shop');
  await page.locator('[data-quick]', { hasText: 'Example Front and Back Shirt' }).first().click();
  const look = page.getByRole('dialog', { name: 'Quick look' });
  await expect(look.locator('h2')).toBeFocused();
  await expect(look.locator('input[value="L"]')).toBeDisabled();
  await look.locator('.size-choice label', { hasText: /^\s*S\b/ }).click();
  expect(await barriers(page)).toEqual([]);
  await look.getByRole('button', { name: 'Add to cart' }).click();
  const cart = page.getByRole('dialog', { name: 'Your cart' });
  await expect(cart).toContainText('is in your cart');
  await expect(cart).toContainText('Size S');
  expect(await barriers(page)).toEqual([]);
  expect(await sideways(page)).toBeLessThanOrEqual(0);
  await cart.getByRole('button', { name: /^Remove/ }).click();
  await expect(cart).toContainText('Your cart is empty.');
  await cart.getByRole('button', { name: 'Close' }).click();
  await expect(cart).toBeHidden();
});

test('the search and a filter find what was asked for', async ({ page }) => {
  await page.goto('/shop');
  const names = page.locator('.price-choice .product h2');
  await page.locator('#shop-q').click();
  await page.keyboard.type('blue');
  const first = page.getByRole('option', { name: /Example Blue Shirt/ });
  await expect(first).toBeVisible();
  expect(await barriers(page)).toEqual([]);
  // The arrow marks a suggestion and Enter opens it; Escape closes the list and Enter then searches.
  await page.keyboard.press('ArrowDown');
  await expect(first).toHaveAttribute('aria-selected', 'true');
  await expect(page.locator('#shop-q')).toHaveAttribute('aria-activedescendant', await first.getAttribute('id'));
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/\/shop\/example-blue-shirt$/);
  await page.goto('/shop');
  await page.locator('#shop-q').click();
  await page.keyboard.type('blue');
  await expect(first).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(first).toBeHidden();
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/[?&]q=blue/);
  await expect(names.filter({ hasText: 'Example Blue Shirt' })).toHaveCount(1);
  await expect(names.filter({ hasText: 'Example Digital Guide' })).toHaveCount(0);

  await page.goto('/shop');
  await page.locator('.shop-find summary').click();
  await page.locator('.shop-find [name=colour]').selectOption({ label: 'Green' });
  await page.locator('.shop-find [name=available]').check();
  expect(await barriers(page)).toEqual([]);
  await page.locator('.shop-find-more .button').click();
  await expect(page).toHaveURL(/colour=/);
  await expect(page.locator('.shop-count')).toContainText('1 product');
  await expect(names).toHaveText(['Example Front and Back Shirt']);
  await page.goto('/shop?q=zzzznothing');
  await expect(page.locator('.shop-count')).toContainText('Nothing in the shop fits what you asked for.');
});

test('the currency a buyer chooses stays from the shop to the checkout', async ({ page }) => {
  await page.goto('/shop');
  const price = page.locator('.product', { hasText: 'Example Blue Shirt' }).first().locator('.product-price > span:visible');
  await expect(price).toHaveText(['$19']);
  await page.locator('.currency-choice label', { hasText: '₦' }).click();
  await expect(price).toHaveText(['₦26,000']);
  await toCart(page, '/shop/example-blue-shirt', 'M');
  await expect(page.locator('.cart-lines .product-price > span:visible')).toHaveText(['₦26,000']);
  await expect(page.locator('.member-form input[name=currency]:checked')).toHaveValue('NGN');
  // Euros are a price to read: the buyer is told first what is charged.
  await page.locator('.currency-choice label', { hasText: '€' }).click();
  await expect(page.locator('.cart-lines .product-price > span:visible')).toHaveText(['About €17']);
  await expect(page.locator('p[data-price-in="EUR"]:visible')).toContainText('You are charged in US dollars');
});

test('a buyer goes through the checkout to the payment, with a discount code', async ({ page }, info) => {
  await toCart(page, shirt, 'S');
  await page.locator('#co-code').fill('EXAMPLE10');
  await page.getByRole('button', { name: 'Use this code' }).click();
  await expect(page.locator('dl[data-cart-sums]')).toContainText('$2.50');
  // Something forgotten: the browser says so and nothing is ordered.
  await page.locator('[data-cart-pay]').click();
  await expect(page).toHaveURL(/\/cart$/);
  await fillAddress(page, `e2e-checkout-${info.project.name}@example.invalid`);
  await page.locator('[data-cart-pay]').click();

  await expect(page).toHaveURL(/\/shop\/order\/[0-9a-f-]{36}$/);
  await expect(page.locator('h1')).toHaveText('Check your order');
  await expect(page.locator('.order-total dd')).toHaveText('$27.50'); // 25 less 2.50, and 5 for the delivery
  await page.getByRole('link', { name: 'Pay $27.50' }).click();
  // The last page before a payment company is the one above. This one stands in for the company.
  await expect(page.locator('h1')).toHaveText('Practice payment');
  await page.getByRole('button', { name: 'Pretend to pay $27.50' }).click();
  await expect(page.locator('h1')).toHaveText('Thank you');
  await expect(page.locator('.order-total')).toContainText('Paid');
  await page.goto('/cart');
  await expect(page.locator('main')).toContainText('Your cart is empty.');
});

test('a file is sold only after the buyer agreed, and can be downloaded after paying', async ({ page }, info) => {
  await toCart(page, guide);
  await page.locator('#co-email').fill(`e2e-file-${info.project.name}@example.invalid`);
  await page.locator('[data-cart-pay]').click();
  await expect(page).toHaveURL(/\/cart$/);
  await page.locator('[name=downloads]').check();
  await page.locator('[data-cart-pay]').click();
  await page.getByRole('link', { name: 'Pay $9' }).click();
  await expect(page.getByRole('link', { name: /^Download/ })).toHaveCount(0);
  await page.getByRole('button', { name: /Pretend to pay/ }).click();
  const link = page.getByRole('link', { name: /^Download Example Digital Guide/ });
  await expect(link).toBeVisible();
  const file = await page.request.get(await link.getAttribute('href'));
  expect(file.status()).toBe(200);
  expect(await file.text()).toContain('%PDF-1.4');
});

const states = {
  open: ['Check your order', 'Pay $55'],
  paid: ['Thank you', 'We email you when your parcel is on its way.'],
  sent: ['Thank you', 'EXAMPLE-123'],
  arrived: ['Thank you', 'Send something back'],
  returning: ['Thank you', 'Your returns and withdrawals'],
  refunded: ['This order was refunded', 'Total'],
};
for (const [state, [title, words]] of Object.entries(states)) {
  test(`the page of an order: ${state}`, async ({ page }) => {
    await page.goto(orderPage(state));
    await expect(page.locator('h1')).toHaveText(title);
    await expect(page.locator('main')).toContainText(words);
    await unfold(page);
    expect(await sideways(page)).toBeLessThanOrEqual(0);
    expect(await barriers(page)).toEqual([]);
    await page.setViewportSize({ width: 320, height: 640 });
    expect(await sideways(page), 'at 320 px').toBeLessThanOrEqual(0);
  });
}

test('a code typed just before "Continue to payment" counts, and the first press is not lost', async ({ page }, info) => {
  await toCart(page, shirt, 'S');
  await fillAddress(page, `e2e-press-${info.project.name}@example.invalid`);
  await page.locator('#co-code').fill('EXAMPLE10');
  await page.locator('[data-cart-pay]').click();
  await expect(page).toHaveURL(/\/shop\/order\/[0-9a-f-]{36}$/);
  await expect(page.locator('.order-total dd')).toHaveText('$27.50');

  // A code that is not valid is said first; nobody goes on without noticing.
  await toCart(page, shirt, 'S');
  await fillAddress(page, `e2e-press-${info.project.name}@example.invalid`);
  await page.locator('#co-code').fill('NOT-A-CODE');
  await page.locator('[data-cart-pay]').click();
  await expect(page.locator('[data-choices-said]')).toContainText('The code NOT-A-CODE is not valid.');
  await expect(page).toHaveURL(/\/cart$/);
  await expect(page.locator('[data-cart-pay]')).toBeEnabled();
});

test('an answer that never comes does not hold the way to the payment for ever', async ({ page }) => {
  await page.clock.install();
  await toCart(page, shirt, 'S');
  await page.route('**/cart', (route) => route.request().method() === 'POST' ? undefined : route.continue()); // no answer at all
  await page.locator('#co-code').fill('EXAMPLE10');
  await page.locator('#co-code').press('Tab');
  await expect(page.locator('[data-cart-pay]')).toHaveAttribute('aria-busy', 'true');
  const again = page.waitForEvent('load');
  await page.clock.runFor(25_000);
  await again;
  await expect(page.locator('[data-cart-pay]')).not.toHaveAttribute('aria-busy');
});

test('a buyer signs in with the code from the email and finds the order, the wish list and the way out', async ({ page }, info) => {
  test.skip(!process.env.E2E_MAIL_PORT, 'The site under test sends its emails nowhere (E2E_MAIL_PORT)');
  const email = `e2e-reader-${info.project.name}-${Date.now()}@example.invalid`;
  await toCart(page, '/shop/example-free-sheet');
  await page.locator('#co-email').fill(email);
  await page.locator('[data-cart-pay]').click();
  await expect(page.locator('h1')).toHaveText('Thank you');

  await page.goto('/reader');
  await page.locator('#reader-email').fill(email);
  await page.getByRole('button', { name: 'Email me a code' }).click();
  await expect(page.locator('h1')).toHaveText('Check your email');
  expect(await barriers(page)).toEqual([]);
  let code;
  await expect.poll(() => {
    const kept = path.join(MAIL, email + '.txt');
    return code = fs.existsSync(kept) ? (fs.readFileSync(kept, 'utf8').match(/code for The Naija Mirror is (\d{8})/) || [])[1] : null;
  }).toMatch(/^\d{8}$/);
  // A wrong code opens nothing.
  await page.locator('#reader-code').fill(code === '12345678' ? '87654321' : '12345678');
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await expect(page.locator('.reader-panel [role=alert]')).toContainText('Invalid or expired code');
  await page.locator('#reader-code').fill(code);
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();

  await page.goto(shirt);
  await page.getByRole('button', { name: 'Add to my wish list' }).click();
  await expect(page.locator('.product-buy')).toContainText('On your wish list.');
  await page.goto('/reader');
  await expect(page.locator('h1')).toHaveText('My account');
  await expect(page.locator('main')).toContainText('Example Free Sheet');
  await expect(page.getByRole('heading', { name: 'My wish list' })).toBeVisible();
  await expect(page.locator('main').getByRole('link', { name: 'Example Front and Back Shirt' })).toBeVisible();
  expect(await sideways(page)).toBeLessThanOrEqual(0);
  expect(await barriers(page)).toEqual([]);
  await page.setViewportSize({ width: 320, height: 640 });
  expect(await sideways(page), 'at 320 px').toBeLessThanOrEqual(0);
  await page.locator('main').getByRole('button', { name: 'Sign out', exact: true }).click();
  await page.goto('/reader');
  await expect(page.locator('h1')).toHaveText('Sign in or join free');
});

test('a shirt is chosen and bought with the keyboard alone, and it always shows where it is', async ({ page, isMobile }, info) => {
  test.skip(isMobile, 'Keyboard journey is desktop-only');
  /** Tab until this has the focus. Everything it stops at on the way can be seen and shows the focus. */
  const tabTo = async (selector) => {
    for (let i = 0; i < 90; i++) {
      await page.keyboard.press('Tab');
      const now = await page.evaluate((wanted) => {
        const e = document.activeElement;
        const box = e.getBoundingClientRect();
        // What looks focused may be the thing itself, or the label around a radio button.
        const shows = [e, e.nextElementSibling, e.closest('label'), e.parentElement].some((one) => one && (getComputedStyle(one).outlineStyle !== 'none' || getComputedStyle(one).boxShadow !== 'none'));
        return { name: e.outerHTML.slice(0, 160), there: e.matches(wanted), body: e === document.body, shows, seen: box.width > 0 && box.height > 0 };
      }, selector);
      if (!now.body) expect(now.shows && now.seen, 'The focus is not to be seen: ' + now.name).toBe(true);
      if (now.there) return;
    }
    throw new Error('The keyboard never comes to ' + selector);
  };
  await page.goto(shirt);
  await tabTo('.size-choice input');
  await page.keyboard.press('ArrowRight');
  await page.keyboard.press('ArrowRight');
  // From M straight to XL: the sold-out size in between cannot be chosen.
  await expect(size(page, 'XL').locator('input')).toBeChecked();
  await page.keyboard.press('ArrowLeft');
  await expect(size(page, 'M').locator('input')).toBeChecked();
  await tabTo('.product-buy .buy-button');
  await page.keyboard.press('Enter');
  // The cart slides in and takes the focus; its way to the checkout is reached with the same key.
  await expect(page.getByRole('dialog', { name: 'Your cart' })).toContainText('is in your cart');
  await tabTo('dialog[open] .buy-button');
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/\/cart$/);
  // The address changes before anything of the page is there, and then nothing can have the focus.
  await page.waitForLoadState('load');
  await expect(page.locator('#checkout-title')).toBeVisible();
  await tabTo('.cart-lines .steps button[aria-label="One more"]');
  await page.keyboard.press('Enter');
  await expect(page.locator('[data-cart-said]')).toHaveText('Your cart is updated.');
  // The focus did not jump away while the cart was drawn again.
  await expect(page.locator('.cart-lines .steps button[aria-label="One more"]')).toBeFocused();
  for (const [box, words] of [['#co-name', 'Example Buyer'], ['#co-country', 'Nigeria'], ['#co-street', '1 Example Street'], ['#co-city', 'Enugu'], ['#co-region', 'Enugu'], ['#co-phone', '+234 800 000 0000'], ['#co-email', `e2e-keys-${info.project.name}@example.invalid`]]) {
    await tabTo(box);
    await page.keyboard.type(words);
  }
  await tabTo('[data-cart-pay]');
  await page.keyboard.press('Enter');
  await expect(page.locator('h1')).toHaveText('Check your order');
  await tabTo('.member-actions .member-join');
  await page.keyboard.press('Enter');
  await expect(page.locator('h1')).toHaveText('Practice payment');
  await tabTo('main form button');
  await page.keyboard.press('Enter');
  await expect(page.locator('h1')).toHaveText('Thank you');
});

test.describe('without JavaScript', () => {
  test.use({ javaScriptEnabled: false });
  test('finding, choosing, changing the number and buying work one page at a time', async ({ page }, info) => {
    await page.goto('/shop');
    await page.locator('#shop-q').fill('front and back');
    await page.locator('.shop-find-words .button').click();
    await page.locator('.product h2 a', { hasText: 'Example Front and Back Shirt' }).click();
    await page.locator('.gallery-previews a', { hasText: 'Back' }).click();
    await expect(page.locator('#picture-back img')).toBeInViewport();
    await size(page, 'M').click();
    await page.locator('.product-buy .buy-button').click();
    const line = page.locator('.cart-lines > li');
    await line.locator('input[type=number]').fill('3');
    await line.getByRole('button', { name: 'Update' }).click();
    await expect(line.locator('input[type=number]')).toHaveValue('3');
    await expect(page.locator('.order-lines [data-price-in="USD"]', { hasText: 'Products' })).toContainText('$75');
    await line.getByRole('button', { name: /^Remove/ }).click();
    await expect(page.locator('main')).toContainText('Your cart is empty.');
    await toCart(page, shirt, 'M');
    await fillAddress(page, `e2e-plain-${info.project.name}@example.invalid`);
    await page.locator('[data-cart-pay]').click();
    await page.getByRole('link', { name: /^Pay \$30/ }).click();
    await page.getByRole('button', { name: /Pretend to pay/ }).click();
    await expect(page.locator('h1')).toHaveText('Thank you');
  });
});

const pages = ['/shop', '/shop?q=shirt', '/shop?type=clothing', '/shop/collection/example-collection', shirt, guide, '/shop/example-sold-out-shirt', '/shop/example-shirt-for-later', shirt + '/design', '/shop/compare?p[]=example-front-and-back-shirt&p[]=example-blue-shirt',
  '/shop/help', '/shop/withdraw', '/shop/recalls', '/cart', orderPage('arrived') + '/return', orderPage('arrived') + '/withdraw', orderPage('arrived') + '/question', returnPage, '/partners', '/wholesale'];
for (const address of pages) {
  test(`axe WCAG A/AA and nothing sideways: ${address.replace(/[0-9a-f-]{36}/g, '…')}`, async ({ page }) => {
    expect((await page.goto(address)).status()).toBe(200);
    await unfold(page);
    expect(await barriers(page)).toEqual([]);
    expect(await sideways(page)).toBeLessThanOrEqual(0);
    // Without its size a picture pushes the page down when it arrives.
    expect(await page.locator('main img:not([width]), main img:not([height])').count()).toBe(0);
    await page.setViewportSize({ width: 320, height: 640 });
    expect(await sideways(page), 'at 320 px').toBeLessThanOrEqual(0);
  });
}

test('a full cart passes axe, also with mistakes and in the dark, and fits a narrow screen', async ({ page }) => {
  await toCart(page, shirt, 'M');
  await toCart(page, guide);
  await page.goto('/cart');
  await page.locator('.cart-lines > li').first().getByRole('button', { name: /^Save for later/ }).click();
  await expect(page.locator('.saved-later')).toBeVisible();
  await toCart(page, '/shop/example-shirt-with-a-long-name-to-see-how-long-names-break', 'M');
  await unfold(page);
  expect(await barriers(page)).toEqual([]);
  await fillAddress(page, 'e2e-mistake@example.invalid');
  await page.locator('[name=downloads]').check();
  await page.locator('#co-code').fill('NOT-A-CODE');
  await page.getByRole('button', { name: 'Use this code' }).click();
  await expect(page.locator('[data-choices-said]')).toContainText('The code NOT-A-CODE is not valid.');
  expect(await barriers(page)).toEqual([]);
  // What only the server notices: the page comes back with everything that was typed.
  await page.locator('#co-email').fill('not an email');
  await page.locator('[data-cart-pay]').evaluate((button) => { button.form.noValidate = true; });
  await page.locator('[data-cart-pay]').click();
  await expect(page.locator('main [role=alert]').first()).toBeVisible();
  await expect(page.locator('#co-street')).toHaveValue('1 Example Street');
  expect(await barriers(page)).toEqual([]);
  await page.evaluate(() => { document.documentElement.dataset.theme = 'dark'; });
  expect(await barriers(page)).toEqual([]);
  await page.setViewportSize({ width: 320, height: 640 });
  expect(await sideways(page)).toBeLessThanOrEqual(0);
});

test('the shop passes axe in the dark', async ({ page }) => {
  await page.addInitScript(() => localStorage.setItem('mirror-theme', 'dark'));
  for (const address of ['/shop', shirt, orderPage('paid'), orderPage('returning'), returnPage, '/shop/help']) {
    await page.goto(address);
    expect(await barriers(page), address).toEqual([]);
  }
});

test('"Essential only" is kept, and nothing of the statistics is loaded', async ({ page }) => {
  // The question is only asked once statistics are set up, which they are not. Its real words and buttons are taken from the
  // template and put into the page here; the script that answers them is the site's own.
  const layout = fs.readFileSync(path.join(__dirname, '../../resources/views/layouts/public.blade.php'), 'utf8');
  const question = layout.slice(layout.indexOf('<div class="consent" data-consent'), layout.indexOf('@endif', layout.indexOf('id="consent-config"')))
    .replace(/\{\{.*?\}\}/g, '/cookies').replace(/\{!!.*?!!\}/, '{"ga4":"G-EXAMPLE1"}');
  expect(question).toContain('Essential only');
  await page.route((url) => url.pathname === '/shop' || url.pathname === shirt, async (route) => {
    const answer = await route.fetch();
    await route.fulfill({ response: answer, body: (await answer.text()).replace('</body>', question + '</body>') });
  });
  await page.goto('/shop');
  const box = page.locator('[data-consent]');
  await expect(box).toBeVisible();
  expect(await barriers(page)).toEqual([]);
  await box.getByRole('button', { name: 'Essential only' }).click();
  await expect(box).toBeHidden();
  await page.goto(shirt);
  await expect(page.locator('h1')).toBeVisible();
  await expect(box).toBeHidden();
  expect(await page.evaluate(() => [localStorage.getItem('mirror-consent-v1'), document.querySelectorAll('script[src*="google"]').length, /_ga/.test(document.cookie)])).toEqual(['reject', 0, false]);
  await size(page, 'M').click();
  await page.locator('.product-buy .buy-button').click();
  await expect(page.getByRole('dialog', { name: 'Your cart' })).toContainText('is in your cart');
});

test.describe('the office', () => {
  test.use({ storageState: OFFICE });
  const office = ['today', '', 'orders', 'payments', 'returns', 'tickets', 'customers', 'reviews', 'questions', 'stock', 'purchases', 'suppliers', 'supplier-orders', 'production', 'checkout', 'delivery', 'discounts', 'content', 'books', 'figures', 'search', 'rules', 'returns/rules', 'countries', 'recalls', 'products/gaps', 'create'];
  for (const part of office) {
    test(`axe WCAG A/AA: /admin/shop/${part}`, async ({ page }) => {
      expect((await page.goto('/admin/shop' + (part && '/' + part))).status()).toBe(200);
      await expect(page).toHaveURL(new RegExp('/admin/shop' + (part && '/' + part) + '$'));
      await unfold(page);
      expect(await barriers(page)).toEqual([]);
      expect(await sideways(page)).toBeLessThanOrEqual(0);
    });
  }
  for (const [list, link] of [['', /\/admin\/shop\/\d+\/edit$/], ['stock', /\/admin\/shop\/\d+\/stock$/], ['orders', /\/admin\/shop\/orders\/\d+$/], ['returns', /\/admin\/shop\/returns\/\d+$/]]) {
    test(`axe WCAG A/AA: the first page behind /admin/shop/${list}`, async ({ page }) => {
      await page.goto('/admin/shop' + (list && '/' + list));
      const hrefs = await page.locator('main a').evaluateAll((all) => all.map((a) => a.href));
      const first = hrefs.find((href) => link.test(href));
      expect(first, 'a link in the list').toBeTruthy();
      await page.goto(first);
      await unfold(page);
      expect(await barriers(page)).toEqual([]);
      expect(await sideways(page)).toBeLessThanOrEqual(0);
    });
  }
});
