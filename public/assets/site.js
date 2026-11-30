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

/* Article sharing: the device's own share sheet where available, and "copy link". */
(function () {
  document.querySelectorAll('[data-share]').forEach(function (button) {
    if (!navigator.share) return;
    button.hidden = false;
    button.addEventListener('click', function () {
      navigator.share({ title: button.getAttribute('data-share-title'), url: button.getAttribute('data-share-url') }).catch(function () { /* dismissed */ });
    });
  });
  document.querySelectorAll('[data-copy-link]').forEach(function (button) {
    button.addEventListener('click', function () {
      var status = button.parentNode.querySelector('.share-status');
      var url = button.getAttribute('data-copy-link');
      var done = function (ok) { if (status) status.textContent = ok ? 'Link copied.' : 'Copy failed: ' + url; };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(url).then(function () { done(true); }, function () { done(false); });
      } else {
        done(false);
      }
    });
  });
})();
