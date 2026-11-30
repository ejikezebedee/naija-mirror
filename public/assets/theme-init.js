/* Applies the saved theme before first paint (prevents a light/dark flash). Kept tiny and synchronous. */
(function () {
  try {
    var mode = localStorage.getItem('mirror-theme');
    if (mode === 'light' || mode === 'dark') {
      document.documentElement.dataset.theme = mode;
    }
  } catch (e) { /* storage unavailable: follow the system setting */ }
})();
