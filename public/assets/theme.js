/* Light / dark / system theme toggle, persisted in localStorage (no cookie, nothing sent to the server). */
(function () {
  var key = 'mirror-theme';
  var modes = ['system', 'light', 'dark'];
  var mode = 'system';
  try {
    var saved = localStorage.getItem(key);
    if (modes.indexOf(saved) !== -1) mode = saved;
  } catch (e) { /* ignore */ }

  function apply() {
    if (mode === 'system') {
      delete document.documentElement.dataset.theme;
    } else {
      document.documentElement.dataset.theme = mode;
    }
    document.querySelectorAll('[data-theme-toggle]').forEach(function (button) {
      button.textContent = 'Theme: ' + mode;
      button.setAttribute('aria-label', 'Colour theme: ' + mode + '. Activate to change.');
    });
  }

  document.querySelectorAll('[data-theme-toggle]').forEach(function (button) {
    button.addEventListener('click', function () {
      mode = modes[(modes.indexOf(mode) + 1) % modes.length];
      try { localStorage.setItem(key, mode); } catch (e) { /* ignore */ }
      apply();
    });
  });

  apply();
})();
