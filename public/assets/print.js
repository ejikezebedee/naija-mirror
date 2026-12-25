/* The button on the papers of a parcel. Without JavaScript the browser's own print command does the same. */
(function () {
  var button = document.querySelector('[data-print]');
  if (!button || !window.print) return;
  button.hidden = false;
  button.addEventListener('click', function () { window.print(); });
})();
