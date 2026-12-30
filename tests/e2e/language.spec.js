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
  await expect(page.locator('#mirror-languages [data-original]')).toBeVisible();
  await page.locator('#reader-email').fill('reader@example.org');
  await openMenu(page);
  await page.locator('#mirror-languages [data-original]').click();
  await expect(page.locator('#reader-email')).toHaveValue('reader@example.org');
  await expect(page.locator('.reader-panel h1')).toHaveText('Sign in or join free');
  await page.reload();
  await expect(page.locator('#edition-language')).toHaveValue('en');
  await openMenu(page);
  await expect(page.locator('#edition-language option[value="ar"]')).toHaveAttribute('lang','ar');
  await expect(page.locator('#edition-language option[value="ns"]')).toHaveCount(0); // out since 30 December 2026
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
  await page.locator('#mirror-languages [data-original]').click();
  await expect(page.locator('.reader-panel h1')).toContainText('slips 0.25%');
});

test('a translated page covers nothing in the top line and does not run off the screen', async ({page}) => {
  await page.route('**/edition/text', r=>r.fulfill({json:{translations:r.request().postDataJSON().texts}}));
  for (const lang of ['de','ar']) {
    await page.unroute('**/edition/language');
    await page.route('**/edition/language', r=>r.fulfill({json:{language:lang}}));
    await page.goto('/reader');
    await expect(page.locator('html')).toHaveAttribute('lang',lang);
    await expect(page.locator('#mirror-languages [data-original]')).toBeVisible();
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

test('names of products stay as they are, on the page, in hidden labels and in the title', async ({page}) => {
  const asked=[];
  await page.route('**/edition/language', r=>r.fulfill({json:{language:'fr'}}));
  await page.route('**/edition/text', r=>{const {texts}=r.request().postDataJSON();asked.push(...texts);return r.fulfill({json:{translations:texts.map(()=>'MACHINE')}})});
  await page.goto('/cart');
  await page.evaluate(()=>{
    document.querySelector('main').insertAdjacentHTML('beforeend','<h3><a href="/shop/x" translate="no">Example After Dark</a></h3><img id="own" alt="Example After Dark, front"><img id="other" alt="A red door"><p id="words">A shirt for the evening</p>');
    document.title='Example After Dark | Shop';
    document.querySelector('title').setAttribute('translate','no');
  });
  await openMenu(page);
  await page.selectOption('#edition-language','es');
  await expect(page.locator('#words')).toHaveText('MACHINE');
  await expect(page.locator('#other')).toHaveAttribute('alt','MACHINE');
  await expect(page.locator('main h3 a').last()).toHaveText('Example After Dark');
  await expect(page.locator('#own')).toHaveAttribute('alt','Example After Dark, front');
  expect(await page.title()).toBe('Example After Dark | Shop');
  expect(asked.filter(t=>t.includes('Example After Dark'))).toEqual([]);
});

/** Everything that jumped while nobody touched the page. */
const watchJumps = page => page.addInitScript(() => {
  window.jumps = [];
  new PerformanceObserver(list => { for (const e of list.getEntries()) if (!e.hadRecentInput) window.jumps.push([e.startTime,e.value,e.sources.map(s=>s.node?.className||s.node?.nodeName).join()]); }).observe({type:'layout-shift',buffered:true});
});

test('the note about the translation pushes nothing down', async ({page}) => {
  await watchJumps(page);
  // The answer comes when the page stands already, as on a slow phone, and the words keep their length: only the note itself can move the page.
  let answer;
  await page.route('**/edition/language', async r=>{ await new Promise(now=>{ answer=now; }); return r.fulfill({json:{language:'fr'}}); });
  await page.route('**/edition/text', r=>r.fulfill({json:{translations:r.request().postDataJSON().texts}}));
  for (const address of ['/','/privacy']) {
    await page.goto(address);
    const top=()=>page.evaluate(()=>[document.querySelector('.site-header').offsetHeight,Math.round(document.querySelector('#main').getBoundingClientRect().top)]);
    await expect(page.locator('html')).toHaveAttribute('lang','en');
    await expect.poll(()=>typeof answer).toBe('function');
    const before=await top();
    answer();
    answer=null;
    await expect(page.locator('#mirror-languages [role=status]')).toContainText('Traduction automatique imparfaite');
    await expect(page.locator('#mirror-languages [role=status]')).not.toContainText('…');
    // The words in the menu have their own French, which may be longer: the note must not add to that.
    expect((await top())[0]-before[0],address).toBeLessThanOrEqual(2);
    const jumps=await page.evaluate(()=>window.jumps);
    expect(jumps.reduce((sum,[,value])=>sum+value,0),address+' '+JSON.stringify(jumps)).toBeLessThan(0.03);
  }
});

test('the note stands at the foot of the screen, in nobody\'s way, and can be closed', async ({page}) => {
  await page.route('**/edition/language', r=>r.fulfill({json:{language:'de'}}));
  await page.route('**/edition/text', r=>r.fulfill({json:{translations:r.request().postDataJSON().texts}}));
  // The question about cookies, which is only asked where statistics are switched on.
  await page.route('**/privacy', async r=>{
    const answer=await r.fetch();
    await r.fulfill({response:answer,body:(await answer.text()).replace('</body>','<div class="consent" data-example><h2>Your choices</h2><p>Example words.</p><div class="consent-actions"><button type="button">Essential only</button></div></div></body>')});
  });
  await page.goto('/privacy');
  const note=page.locator('.language-note');
  await expect(note).toBeVisible();
  await expect(note.locator('[role=status]')).toContainText('Automatische Übersetzung kann Fehler enthalten.');
  const box=selector=>page.locator(selector).evaluate(e=>{const b=e.getBoundingClientRect();return {top:b.top,bottom:b.bottom,left:b.left,right:b.right}});
  await expect.poll(async()=>(await box('.consent')).top-(await box('.language-note')).bottom).toBeGreaterThanOrEqual(0);
  expect((await box('.language-note')).top).toBeGreaterThan(0);
  // Answered: the note goes down to the edge.
  await page.locator('.consent').evaluate(e=>{e.hidden=true});
  const height=page.viewportSize().height;
  await expect.poll(async()=>Math.round((await box('.language-note')).bottom)).toBe(height);
  // The last line of the page can still be read above it.
  await page.evaluate(()=>scrollTo(0,document.documentElement.scrollHeight));
  await expect.poll(async()=>(await box('.footer small')).bottom-(await box('.language-note')).top).toBeLessThanOrEqual(0);
  // The cart that slides in lies above it, down to its last button.
  const above=await page.evaluate(()=>{
    const cart=document.createElement('dialog');
    cart.className='shop-drawer';
    document.body.append(cart);
    cart.showModal();
    const b=document.querySelector('.language-note').getBoundingClientRect();
    const top=document.elementFromPoint(b.left+b.width/2,b.top+b.height/2);
    cart.remove();
    return top===cart;
  });
  expect(above).toBe(true);
  // Closing it keeps the translation; the way back stays in the language box.
  await note.getByRole('button',{name:'Close'}).focus();
  await page.keyboard.press('Enter');
  await expect(note).toBeHidden();
  // The button is gone, and the keyboard is not thrown back to the top of the page.
  const onPage=()=>page.evaluate(()=>document.activeElement!==document.body && document.activeElement.checkVisibility());
  expect(await onPage()).toBe(true);
  await expect(page.locator('html')).toHaveAttribute('lang','de');
  await openMenu(page);
  await page.selectOption('#edition-language','fr');
  await expect(note).toBeVisible();
  await note.getByRole('button',{name:'Original · English'}).focus();
  await page.keyboard.press('Enter');
  await expect(note).toBeHidden();
  expect(await onPage()).toBe(true);
  await expect(page.locator('html')).toHaveAttribute('lang','en');
});
