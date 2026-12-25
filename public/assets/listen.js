/*
 * "Listen to this story": the reader's own phone or computer reads aloud what the page marks with data-listen-part (the
 * headline, the summary, and that a story is retracted, paid for or an opinion) and then the text, paragraph by paragraph, and marks the paragraph it is reading. Only voices installed on the device are used (localService), so the
 * text never leaves it. No such voice for the page's language: no button. Pausing stops the voice and remembers the
 * paragraph, because pause() does not work on every phone.
 */
(function () {
  var box = document.querySelector('[data-listen]');
  var synth = window.speechSynthesis;
  if (!box || !synth || !window.SpeechSynthesisUtterance) return;
  var play = box.querySelector('[data-listen-play]');
  var stop = box.querySelector('[data-listen-stop]');
  var body = document.querySelector('[data-article-body]');
  var parts = [];
  var at = 0;
  var run = 0; // each start has its own number, so the end of a stopped paragraph never starts the next one
  var speaking = false;

  function language() { return (document.documentElement.lang || 'en').toLowerCase().split('-')[0]; }
  function voice() {
    var fit = synth.getVoices().filter(function (v) { return v.localService && v.lang.toLowerCase().replace('_', '-').split('-')[0] === language(); });
    function rank(v) { var i = ['en-ng', 'en-gb', 'en-za'].indexOf(v.lang.toLowerCase().replace('_', '-')); return i < 0 ? 9 : i; }
    return fit.sort(function (a, b) { return rank(a) - rank(b); })[0] || null;
  }
  function show() { if (!speaking) box.hidden = !voice(); }
  // The three names stand in the page and are only shown and hidden: language.js has translated them already.
  function label(state) {
    play.querySelectorAll('[data-state]').forEach(function (name) { name.hidden = name.getAttribute('data-state') !== state; });
    stop.hidden = state === 'play';
  }
  function collect() {
    var kept = [];
    var text = body ? Array.prototype.slice.call(body.querySelectorAll('p, h2, h3, li, blockquote')) : [];
    Array.prototype.slice.call(document.querySelectorAll('[data-listen-part]')).concat(text).forEach(function (part) {
      var twice = kept.some(function (other) { return other.contains(part); }) || part.querySelector('p');
      if (!twice && !part.closest('.also-read') && part.innerText.trim() !== '') kept.push(part);
    });
    return kept;
  }
  function mark(part) {
    var old = document.querySelector('.is-read-aloud');
    if (old) old.classList.remove('is-read-aloud');
    if (part) part.classList.add('is-read-aloud');
  }
  function sentences(text) { // short pieces: some voices stop by themselves in the middle of a long paragraph
    return (text.match(/[^.!?]+[.!?]+["\u201d\u2019)]*\s*|[^.!?]+$/g) || [text]);
  }
  function end() { run += 1; speaking = false; synth.cancel(); mark(null); }
  function next(id) {
    if (id !== run) return;
    if (at >= parts.length) { end(); at = 0; label('play'); return; }
    var part = parts[at];
    var chosen = voice();
    if (!chosen) { end(); at = 0; label('play'); show(); return; } // never the browser's own choice: that could be an online voice
    mark(part);
    var pieces = sentences(part.innerText.trim());
    pieces.forEach(function (piece, i) {
      var u = new SpeechSynthesisUtterance(piece);
      u.voice = chosen;
      u.lang = chosen.lang;
      if (i === pieces.length - 1) u.onend = function () { if (id === run) { at += 1; next(id); } };
      u.onerror = function () { if (id === run) { end(); label('resume'); } };
      synth.speak(u);
    });
  }

  play.addEventListener('click', function () {
    if (speaking) { end(); label('resume'); return; }
    if (at === 0) parts = collect();
    synth.cancel();
    run += 1;
    speaking = true;
    label('pause');
    next(run);
  });
  stop.addEventListener('click', function () { end(); at = 0; label('play'); play.focus(); });
  window.addEventListener('pagehide', function () { if (speaking) { end(); label('resume'); } });
  if (synth.addEventListener) synth.addEventListener('voiceschanged', show);
  new MutationObserver(function () { if (speaking) end(); at = 0; label('play'); show(); }).observe(document.documentElement, { attributes: true, attributeFilter: ['lang'] });
  show();
})();
