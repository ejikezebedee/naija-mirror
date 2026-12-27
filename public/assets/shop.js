/*
 * The pages of the shop (resources/views/partials/shop-head.blade.php). Everything here only makes shopping quicker: without
 * this script every link and button still works, one page at a time.
 */
var NM = (function () {
  var html = function (text) { return new DOMParser().parseFromString(text, 'text/html').body; };
  var ask = function (url, options) {
    options = options || {};
    options.credentials = 'same-origin';
    options.headers = { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json, text/html' };
    return fetch(url, options);
  };
  return {
    able: !!(window.fetch && window.DOMParser && window.HTMLDialogElement),
    ask: ask,
    /** Puts a piece of a page from our own server into a place, and tells the other scripts about it. */
    fill: function (place, text) {
      place.replaceChildren.apply(place, Array.prototype.slice.call(document.importNode(html(text), true).childNodes));
      place.dispatchEvent(new CustomEvent('nm-inserted', { bubbles: true }));
      NM.priced(place);
      document.dispatchEvent(new CustomEvent('nm-translate', { detail: [place] }));
    },
    /** Only the prices in the buyer's currency. The page's own choice wins, then the one kept in this browser. */
    priced: function (place) {
      var chosen = document.querySelector('[data-currency]:checked');
      var code = chosen && chosen.value;
      try { code = code || localStorage.getItem('nm-currency'); } catch (e) { /* the first currency */ }
      place.querySelectorAll('.product-price').forEach(function (price) {
        var all = Array.prototype.slice.call(price.querySelectorAll('[data-price-in]'));
        var mine = all.filter(function (one) { return one.getAttribute('data-price-in') === code; })[0] || all[0];
        all.forEach(function (one) { one.hidden = one !== mine; });
      });
    },
    say: function (place, words) {
      place.textContent = words;
      document.dispatchEvent(new CustomEvent('nm-translate', { detail: [place] }));
    },
    dialog: function (name, title) {
      var box = document.createElement('dialog');
      box.className = 'shop-dialog ' + name;
      box.setAttribute('aria-label', title);
      var close = document.createElement('button');
      close.type = 'button';
      close.className = 'shop-close';
      close.textContent = 'Close';
      close.addEventListener('click', function () { box.close(); });
      var place = document.createElement('div');
      place.className = 'shop-dialog-in';
      box.append(place, close);
      box.addEventListener('click', function (event) { if (event.target === box) box.close(); });
      // Inside the page, so its language and colours count here too.
      document.getElementById('main').append(box);
      return { box: box, place: place, open: function () { if (!box.open) box.showModal(); } };
    }
  };
})();

/* The quick look at a product, and the cart that slides in after something was added. */
(function () {
  if (!NM.able || !document.querySelector('[data-quick], [data-drawer], [data-add]')) return;
  var link = document.querySelector('[data-drawer]');
  var drawer, look, asked = 0;

  function wait(place) {
    var line = document.createElement('p');
    line.className = 'shop-wait';
    line.setAttribute('role', 'status');
    place.replaceChildren(line);
    NM.say(line, 'One moment …');
  }
  function text(answer) {
    if (!answer.ok) throw new Error(answer.status);
    return answer.text();
  }
  function count(place) {
    var page = place.querySelector('[data-count]');
    if (!page) return;
    try {
      localStorage.setItem('nm-cart-count', JSON.stringify({ n: Number(page.getAttribute('data-count')), until: Date.now() + Number(page.getAttribute('data-minutes')) * 60000 }));
    } catch (e) { /* not remembered */ }
    document.dispatchEvent(new Event('nm-cart-count'));
  }
  function show(words) {
    drawer = drawer || NM.dialog('shop-drawer', 'Your cart');
    if (look) look.box.close();
    drawer.open();
    NM.fill(drawer.place, words);
    count(drawer.place);
    var title = drawer.place.querySelector('h2');
    if (title) title.focus({ preventScroll: true });
  }
  function open(url) {
    drawer = drawer || NM.dialog('shop-drawer', 'Your cart');
    wait(drawer.place);
    drawer.open();
    NM.ask(url).then(text).then(show).catch(function () { location.href = link.href; });
  }

  document.addEventListener('click', function (event) {
    if (event.ctrlKey || event.metaKey || event.shiftKey || event.button) return;
    var cart = event.target.closest('[data-drawer]');
    var quick = event.target.closest('[data-quick]');
    if (cart) {
      event.preventDefault();
      open(cart.getAttribute('data-drawer'));
    } else if (quick) {
      event.preventDefault();
      var mine = ++asked;
      look = look || NM.dialog('shop-look', 'Quick look');
      wait(look.place);
      look.open();
      NM.ask(quick.getAttribute('data-quick')).then(text).then(function (words) {
        if (mine !== asked || !look.box.open) return;
        NM.fill(look.place, words);
        look.place.querySelector('h2').focus({ preventScroll: true });
      }).catch(function () { location.href = quick.href; });
    }
  });

  function problem(form, words) {
    var line = form.querySelector('[data-problem]');
    if (!line) {
      line = document.createElement('p');
      line.setAttribute('data-problem', '');
      line.setAttribute('role', 'alert');
      line.className = 'shop-problem';
      form.append(line);
    }
    NM.say(line, words);
  }
  document.addEventListener('submit', function (event) {
    var form = event.target;
    var button = event.submitter;
    if (form.hasAttribute('data-take-out')) {
      event.preventDefault();
      var out = new FormData(form);
      out.append(button.name, button.value);
      button.disabled = true;
      NM.ask(form.action, { method: 'POST', body: out }).then(text).then(function () { return NM.ask(link.getAttribute('data-drawer')); }).then(text).then(show)
        .catch(function () { location.href = link.href; });
      return;
    }
    // "Save for later" goes its usual way.
    if (!form.hasAttribute('data-add') || (button && button.name) || form.hasAttribute('data-busy')) return;
    event.preventDefault();
    var data = new FormData(form);
    data.append('drawer', '1');
    form.setAttribute('data-busy', '');
    if (button) button.setAttribute('aria-busy', 'true');
    var done = function () {
      form.removeAttribute('data-busy');
      if (button) button.removeAttribute('aria-busy');
    };
    var old = form.querySelector('[data-problem]');
    if (old) old.remove();
    NM.ask(form.action, { method: 'POST', body: data }).then(function (answer) {
      if (answer.status === 422) return answer.json().then(function (said) { problem(form, said.message); });
      // Refused before anything was added, for example by an old page: the usual way says what is wrong.
      if (!answer.ok && !answer.redirected) return form.submit();
      return text(answer).then(show);
    }).then(done).catch(function () {
      // It may be in the cart already, so it is not sent again: the cart itself shows how it stands.
      location.href = link ? link.href : '/cart';
    });
  });
})();

/* The search of the shop: products while somebody types, and their own last searches, which stay in this browser. */
(function () {
  var field = document.querySelector('input[data-suggest]');
  if (!NM.able || !field) return;
  var KEY = 'nm-shop-searches', form = field.form, box = document.createElement('div'), list = document.createElement('div'), tools = document.createElement('p');
  var timer, asked = 0, now = -1;
  box.className = 'shop-suggest';
  box.id = 'shop-suggest';
  box.hidden = true;
  tools.className = 'suggest-tools';
  box.append(list, tools);
  field.closest('.shop-find-words').append(box);
  field.setAttribute('role', 'combobox');
  field.setAttribute('aria-autocomplete', 'list');
  field.setAttribute('aria-expanded', 'false');
  field.setAttribute('autocomplete', 'off');

  function mine() {
    try { return JSON.parse(localStorage.getItem(KEY)) || { list: [] }; } catch (e) { return { off: true, list: [] }; }
  }
  function keep(what) {
    try { localStorage.setItem(KEY, JSON.stringify(what)); } catch (e) { /* not remembered */ }
  }
  function options() { return Array.prototype.slice.call(box.querySelectorAll('[role=option]')); }
  function show(open) {
    box.hidden = !open;
    field.setAttribute('aria-expanded', open ? 'true' : 'false');
    mark(-1);
  }
  function mark(place) {
    var all = options();
    now = all.length && place >= 0 ? place % all.length : -1;
    all.forEach(function (one, at) { one.id = 'shop-suggest-' + at; one.setAttribute('aria-selected', at === now ? 'true' : 'false'); });
    if (now < 0) field.removeAttribute('aria-activedescendant');
    else { field.setAttribute('aria-activedescendant', all[now].id); all[now].scrollIntoView({ block: 'nearest' }); }
  }
  function button(words, action) {
    var one = document.createElement('button');
    one.type = 'button';
    one.textContent = words;
    one.addEventListener('click', function () { action(); ask(); field.focus(); });
    return one;
  }
  function recent() {
    var kept = mine(), place = list.querySelector('[role=listbox]');
    tools.replaceChildren();
    if (field.value.trim() !== '' || !place) return;
    kept.list.slice().reverse().forEach(function (words) {
      var line = document.createElement('li'), link = document.createElement('a');
      line.setAttribute('role', 'presentation');
      line.className = 'suggest-words suggest-mine';
      link.setAttribute('role', 'option');
      link.setAttribute('aria-selected', 'false');
      link.setAttribute('translate', 'no');
      link.tabIndex = -1;
      link.href = form.action + '?q=' + encodeURIComponent(words);
      link.textContent = words;
      line.append(link);
      place.prepend(line);
    });
    if (kept.list.length) tools.append(button('Clear my searches', function () { keep({ list: [] }); }), button('Do not remember my searches', function () { keep({ off: true, list: [] }); }));
    else if (kept.off) tools.append(button('Remember my searches in this browser', function () { keep({ list: [] }); }));
    document.dispatchEvent(new CustomEvent('nm-translate', { detail: [tools] }));
  }
  function ask() {
    var mineNow = ++asked, words = field.value.trim();
    NM.ask(field.getAttribute('data-suggest') + '?q=' + encodeURIComponent(words)).then(function (answer) {
      if (!answer.ok) throw new Error(answer.status);
      return answer.text();
    }).then(function (text) {
      if (mineNow !== asked) return;
      NM.fill(list, text);
      list.querySelector('[role=listbox]').id = 'shop-suggest-list';
      field.setAttribute('aria-controls', 'shop-suggest-list');
      recent();
      show(document.activeElement === field && (options().length > 0 || tools.childNodes.length > 0 || words !== ''));
    }).catch(function () { show(false); });
  }
  field.addEventListener('focus', function () { if (box.hidden) ask(); });
  field.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(ask, 180); });
  field.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && !box.hidden) { event.preventDefault(); show(false); }
    else if ((event.key === 'ArrowDown' || event.key === 'ArrowUp') && !box.hidden) {
      event.preventDefault();
      mark(event.key === 'ArrowDown' ? now + 1 : (now <= 0 ? options().length : now) - 1);
    } else if (event.key === 'Enter' && now >= 0 && !box.hidden) {
      event.preventDefault();
      options()[now].click();
    }
  });
  document.addEventListener('pointerdown', function (event) { if (!form.contains(event.target)) show(false); });
  form.addEventListener('focusout', function (event) { if (event.relatedTarget && !field.closest('.shop-find-words').contains(event.relatedTarget)) show(false); });
  form.addEventListener('submit', function () {
    var words = field.value.trim().slice(0, 100), kept = mine();
    if (words === '' || kept.off) return;
    keep({ list: kept.list.filter(function (one) { return one !== words; }).concat(words).slice(-5) });
  });
})();

/* At the end of a product's page: what this browser looked at. It comes on its own, because the page is the same for everybody. */
(function () {
  var place = document.querySelector('[data-seen]');
  if (!NM.able || !place) return;
  var load = function () {
    NM.ask(place.getAttribute('data-seen')).then(function (answer) { return answer.ok ? answer.text() : ''; }).then(function (text) { NM.fill(place, text); }).catch(function () { /* the page is complete without it */ });
  };
  if (!window.IntersectionObserver) return load();
  var watch = new IntersectionObserver(function (seen) {
    if (!seen.some(function (one) { return one.isIntersecting; })) return;
    watch.disconnect();
    load();
  }, { rootMargin: '600px' });
  watch.observe(place);
})();
