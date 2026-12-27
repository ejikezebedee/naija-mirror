/*
 * Click-to-load YouTube videos (App\Support\YouTube renders the placeholder). Nothing is requested from
 * YouTube or Google until the reader presses Play; the player then loads from youtube-nocookie.com
 * (privacy-enhanced mode). Without JavaScript the placeholder stays a plain "Watch on YouTube" link.
 */
(function () {
  document.querySelectorAll('[data-youtube]').forEach(function (box) {
    var id = box.getAttribute('data-youtube');
    var button = box.querySelector('[data-youtube-play]');
    if (!button || !/^[A-Za-z0-9_-]{11}$/.test(id || '')) return;
    button.hidden = false;
    box.classList.add('is-ready');
    button.addEventListener('click', function () {
      var frame = document.createElement('iframe');
      frame.src = 'https://www.youtube-nocookie.com/embed/' + id + '?autoplay=1&rel=0';
      frame.title = box.getAttribute('data-title') || 'Video';
      frame.allow = 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share';
      frame.allowFullscreen = true;
      frame.referrerPolicy = 'strict-origin-when-cross-origin';
      frame.loading = 'eager';
      box.classList.add('is-playing');
      box.replaceChildren(frame);
      frame.focus();
    });
  });
})();

/*
 * Click-to-load TikTok videos (App\Support\TikTok renders the placeholder). Nothing is requested from TikTok until
 * the reader presses Play; TikTok's official player (www.tiktok.com/player/v1/<id>) is then inserted, sized 9:16.
 * Without JavaScript the placeholder stays a plain "Watch on TikTok" link.
 */
(function () {
  document.querySelectorAll('[data-tiktok]').forEach(function (box) {
    var id = box.getAttribute('data-tiktok');
    var button = box.querySelector('[data-tiktok-play]');
    if (!button || !/^[0-9]{10,25}$/.test(id || '')) return;
    button.hidden = false;
    box.classList.add('is-ready');
    button.addEventListener('click', function () {
      var frame = document.createElement('iframe');
      frame.src = 'https://www.tiktok.com/player/v1/' + id + '?autoplay=1&rel=0';
      frame.title = box.getAttribute('data-title') || 'Video';
      frame.allow = 'autoplay; encrypted-media; fullscreen; picture-in-picture';
      frame.allowFullscreen = true;
      frame.referrerPolicy = 'strict-origin-when-cross-origin';
      frame.loading = 'eager';
      box.classList.add('is-playing');
      box.replaceChildren(frame);
      frame.focus();
    });
  });
})();

/*
 * Consent manager. Optional third-party scripts (currently only a GA4 tag, and only when the
 * owner has configured a measurement ID) load after the visitor explicitly accepts. The choice
 * is stored in localStorage; rejecting loads nothing. Choices can be made in the banner or on the
 * Cookie settings page, and withdrawing removes Google Analytics cookies and reloads the page so
 * the tag stops. No fingerprinting, no consent walls.
 */
