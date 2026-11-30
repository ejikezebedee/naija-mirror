/*
 * Consent manager. Optional third-party scripts (currently only a GA4 tag, and only when the
 * owner has configured a measurement ID) load after the visitor explicitly accepts. The choice
 * is stored in localStorage; rejecting loads nothing. No fingerprinting, no consent walls.
 */
(function () {
  var banner = document.querySelector('[data-consent]');
  var configEl = document.getElementById('consent-config');
  if (!banner || !configEl) return;

  var config = {};
  try { config = JSON.parse(configEl.textContent || '{}'); } catch (e) { return; }
  var key = 'mirror-consent-v1';

  function stored() {
    try { return localStorage.getItem(key); } catch (e) { return null; }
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

  function decide(choice) {
    try { localStorage.setItem(key, choice); } catch (e) { /* ignore */ }
    banner.hidden = true;
    if (choice === 'accept') loadAnalytics();
  }

  banner.querySelectorAll('[data-consent-choice]').forEach(function (button) {
    button.addEventListener('click', function () { decide(button.getAttribute('data-consent-choice')); });
  });

  document.querySelectorAll('[data-consent-open]').forEach(function (button) {
    button.hidden = false;
    button.addEventListener('click', function () { banner.hidden = false; });
  });

  var choice = stored();
  if (choice === 'accept') loadAnalytics();
  else if (choice !== 'reject') banner.hidden = false;
})();
