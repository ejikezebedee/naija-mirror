/*
 * Newsroom composer enhancements (progressive: the plain textarea works without JavaScript).
 * - formatting toolbar that inserts the structured-text syntax at the cursor;
 * - server-rendered preview (same sanitising renderer as the public site);
 * - approved-image picker;
 * - character counters for length-limited fields.
 */
(function () {
  var token = (document.querySelector('meta[name="csrf-token"]') || {}).content;

  document.querySelectorAll('[data-select-on-focus]').forEach(function (input) {
    input.addEventListener('focus', function () { input.select(); });
  });

  document.querySelectorAll('[data-count]').forEach(function (field) {
    var limit = parseInt(field.getAttribute('data-count'), 10);
    var counter = document.createElement('span');
    counter.className = 'counter';
    counter.setAttribute('aria-live', 'polite');
    field.insertAdjacentElement('afterend', counter);
    var update = function () {
      var n = field.value.length;
      counter.textContent = n + ' / ' + limit + ' characters';
      counter.classList.toggle('over', n > limit);
    };
    field.addEventListener('input', update);
    update();
  });

  var composer = document.querySelector('[data-composer]');
  if (!composer) return;

  var body = composer.querySelector('[data-body]');
  var toolbar = composer.querySelector('[role="toolbar"]');
  var preview = composer.querySelector('[data-preview]');
  var picker = composer.querySelector('[data-picker]');
  toolbar.hidden = false;

  function wrap(before, after, placeholder) {
    var start = body.selectionStart, end = body.selectionEnd;
    var selected = body.value.slice(start, end) || placeholder;
    body.setRangeText(before + selected + after, start, end, 'end');
    body.focus();
    body.dispatchEvent(new Event('input'));
  }

  function prefixLines(prefix) {
    var start = body.value.lastIndexOf('\n', body.selectionStart - 1) + 1;
    var end = body.selectionEnd;
    var block = body.value.slice(start, end) || 'Text';
    var lines = block.split('\n').map(function (line) { return prefix + line.replace(/^(#{1,6}\s|>\s|-\s)/, ''); });
    body.setRangeText(lines.join('\n'), start, end, 'end');
    body.focus();
  }

  var actions = {
    h2: function () { prefixLines('## '); },
    h3: function () { prefixLines('### '); },
    bold: function () { wrap('**', '**', 'bold text'); },
    italic: function () { wrap('_', '_', 'italic text'); },
    quote: function () { prefixLines('> '); },
    list: function () { prefixLines('- '); },
    rule: function () { wrap('\n\n---\n\n', '', ''); },
    link: function () {
      var url = window.prompt('Link address (https://…)');
      if (url && /^(https?:\/\/|\/|mailto:)/i.test(url)) wrap('[', '](' + url.replace(/\)/g, '%29') + ')', 'link text');
    },
    video: function () {
      var url = window.prompt('YouTube link (youtube.com/watch?v=…, youtu.be/…, or a Shorts link)');
      if (!url) return;
      url = url.trim();
      if (!/^(https?:\/\/)?((www|m|music)\.)?(youtube\.com|youtu\.be|youtube-nocookie\.com)\//i.test(url)) {
        window.alert('Only YouTube links can be embedded.');
        return;
      }
      // A link on a line of its own becomes a click-to-load video when published.
      wrap('\n\n' + url + '\n\n', '', '');
    },
    image: function () {
      if (!picker || typeof picker.showModal !== 'function') return;
      picker.showModal();
      loadImages('');
    }
  };

  toolbar.addEventListener('click', function (event) {
    var button = event.target.closest('button');
    if (!button) return;
    var name = button.getAttribute('data-insert');
    if (name && actions[name]) actions[name]();
    if (button.hasAttribute('data-toggle-preview')) togglePreview(button);
  });

  function togglePreview(button) {
    var showing = !preview.hidden;
    if (showing) {
      preview.hidden = true;
      body.hidden = false;
      button.setAttribute('aria-pressed', 'false');
      return;
    }
    preview.textContent = 'Rendering preview…';
    preview.hidden = false;
    body.hidden = true;
    button.setAttribute('aria-pressed', 'true');
    fetch(composer.getAttribute('data-preview-url'), {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
      body: JSON.stringify({ body: body.value })
    }).then(function (r) { return r.ok ? r.json() : Promise.reject(r.status); })
      .then(function (data) { preview.innerHTML = data.html; })   // server output is sanitised (see ContentRenderer)
      .catch(function () { preview.textContent = 'Preview unavailable. Your text is unchanged.'; });
  }

  var searchTimer;
  function loadImages(query) {
    var results = picker.querySelector('[data-picker-results]');
    results.textContent = 'Loading…';
    fetch(composer.getAttribute('data-picker-url') + '?q=' + encodeURIComponent(query), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        results.textContent = '';
        if (!data.items.length) { results.textContent = 'No approved images found.'; return; }
        data.items.forEach(function (item) {
          var button = document.createElement('button');
          button.type = 'button';
          button.className = 'picker-item';
          var img = document.createElement('img');
          img.src = item.thumb; img.alt = ''; img.loading = 'lazy';
          var label = document.createElement('span');
          label.textContent = '#' + item.id + ' ' + (item.alt || '');
          button.appendChild(img); button.appendChild(label);
          button.addEventListener('click', function () {
            var alt = (item.alt || '').replace(/[\[\]]/g, '');
            var caption = (item.caption || '').replace(/"/g, '”');
            picker.close();
            wrap('\n\n![' + alt + '](media:' + item.id + (caption ? ' "' + caption + '"' : '') + ')\n\n', '', '');
          });
          results.appendChild(button);
        });
      })
      .catch(function () { results.textContent = 'Could not load images.'; });
  }

  if (picker) {
    picker.querySelector('[data-picker-search]').addEventListener('input', function (event) {
      clearTimeout(searchTimer);
      var q = event.target.value;
      searchTimer = setTimeout(function () { loadImages(q); }, 250);
    });
  }
})();