(function () {
  var configEl = document.getElementById('consent-config');
  if (!configEl) return;

  var config = {};
  try { config = JSON.parse(configEl.textContent || '{}'); } catch (e) { return; }
  var key = 'mirror-consent-v1';
  var banner = document.querySelector('[data-consent]');
  var state = document.getElementById('consent-state');

  function stored() {
    try { return localStorage.getItem(key); } catch (e) { return null; }
  }

  function showState() {
    if (!state) return;
    var choice = stored();
    state.textContent = choice === 'accept' ? 'Your current choice: analytics allowed.'
      : choice === 'reject' ? 'Your current choice: essential only. No analytics is loaded.'
      : 'You have not made a choice yet. No analytics is loaded until you allow it.';
  }

  function loadAnalytics() {
    if (!config.ga4 || !/^G-[A-Z0-9]+$/.test(config.ga4) || window.__mirrorGa4) return;
    window.__mirrorGa4 = true;
    // Note: loading this tag requires adding https://www.googletagmanager.com to script-src and
    // https://*.google-analytics.com to connect-src in the CSP. Owner approval required first.
    var s = document.createElement('script');
    s.async = true;
    s.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(config.ga4);
    document.head.appendChild(s);
    window.dataLayer = window.dataLayer || [];
    window.gtag = function () { window.dataLayer.push(arguments); };
    window.gtag('js', new Date());
    window.gtag('config', config.ga4, { anonymize_ip: true });
  }

  function removeAnalyticsCookies() {
    var host = location.hostname;
    var domains = ['', host, '.' + host, '.' + host.split('.').slice(-2).join('.')];
    document.cookie.split(';').forEach(function (part) {
      var name = part.split('=')[0].trim();
      if (!/^_(ga|gid|gat)(_|$)/.test(name)) return;
      domains.forEach(function (domain) {
        document.cookie = name + '=; Max-Age=0; path=/' + (domain ? '; domain=' + domain : '');
      });
    });
  }

  function decide(choice) {
    var previous = stored();
    try { localStorage.setItem(key, choice); } catch (e) { /* ignore */ }
    if (banner) banner.hidden = true;
    showState();
    if (choice === 'accept') {
      loadAnalytics();
    } else if (previous === 'accept' || window.__mirrorGa4) {
      // Withdrawal: delete what we can reach and reload so the already-running tag stops.
      removeAnalyticsCookies();
      location.reload();
    }
  }

  document.querySelectorAll('[data-consent-choice]').forEach(function (button) {
    button.addEventListener('click', function () { decide(button.getAttribute('data-consent-choice')); });
  });

  var choice = stored();
  showState();
  if (choice === 'accept') loadAnalytics();
  else if (choice !== 'reject' && banner && !state) banner.hidden = false;
})();

/* Move keyboard and screen-reader focus to the contact form's outcome after a submission. */
(function () {
  var target = document.getElementById('contact-errors') || document.getElementById('contact-result');
  if (target) target.focus();
})();

/* Article sharing: the device's own share sheet where available, and "copy (short) link". Both buttons are
   hidden in the page and only shown here, so readers without JavaScript never see a button that does nothing. */
(function () {
  document.querySelectorAll('[data-share]').forEach(function (button) {
    if (!navigator.share) return;
    button.hidden = false;
    button.addEventListener('click', function () {
      var title = button.getAttribute('data-share-title');
      var text = button.getAttribute('data-share-text');
      navigator.share({ title: title, text: title + (text ? '\n\n' + text : ''), url: button.getAttribute('data-share-url') }).catch(function () { /* dismissed */ });
    });
  });
  document.querySelectorAll('[data-copy-link]').forEach(function (button) {
    if (!navigator.clipboard || !navigator.clipboard.writeText) return;
    button.hidden = false;
    button.addEventListener('click', function () {
      var status = button.parentNode.querySelector('.share-status');
      var url = button.getAttribute('data-copy-link');
      var done = function (ok) { if (status) status.textContent = ok ? button.getAttribute('data-copied') || 'Link copied.' : 'Copy failed: ' + url; };
      navigator.clipboard.writeText(url).then(function () { done(true); }, function () { done(false); });
    });
  });
})();

/*
 * Reader analytics (first-party, see App\Services\Analytics\Tracker). Sends small anonymous notes to this
 * site only: the page seen, where the visit came from, clicks on links and share buttons, podcast plays and
 * whether a story was read to the end. No cookies, nothing stored on the device, no third parties.
 * Staff who are signed in are not counted (the page then has no nm-analytics tag).
 */
