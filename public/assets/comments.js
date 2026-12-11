/*
 * Reader comments (resources/views/partials/comments.blade.php). Progressive enhancement only: without
 * JavaScript the form still works, replies use ?reply= links, and a comment simply waits for a moderator.
 *
 * Browser check: a small proof-of-work puzzle. The browser looks for a number N such that
 * SHA-256("<form token>:N") starts with the required number of zero bits (App\Services\Comments\CommentGuard).
 * It costs a reader's device a moment once; it makes sending comments in bulk expensive. Nothing leaves
 * this site and nothing is stored in the browser.
 */
(function () {
  var form = document.querySelector('[data-comment-form]');
  if (!form) return;

  var status = form.querySelector('[data-comment-status]');
  var say = function (text) { if (status) status.textContent = text; };

  // ---------------------------------------------------------------- character count
  var body = form.querySelector('[data-count]');
  var counter = form.querySelector('[data-count-output]');
  if (body && counter) {
    var max = parseInt(body.getAttribute('maxlength'), 10) || 2000;
    var update = function () {
      var left = max - body.value.length;
      counter.textContent = left + ' characters left';
    };
    counter.hidden = false;
    body.addEventListener('input', update);
    update();
  }

  // ---------------------------------------------------------------- replies in place
  var parent = form.querySelector('[data-parent]');
  var replying = form.querySelector('[data-replying]');
  var replyLabel = form.querySelector('[data-reply-label]');
  document.querySelectorAll('[data-reply]').forEach(function (link) {
    link.addEventListener('click', function (event) {
      if (!parent || !replying) return;
      event.preventDefault();
      parent.value = link.getAttribute('data-reply');
      if (replyLabel) replyLabel.textContent = link.getAttribute('data-reply-name') || '';
      replying.hidden = false;
      form.scrollIntoView({ block: 'start' });
      if (body) body.focus();
    });
  });
  var cancel = form.querySelector('[data-cancel-reply]');
  if (cancel) {
    cancel.addEventListener('click', function (event) {
      if (!parent || !replying) return;
      event.preventDefault();
      parent.value = '';
      replying.hidden = true;
      if (body) body.focus();
    });
  }

  // ---------------------------------------------------------------- browser check (proof of work)
  var bits = parseInt(form.getAttribute('data-pow-bits'), 10);
  var tokenField = form.querySelector('input[name="form_token"]');
  var powField = form.querySelector('[data-pow]');
  var subtle = window.crypto && window.crypto.subtle;
  if (!bits || !tokenField || !powField || !subtle || !window.TextEncoder) return;

  var encoder = new TextEncoder();
  var token = tokenField.value;
  var solving = null;
  var MAX_TRIES = 4000000; // give up quietly on very slow devices: the comment then waits for a moderator

  var hasZeroBits = function (bytes) {
    var full = Math.floor(bits / 8);
    for (var i = 0; i < full; i++) if (bytes[i] !== 0) return false;
    var rest = bits % 8;
    return rest === 0 || (bytes[full] >> (8 - rest)) === 0;
  };
  var pause = function () { return new Promise(function (resolve) { setTimeout(resolve, 0); }); };

  var solve = function () {
    if (solving) return solving;
    solving = (async function () {
      for (var n = 0; n < MAX_TRIES; n++) {
        var digest = await subtle.digest('SHA-256', encoder.encode(token + ':' + n));
        if (hasZeroBits(new Uint8Array(digest))) {
          powField.value = String(n);
          return true;
        }
        if (n % 300 === 299) await pause(); // keep the page responsive
      }
      return false;
    })().catch(function () { return false; });
    return solving;
  };

  // Start when the reader begins to write, so readers who only read pay nothing.
  form.addEventListener('focusin', solve, { once: true });

  var sending = false;
  form.addEventListener('submit', function (event) {
    if (powField.value || sending) return;
    event.preventDefault();
    if (typeof form.reportValidity === 'function' && !form.reportValidity()) return;
    sending = true;
    say('Checking your browser before sending…');
    solve().then(function () {
      say('Sending…');
      form.submit();
    });
  });
})();
