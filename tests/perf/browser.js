// What the measuring scripts share: Playwright from tests/e2e/node_modules (or from NODE_PATH), and a cart with something in it.
const path = require('path');
const fs = require('fs');
const own = path.join(__dirname, '..', 'e2e', 'node_modules', 'playwright');
const { chromium } = require(fs.existsSync(own) ? own : 'playwright');

/** Puts the first size of a product into the cart without opening a page, so the browser's own cache stays empty. */
async function fillCart(context, base, product) {
  const html = await (await context.request.get(base + product)).text();
  const form = html.slice(html.indexOf('class="buy-form"'));
  const value = (pattern) => (form.match(pattern) || [])[1];
  const answer = await context.request.post(base + '/cart', { form: { _token: value(/name="_token" value="([^"]+)"/), product: value(/name="product" value="(\d+)"/), option: value(/name="option" value="([^"]+)"/), quantity: '1' } });
  if (!answer.ok() || !(await answer.text()).includes('cart-lines')) throw new Error('The cart is empty: ' + answer.status());
}

module.exports = { chromium, fillCart };