(function () {
  var tag = document.querySelector('meta[name="nm-analytics"]');
  if (!tag || !window.JSON) return;
  var endpoint = tag.getAttribute('content') || '/hit';
  var page = location.pathname;

  function send(data) {
    data.p = page;
    var body = JSON.stringify(data);
    try {
      if (navigator.sendBeacon && navigator.sendBeacon(endpoint, new Blob([body], { type: 'application/json' }))) return;
    } catch (e) { /* fall back to fetch */ }
    if (window.fetch) {
      fetch(endpoint, { method: 'POST', body: body, headers: { 'Content-Type': 'application/json' }, keepalive: true, credentials: 'omit' }).catch(function () {});
    }
  }

  var utm = (location.search.match(/[?&]utm_source=([^&#]{1,40})/) || [])[1];
  send({ t: 'view', r: document.referrer || '', u: utm ? decodeURIComponent(utm.replace(/\+/g, ' ')) : '' });

  function area(el) {
    var marked = el.closest('[data-area]');
    if (marked) return marked.getAttribute('data-area');
    if (el.closest('header, .site-header, nav')) return 'Menu';
    if (el.closest('footer')) return 'Footer';
    if (el.closest('[data-article-body]')) return 'Link in story text';
    return 'Page';
  }

  document.addEventListener('click', function (event) {
    var link = event.target.closest && event.target.closest('a[href], [data-share], [data-copy-link]');
    if (!link) return;
    var network = link.getAttribute('data-share-network') || (link.hasAttribute('data-share') ? 'native' : link.hasAttribute('data-copy-link') ? 'copy' : '');
    if (network) { send({ t: 'share', l: network }); return; }
    var href = link.href || '';
    if (!/^https?:/i.test(href)) return;
    if (link.host === location.host) send({ t: 'link', l: area(link), h: link.pathname });
    else send({ t: 'outbound', h: href });
  }, true);

  document.addEventListener('play', function (event) {
    if (event.target && event.target.tagName === 'AUDIO') send({ t: 'play' });
  }, true);

  document.querySelectorAll('form[action$="/newsletter"]').forEach(function (form) {
    form.addEventListener('submit', function () { send({ t: 'signup' }); });
  });

  // Advert impressions: counted once per advert per page when at least half of it has been on screen for a second.
  if (window.IntersectionObserver) {
    document.querySelectorAll('[data-ad]').forEach(function (box) {
      var timer = null;
      var done = false;
      var watch = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
          if (done) return;
          if (entry.intersectionRatio >= 0.5) {
            timer = timer || setTimeout(function () {
              done = true;
              watch.disconnect();
              send({ t: 'ad', c: box.getAttribute('data-ad'), s: box.getAttribute('data-ad-slot'), k: box.getAttribute('data-ad-token') });
            }, 1000);
          } else if (timer) { clearTimeout(timer); timer = null; }
        });
      }, { threshold: [0, 0.5] });
      watch.observe(box);
    });
  }

  // Read to the end: the end of the story text came into view after at least 15 seconds on the page.
  var body = document.querySelector('[data-article-body]');
  if (body && window.IntersectionObserver) {
    var end = document.createElement('span');
    end.setAttribute('aria-hidden', 'true');
    body.appendChild(end);
    var started = Date.now();
    var sent = false;
    var observer = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting || sent) return;
        var wait = 15000 - (Date.now() - started);
        var fire = function () { if (!sent) { sent = true; observer.disconnect(); send({ t: 'read' }); } };
        if (wait <= 0) fire(); else setTimeout(function () {
          var box = end.getBoundingClientRect();
          if (box.top < window.innerHeight) fire();
        }, wait);
      });
    });
    observer.observe(end);
  }
})();

/*
 * No connection: registers /sw.js, whose only job is to show a "could not load this page" page (public/offline.html)
 * instead of the browser's error screen. It keeps no stories. Public pages only (the same list as PRIVATE in sw.js), and
 * after the page has loaded, so registering never delays it. Browsers without service workers skip it.
 */
