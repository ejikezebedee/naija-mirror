/* Applies the saved theme before first paint (prevents a light/dark flash). Kept tiny and synchronous. */
(function () {
  // The short phone header hides what its Menu button opens (site.js). If that script did not arrive, everything is shown.
  document.documentElement.classList.add('js');
  document.addEventListener('DOMContentLoaded', function () {
    var header = document.getElementById('site-header');
    if (header && !header.hasAttribute('data-ready')) document.documentElement.classList.remove('js');
  });
  try {
    var mode = localStorage.getItem('mirror-theme');
    if (mode === 'light' || mode === 'dark') {
      document.documentElement.dataset.theme = mode;
    }
  } catch (e) { /* storage unavailable: follow the system setting */ }
})();
