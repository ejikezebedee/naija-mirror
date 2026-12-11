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
  var powForms = Array.prototype.slice.call(document.querySelectorAll('[data-pow-form]'));
  if (!powForms.length) return;

  var status = form && form.querySelector('[data-comment-status]');
  var say = function (text) { if (status) status.textContent = text; };

  // ---------------------------------------------------------------- character count
  var body = form && form.querySelector('[data-count]');
  var counter = form && form.querySelector('[data-count-output]');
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
  var parent = form && form.querySelector('[data-parent]');
  var replying = form && form.querySelector('[data-replying]');
  var replyLabel = form && form.querySelector('[data-reply-label]');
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
  var cancel = form && form.querySelector('[data-cancel-reply]');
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
  // The comment form and the report forms share the page's form token, so one solution serves all of them.
  var first = powForms[0];
  var bits = parseInt(first.getAttribute('data-pow-bits'), 10);
  var tokenField = first.querySelector('input[name="form_token"]');
  var subtle = window.crypto && window.crypto.subtle;
  var canSolve = !!(bits && tokenField && tokenField.value && subtle && window.TextEncoder);

  var encoder = canSolve ? new TextEncoder() : null;
  var token = tokenField ? tokenField.value : '';
  var solution = '';
  var solving = null;
  // Give up quietly after 16 times the expected work (the server never asks for more than 20 bits, about
  // 16 million tries at most): the comment then simply waits for a moderator.
  var MAX_TRIES = Math.pow(2, bits + 4);

  var hasZeroBits = function (bytes) {
    var full = Math.floor(bits / 8);
    for (var i = 0; i < full; i++) if (bytes[i] !== 0) return false;
    var rest = bits % 8;
    return rest === 0 || (bytes[full] >> (8 - rest)) === 0;
  };
  var pause = function () { return new Promise(function (resolve) { setTimeout(resolve, 0); }); };

  var solve = function () {
    if (!canSolve) return Promise.resolve(false);
    if (solving) return solving;
    solving = (async function () {
      for (var n = 0; n < MAX_TRIES; n++) {
        var digest = await subtle.digest('SHA-256', encoder.encode(token + ':' + n));
        if (hasZeroBits(new Uint8Array(digest))) {
          solution = String(n);
          document.querySelectorAll('[data-pow]').forEach(function (field) { field.value = solution; });
          return true;
        }
        if (n % 300 === 299) await pause(); // keep the page responsive
      }
      return false;
    })().catch(function () { return false; });
    return solving;
  };

  powForms.forEach(function (powForm) {
    // Start when the reader begins to write (or opens a report), so readers who only read pay nothing.
    powForm.addEventListener('focusin', solve, { once: true });

    var sending = false;
    var submitButton = powForm.querySelector('button[type="submit"], button:not([type])');
    powForm.addEventListener('submit', function (event) {
      // A second click while sending, or while the check is still running, does nothing.
      if (sending) { event.preventDefault(); return; }
      if (typeof powForm.reportValidity === 'function' && !powForm.reportValidity()) { event.preventDefault(); return; }
      sending = true;
      if (submitButton) submitButton.disabled = true;
      if (solution || !canSolve) return; // send now (without the check the server holds the comment for a moderator)
      event.preventDefault();
      if (powForm === form) say('Checking your browser before sending…');
      solve().then(function () {
        if (powForm === form) say('Sending…');
        powForm.submit();
      });
    });
  });
})();