(function () {
  if (!('serviceWorker' in navigator)) return;
  if (/^\/(admin|advertiser|login|logout|confirm-password|invitations|reader|membership|newsletter|preview|complaints|cart|studio|partners|wholesale|storytellers\/tell-us-your-story|shop\/(?:order|pay|paid|practice|download|file|reminder|withdraw|ticket|back-in-stock|[a-z0-9-]+\/design))(\/|$)/i.test(location.pathname)) return;
  var register = function () { navigator.serviceWorker.register('/sw.js').catch(function () { /* storage off or no connection */ }); };
  if (document.readyState === 'complete') register();
  else window.addEventListener('load', register);
})();

/* The phone header: Menu opens the rest of the header, Search opens it with the cursor in the search box. */
(function () {
  var button = document.querySelector('[data-site-menu]');
  var header = document.getElementById('site-header');
  if (!button || !header) return;
  header.setAttribute('data-ready', ''); // theme-init.js hides nothing without this
  function set(open) {
    header.classList.toggle('is-open', open);
    button.setAttribute('aria-expanded', open ? 'true' : 'false');
  }
  button.addEventListener('click', function () { set(!header.classList.contains('is-open')); });
  document.querySelector('[data-site-search]').addEventListener('click', function (event) {
    if (event.ctrlKey || event.metaKey || event.shiftKey) return;
    event.preventDefault();
    set(true);
    document.getElementById('site-search').focus();
  });
  document.addEventListener('keydown', function (event) {
    if (event.key !== 'Escape' || !header.classList.contains('is-open') || header.querySelector('.room-menu[open]')) return;
    set(false);
    button.focus();
  });
})();

/*
 * The Watch and Shop menus (partials/rooms-nav) are native <details>: they open and close without this script. It closes
 * an open menu on Escape (focus returns to its button) and when the reader clicks or tabs outside it.
 */
(function () {
  var menus = document.querySelectorAll('.room-menu');
  function closeExcept(target) {
    menus.forEach(function (menu) { if (!menu.contains(target)) menu.open = false; });
  }
  document.addEventListener('click', function (event) { closeExcept(event.target); });
  document.addEventListener('focusin', function (event) { closeExcept(event.target); });
  document.addEventListener('keydown', function (event) {
    if (event.key !== 'Escape') return;
    menus.forEach(function (menu) {
      if (!menu.open) return;
      menu.open = false;
      menu.querySelector('summary').focus();
    });
  });
})();

/* The gift page (membership/gift) shows the total while the addresses are typed; the server works out the real one. */
(function () {
  var form = document.querySelector('[data-gift-form]');
  if (!form) return;
  var out = form.querySelector('[data-gift-total]');
  function show() {
    var plan = form.querySelector('[name=plan]:checked');
    var seen = {};
    form.elements.friends.value.split(/[\s,;]+/).forEach(function (a) { if (a.indexOf('@') > 0) seen[a.toLowerCase()] = 1; });
    var count = Object.keys(seen).length;
    out.hidden = !plan || !count;
    if (out.hidden) return;
    var prices = JSON.parse(plan.dataset.prices);
    var chosen = form.querySelector('[name=currency]:checked');
    var code = chosen ? chosen.value : Object.keys(prices)[0];
    function total(c) {
      var amount = prices[c].minor * count / 100;
      return prices[c].sign + amount.toLocaleString('en', { minimumFractionDigits: amount % 1 ? 2 : 0, maximumFractionDigits: 2 });
    }
    var charge = prices[code].charge;
    out.textContent = 'Total for ' + count + (count === 1 ? ' friend: ' : ' friends: ') +
      (charge === code ? total(code) : 'about ' + total(code) + (prices[charge] ? ', charged as ' + total(charge) : ''));
  }
  form.addEventListener('input', show);
  show();
})();

