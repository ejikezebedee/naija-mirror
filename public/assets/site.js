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
      navigator.share({ title: button.getAttribute('data-share-title'), url: button.getAttribute('data-share-url') }).catch(function () { /* dismissed */ });
    });
  });
  document.querySelectorAll('[data-copy-link]').forEach(function (button) {
    if (!navigator.clipboard || !navigator.clipboard.writeText) return;
    button.hidden = false;
    button.addEventListener('click', function () {
      var status = button.parentNode.querySelector('.share-status');
      var url = button.getAttribute('data-copy-link');
      var done = function (ok) { if (status) status.textContent = ok ? 'Link copied.' : 'Copy failed: ' + url; };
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
 * Header menu with sub-menus (config/navigation.php). Disclosure pattern (WAI-ARIA APG "disclosure navigation"):
 * each group keeps its link and gets a button with aria-expanded/aria-controls that shows its list. Enter or Space on
 * the button opens it, Escape closes it and returns focus to the button, arrow keys move within an open list, and a
 * click or focus outside closes it. On phones the "Menu" button shows or hides the whole list; groups open in place.
 * Without JavaScript the buttons stay hidden and every group's link goes to a page listing its sections.
 */
(function () {
  var nav = document.querySelector('[data-nav]');
  if (!nav) return;
  var menuButton = nav.querySelector('.nav-menu-button');
  var list = nav.querySelector('.nav-list');
  var toggles = Array.prototype.slice.call(nav.querySelectorAll('.nav-toggle'));
  var isOpen = function (b) { return b.getAttribute('aria-expanded') === 'true'; };

  function setOpen(button, open) {
    var sub = document.getElementById(button.getAttribute('aria-controls'));
    if (!sub) return;
    button.setAttribute('aria-expanded', open ? 'true' : 'false');
    sub.hidden = !open;
    button.parentNode.classList.toggle('is-open', open);
  }

  function closeAll(except) {
    toggles.forEach(function (b) { if (b !== except) setOpen(b, false); });
  }

  toggles.forEach(function (button) {
    button.hidden = false;
    button.addEventListener('click', function () {
      var open = !isOpen(button);
      closeAll(button);
      setOpen(button, open);
    });
    button.parentNode.addEventListener('keydown', function (e) {
      var sub = document.getElementById(button.getAttribute('aria-controls'));
      if (e.key === 'Escape' && isOpen(button)) {
        setOpen(button, false);
        button.focus();
        e.preventDefault();
        e.stopPropagation();
        return;
      }
      if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && sub && !sub.hidden) {
        var links = Array.prototype.slice.call(sub.querySelectorAll('a'));
        var i = links.indexOf(document.activeElement);
        var next = e.key === 'ArrowDown' ? (i + 1) % links.length : (i <= 0 ? links.length - 1 : i - 1);
        if (links[next]) { links[next].focus(); e.preventDefault(); }
      }
    });
  });

  if (menuButton && list) {
    menuButton.hidden = false;
    nav.classList.add('nav-ready');
    menuButton.addEventListener('click', function () {
      var open = !isOpen(menuButton);
      menuButton.setAttribute('aria-expanded', open ? 'true' : 'false');
      nav.classList.toggle('nav-open', open);
      if (!open) closeAll(null);
    });
  }

  document.addEventListener('click', function (e) { if (!nav.contains(e.target)) closeAll(null); });
  nav.addEventListener('focusout', function (e) { if (e.relatedTarget && !nav.contains(e.relatedTarget)) closeAll(null); });
  nav.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && menuButton && isOpen(menuButton) && !toggles.some(isOpen)) {
      menuButton.click();
      menuButton.focus();
    }
  });
})();