/* The shop remembers the buyer's currency in this browser, so every shop page and the cart open with it. */
(function () {
  var choices = document.querySelectorAll('[data-currency]');
  if (!choices.length) return;
  var kept = null;
  try { kept = localStorage.getItem('nm-currency'); } catch (e) { /* the first currency stays chosen */ }
  var asked = document.querySelector('[data-currency-asked]');
  if (asked) kept = asked.getAttribute('data-currency-asked');
  var priced = document.querySelector('.shop-find select[name=in]');
  function follow(code) {
    if (priced && !asked && priced.querySelector('option[value="' + code + '"]')) priced.value = code;
  }
  if (/^[A-Z]{3}$/.test(kept || '')) follow(kept);
  choices.forEach(function (input) {
    if (input.value === kept) input.checked = true;
    input.addEventListener('change', function () {
      follow(input.value);
      try { localStorage.setItem('nm-currency', input.value); } catch (e) { /* not remembered */ }
    });
  });
})();

/* Product pictures: the small previews move the strip, swiping marks the preview, a tap opens the picture large. */
(function () {
  var gallery = document.querySelector('[data-gallery]');
  if (!gallery) return;
  var strip = gallery.querySelector('.gallery-strip');
  var previews = Array.prototype.slice.call(gallery.querySelectorAll('.gallery-previews a'));
  previews.forEach(function (link, i) {
    link.addEventListener('click', function (event) {
      event.preventDefault();
      strip.scrollTo({ left: i * strip.clientWidth, behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
    });
  });
  strip.addEventListener('scroll', function () {
    var now = Math.round(strip.scrollLeft / strip.clientWidth);
    previews.forEach(function (link, i) {
      if (i === now) link.setAttribute('aria-current', 'true'); else link.removeAttribute('aria-current');
    });
  }, { passive: true });

  if (!window.HTMLDialogElement) return;
  var box = document.createElement('dialog');
  box.className = 'gallery-large';
  box.setAttribute('aria-label', 'Large picture');
  var close = document.createElement('button');
  close.type = 'button';
  close.textContent = 'Close';
  var large = document.createElement('img');
  box.append(close, large);
  document.body.append(box);
  box.addEventListener('click', function () { box.close(); });
  gallery.querySelectorAll('[data-zoom]').forEach(function (link) {
    link.addEventListener('click', function (event) {
      if (event.ctrlKey || event.metaKey || event.shiftKey) return;
      event.preventDefault();
      large.src = link.href;
      large.alt = link.querySelector('img').alt;
      box.showModal();
    });
  });
})();

/* Plus and minus beside "How many". In the cart the new sums appear by themselves, and a half-written address stays. */
(function () {
  function arm(root) {
    root.querySelectorAll('input[data-steps]').forEach(function (input) {
      var wrap = document.createElement('span');
      wrap.className = 'steps';
      input.parentNode.insertBefore(wrap, input);
      wrap.append(button('−', 'One less', -1), input, button('+', 'One more', 1));
      function button(sign, name, by) {
        var b = document.createElement('button');
        b.type = 'button';
        b.textContent = sign;
        b.setAttribute('aria-label', name);
        b.addEventListener('click', function () {
          var next = Math.min(Number(input.max) || 99, Math.max(1, (Number(input.value) || 0) + by));
          if (String(next) === input.value) return;
          input.value = next;
          input.dispatchEvent(new Event('change', { bubbles: true }));
        });
        return b;
      }
    });
  }
  arm(document);
  document.addEventListener('nm-inserted', function (event) { arm(event.target); });
  var lines = document.querySelector('form[data-cart-lines]');
  if (!lines || !window.fetch || !window.DOMParser) return;
  var pay = document.querySelector('[data-cart-pay]');
  var said = lines.querySelector('[data-cart-said]');
  var wait, busy = false, waiting = [], pressed = false, wrong = false;
  // Leaving a field with the press on this button works the sums out first. The press is kept until then, so nobody orders the old number.
  if (pay) pay.form.addEventListener('submit', function (event) {
    if (!busy && !waiting.length) return;
    event.preventDefault();
    pressed = true;
  });
  function names(root) {
    // The ways to deliver are drawn again with the sums, so they may differ.
    return Array.prototype.map.call(root.querySelectorAll('.cart-page .member-form [name]:not([data-cart-sums] [name])'), function (field) { return field.name + (field.type === 'radio' ? field.value : ''); }).join();
  }
  function controls() { return Array.prototype.slice.call(lines.querySelectorAll('.cart-lines input, .cart-lines select, .cart-lines button')); }
  // Both forms wait in one line: a new number and a new choice at the same moment are both sent, one after the other.
  function send(data, tell) {
    waiting = waiting.filter(function (one) { return one.tell !== tell; });
    waiting.push({ data: data, tell: tell });
    if (pay) pay.setAttribute('aria-busy', 'true');
    clearTimeout(wait);
    wait = setTimeout(function () { wait = 0; next(); }, 400);
  }
  function next() {
    if (busy || wait || !waiting.length) return;
    var one = waiting.shift();
    busy = true;
    // An answer that never comes would hold the way to the payment for ever.
    var stop = window.AbortController ? new AbortController() : null;
    var late = setTimeout(function () { if (stop) stop.abort(); }, 20000);
    fetch(lines.action, { method: 'POST', body: one.data(), credentials: 'same-origin', signal: stop ? stop.signal : undefined }).then(function (r) {
      if (!r.ok) throw new Error();
      return r.text();
    }).then(function (html) {
      busy = false;
      clearTimeout(late);
      var page = new DOMParser().parseFromString(html, 'text/html');
      var problem = page.querySelector('main [role=alert]') || page.querySelector('[data-changed]');
      one.tell.textContent = problem ? problem.textContent.trim() : 'Your cart is updated.';
      wrong = wrong || !!problem;
      if (waiting.length) return next(); // drawn once, after the last one
      var fresh = page.querySelector('.cart-lines');
      if (!fresh || names(page) !== names(document)) throw new Error();
      var at = controls().indexOf(document.activeElement);
      lines.querySelector('.cart-lines').replaceWith(document.importNode(fresh, true));
      arm(lines);
      document.dispatchEvent(new CustomEvent('nm-translate', { detail: [lines] }));
      if (at >= 0 && controls()[at]) controls()[at].focus({ preventScroll: true });
      var on = document.activeElement;
      on = on && on.closest('[data-cart-sums]') && on.name ? '[data-cart-sums] [name="' + on.name + '"][value="' + on.value + '"]' : null;
      var sums = page.querySelectorAll('[data-cart-sums]');
      document.querySelectorAll('[data-cart-sums]').forEach(function (old, i) { old.replaceWith(document.importNode(sums[i], true)); });
      if (on && (on = document.querySelector(on))) on.focus({ preventScroll: true });
      document.querySelector('[data-cart-count]').setAttribute('data-cart-count', page.querySelector('[data-cart-count]').getAttribute('data-cart-count'));
      document.dispatchEvent(new Event('cart-count'));
      if (pay) pay.removeAttribute('aria-busy');
      // Something was not right: it is read first, and the next press goes on.
      if (pressed && !wrong) pay.click();
      pressed = wrong = false;
    }).catch(function () { location.reload(); });
  }
  lines.addEventListener('change', function () { send(function () { return new FormData(lines); }, said); });
  // How it is delivered, wrapping and a code change the sums too. Only these are sent, never the address; the country and
  // state only where the owner gave places their own price.
  var form = pay && pay.form;
  var chosen = form && form.querySelector('[data-choices-said]');
  if (!chosen) return;
  function choose() {
    send(function () {
      var data = new FormData();
      new FormData(form).forEach(function (value, name) {
        if (/^(_token|choices|wrap|points|code|method\[)/.test(name) || (/^(country|region)$/.test(name) && form.querySelector('[data-choice][name=country]'))) data.append(name, value);
      });
      data.append('_method', 'PUT');
      return data;
    }, chosen);
  }
  form.addEventListener('change', function (event) { if (event.target.matches('[data-choice]')) choose(); });
  form.querySelectorAll('[data-choose]').forEach(function (button) {
    button.addEventListener('click', function (event) { event.preventDefault(); choose(); });
  });
})();

/* How many things are in the cart, kept in this browser: the shop's pages are the same for everyone, so they cannot say it. */
(function () {
  var known = document.querySelector('[data-cart-count]');
  function keep() {
    try {
      localStorage.setItem('nm-cart-count', JSON.stringify({ n: Number(known.getAttribute('data-cart-count')), until: Date.now() + Number(known.getAttribute('data-cart-minutes')) * 60000 }));
    } catch (e) { /* not remembered */ }
  }
  if (known) { keep(); document.addEventListener('cart-count', keep); }
  function show() {
    var kept = null;
    try { kept = JSON.parse(localStorage.getItem('nm-cart-count')); } catch (e) { /* no number */ }
    document.querySelectorAll('[data-cart-shown]').forEach(function (place) {
      place.textContent = kept && kept.n > 0 && kept.until > Date.now() ? ' (' + kept.n + ')' : '';
    });
  }
  show();
  window.addEventListener('pageshow', show);
  document.addEventListener('nm-cart-count', show);
  // Signing out: the next person at this computer sees neither the number nor the searches.
  document.addEventListener('submit', function (event) {
    if (!/\/reader\/logout$/.test(event.target.action)) return;
    try { localStorage.removeItem('nm-cart-count'); localStorage.removeItem('nm-shop-searches'); } catch (e) { /* nothing was kept */ }
  });
})();

/* The running headlines on the front page. They stop under the pointer, while a link has the focus, and with the button. */
(function () {
  var line = document.querySelector('[data-ticker]');
  if (!line || !window.matchMedia || matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  var view = line.querySelector('.ticker-window');
  var list = view.querySelector('ul');
  var button = line.querySelector('[data-ticker-pause]');
  var track = document.createElement('div');
  track.className = 'ticker-track';
  view.replaceChild(track, list);
  // A second copy follows the first, so the line never has a gap. Readers of the page's text meet only the first.
  var copy = list.cloneNode(true);
  copy.setAttribute('aria-hidden', 'true');
  copy.querySelectorAll('a').forEach(function (link) { link.tabIndex = -1; });
  track.append(list, copy);
  function pace() {
    // Few or short headlines still fill the line, so it never runs empty.
    list.style.minWidth = copy.style.minWidth = view.clientWidth + 'px';
    track.style.animationDuration = Math.max(20, Math.round(list.offsetWidth / 55)) + 's';
  }
  pace();
  window.addEventListener('load', pace);
  window.addEventListener('resize', pace);
  line.classList.add('is-running');
  button.hidden = false;
  button.addEventListener('click', function () {
    line.classList.toggle('is-paused');
  });
  view.addEventListener('focusin', function (e) {
    if (e.target.matches(':focus-visible')) e.target.scrollIntoView({ block: 'nearest', inline: 'nearest' });
  });
  view.addEventListener('focusout', function () { view.scrollLeft = 0; });
})();

// An address: what the chosen country needs, and how a postcode looks there (App\Support\AddressFormat).
document.querySelectorAll('select[data-address]').forEach(function (country) {
  var rules = JSON.parse(country.dataset.address);
  var boxes = country.form.elements;
  function fit() {
    ['postcode', 'region'].forEach(function (name) {
      if (!boxes[name]) return;
      var needed = rules[name].indexOf(country.value) !== -1;
      boxes[name].required = needed;
      var free = country.form.querySelector('label[for="' + boxes[name].id + '"] [data-optional]');
      if (free) free.hidden = needed;
    });
    if (boxes.postcode) boxes.postcode.placeholder = rules.examples[country.value] || '';
  }
  country.addEventListener('change', fit);
  fit();
});
