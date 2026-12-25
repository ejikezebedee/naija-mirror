/*
 * Newsroom composer enhancements (progressive: the plain textarea works without JavaScript).
 * - formatting toolbar that inserts the structured-text syntax at the cursor;
 * - server-rendered preview (same sanitising renderer as the public site);
 * - approved-image picker;
 * - character counters for length-limited fields;
 * - a search-result preview beside the SEO fields.
 */
(function () {
  var token = (document.querySelector('meta[name="csrf-token"]') || {}).content;

  // A table wider than its box: the keyboard must be able to scroll it too.
  var reach = function () {
    document.querySelectorAll('.table-scroll').forEach(function (box) {
      if (box.scrollWidth <= box.clientWidth) { return; }
      box.tabIndex = 0;
      var title = box.querySelector('caption, h2');
      if (box.tagName === 'DIV' && title) {
        box.setAttribute('role', 'region');
        box.setAttribute('aria-label', title.textContent.trim());
      }
    });
  };
  reach();
  window.addEventListener('resize', reach);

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

  // Search-result preview: shows how the story may look in Google while the editor types.
  // Google writes its own snippets at times; this is a guide, not a promise.
  document.querySelectorAll('[data-serp-preview]').forEach(function (box) {
    var form = box.closest('form');
    if (!form) return;
    var field = function (name) { return form.querySelector('[name="' + name + '"]'); };
    var titleOut = box.querySelector('[data-serp-title]');
    var urlOut = box.querySelector('[data-serp-url]');
    var descOut = box.querySelector('[data-serp-description]');
    var suffix = box.getAttribute('data-suffix') || '';
    var base = box.getAttribute('data-base') || '';
    // The same limits the server's search checks use (ArticleSeoInspector, ArticleSlug), so preview and advice agree.
    var number = function (name, fallback) { var n = parseInt(box.getAttribute(name), 10); return n > 0 ? n : fallback; };
    var titleMax = number('data-title-max', 65);
    var descriptionMax = number('data-description-max', 170);
    var slugMax = number('data-slug-max', 80);
    // Counts characters as the server does (code points), and never cuts an emoji or other character in half.
    var clip = function (text, max) {
      text = (text || '').replace(/\s+/g, ' ').trim();
      var chars = Array.from(text);
      return chars.length > max ? chars.slice(0, max - 1).join('').replace(/\s+\S*$/, '') + '…' : text;
    };
    // A field holding only spaces counts as empty, so the preview falls back as the server does.
    var value = function (name) { var f = field(name); return f ? f.value.trim() : ''; };
    var update = function () {
      // The whole result title (headline and site name) is what may be cut short.
      titleOut.textContent = clip((value('seo_title') || value('title') || 'Headline') + suffix, titleMax);
      var slug = value('slug').toLowerCase().replace(/[^a-z0-9\s-]/g, '').replace(/[\s-]+/g, '-').replace(/^-|-$/g, '').slice(0, slugMax).replace(/-+$/, '');
      urlOut.textContent = base + (slug || box.getAttribute('data-current-slug') || '…');
      descOut.textContent = clip(value('seo_description') || value('excerpt') || 'Add a standfirst or meta description.', descriptionMax);
    };
    ['seo_title', 'title', 'slug', 'seo_description', 'excerpt'].forEach(function (name) {
      var f = field(name);
      if (f) f.addEventListener('input', update);
    });
    box.hidden = false;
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

/*
 * Article form (progressive: without JavaScript the form still posts everything, including the audio file).
 * - The "Episode audio" fields are shown only for the "Podcast episode" content type.
 * - A chosen audio file is sent first, in small parts (see App\Http\Controllers\Admin\PodcastAudioController),
 *   with a progress bar; then the form is submitted with the stored file's id. Each part is a short request, so
 *   large episodes are not cut off by upload size limits or by proxy time limits.
 * - While anything uploads or saves, the buttons are disabled and a plain message asks to keep the page open.
 */
(function () {
  var form = document.getElementById('article-form');
  if (!form) return;
  var token = (document.querySelector('meta[name="csrf-token"]') || {}).content;
  var kind = form.querySelector('[data-kind-select]');
  var podcast = form.querySelector('[data-podcast-fields]');
  var audioInput = form.querySelector('[data-audio-file]');
  var audioId = form.querySelector('[data-audio-id]');
  var progress = form.querySelector('[data-upload-progress]');
  var status = form.querySelector('[data-submit-status]');
  var busy = false;

  if (kind && podcast) {
    var sync = function () { podcast.hidden = kind.value !== 'podcast'; };
    kind.addEventListener('change', sync);
    sync();
  }

  function say(text) {
    if (!status) return;
    status.hidden = !text;
    status.textContent = text;
  }

  function lock(submitter) {
    // Disabled buttons are not submitted: keep the pressed button's value ("publish" / "draft") in a hidden field.
    if (submitter && submitter.name) {
      var keep = document.createElement('input');
      keep.type = 'hidden';
      keep.name = submitter.name;
      keep.value = submitter.value;
      keep.setAttribute('data-kept-submitter', '');
      form.appendChild(keep);
    }
    busy = true;
    form.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
  }

  function unlock() {
    busy = false;
    form.querySelectorAll('[data-kept-submitter]').forEach(function (el) { el.remove(); });
    form.querySelectorAll('button').forEach(function (b) { b.disabled = false; });
  }

  // Coming back with the browser's Back button must not leave the form locked.
  window.addEventListener('pageshow', function () { if (busy) unlock(); });

  function uuid() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
    var b = new Uint8Array(16);
    window.crypto.getRandomValues(b);
    b[6] = (b[6] & 0x0f) | 0x40;
    b[8] = (b[8] & 0x3f) | 0x80;
    var h = Array.prototype.map.call(b, function (x) { return (x + 256).toString(16).slice(1); }).join('');
    return h.slice(0, 8) + '-' + h.slice(8, 12) + '-' + h.slice(12, 16) + '-' + h.slice(16, 20) + '-' + h.slice(20);
  }

  function megabytes(bytes) { return (bytes / 1048576).toFixed(bytes < 10485760 ? 1 : 0); }

  function wait(ms) { return new Promise(function (resolve) { setTimeout(resolve, ms); }); }

  function useAudio(data) {
    if (audioId.tagName === 'SELECT') {
      var option = audioId.querySelector('option[value="' + data.id + '"]');
      if (!option) {
        option = document.createElement('option');
        option.value = String(data.id);
        option.textContent = data.label;
        audioId.appendChild(option);
      }
    }
    audioId.value = String(data.id);
  }

  function retryable() {
    var error = new Error('retry');
    error.retry = true;
    return error;
  }

  function uploadAudio(file) {
    var url = audioInput.getAttribute('data-chunk-url');
    var chunkBytes = parseInt(audioInput.getAttribute('data-chunk-bytes'), 10);
    var maxBytes = parseInt(audioInput.getAttribute('data-max-bytes'), 10);
    if (file.size > maxBytes) {
      return Promise.reject(new Error('The audio file is too large: the limit is ' + Math.round(maxBytes / 1048576) + ' MB. Export it at a lower quality (for example MP3 at 128 kbps) and try again.'));
    }
    var total = Math.max(1, Math.ceil(file.size / chunkBytes));
    var id = uuid();
    var bar = progress ? progress.querySelector('progress') : null;
    if (progress) progress.hidden = false;

    function report(index) {
      var sent = Math.min(file.size, index * chunkBytes);
      var percent = Math.floor(sent * 100 / file.size);
      if (bar) bar.value = percent;
      say('Uploading the audio… ' + percent + '% (' + megabytes(sent) + ' of ' + megabytes(file.size) + ' MB). Please keep this page open.');
    }

    function send(index, attempt) {
      var body = new FormData();
      body.append('upload_id', id);
      body.append('index', String(index));
      body.append('total', String(total));
      body.append('size', String(file.size));
      body.append('name', file.name);
      body.append('chunk', file.slice(index * chunkBytes, Math.min(file.size, (index + 1) * chunkBytes)), 'part');
      if (index === total - 1) {
        if (bar) bar.value = 100;
        say('Checking the audio file (format and virus scan)… Please keep this page open.');
      }
      return fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
        body: body
      }).then(function (response) {
        return response.json().catch(function () { return {}; }).then(function (data) {
          if (response.ok) return data;
          if (response.status === 419) throw new Error('Your session has expired. Reload the page (sign in again if asked), then try again.');
          if (response.status === 422 || response.status === 403 || response.status === 413) {
            throw new Error(data.message || 'The audio file could not be uploaded.');
          }
          throw retryable();
        });
      }, function () {
        throw retryable();
      }).catch(function (error) {
        if (!error.retry) throw error;
        if (attempt >= 4) throw new Error('The upload stopped because of a connection problem. Check your internet connection, then press the button again.');
        say('Connection problem. Trying again in a moment… Please keep this page open.');
        return wait(2000 * attempt).then(function () { return send(index, attempt + 1); });
      });
    }

    function next(index) {
      report(index);
      return send(index, 1).then(function (data) {
        return index + 1 < total ? next(index + 1) : data;
      });
    }

    return next(0);
  }

  form.addEventListener('submit', function (event) {
    if (busy) { event.preventDefault(); return; }
    var submitter = event.submitter;
    var file = audioInput && podcast && !podcast.hidden && audioInput.files && audioInput.files[0];
    var cover = form.querySelector('input[name="cover_file"]');
    var hasCover = !!(cover && cover.files && cover.files.length > 0);

    if (!file || !audioId || !window.fetch || !window.FormData || !window.Promise) {
      lock(submitter);
      say(hasCover || file ? 'Uploading… please keep this page open.' : 'Saving… please keep this page open.');
      return;
    }

    event.preventDefault();
    lock(submitter);
    uploadAudio(file).then(function (data) {
      useAudio(data);
      audioInput.value = '';
      if (progress) progress.hidden = true;
      say((data.message || 'Audio uploaded. Saving the episode…') + (hasCover ? ' Uploading the cover image…' : '') + ' Please keep this page open.');
      form.submit();
    }).catch(function (error) {
      unlock();
      if (progress) progress.hidden = true;
      say(error.message);
      if (status) {
        status.setAttribute('tabindex', '-1');
        status.focus();
      }
    });
  });
})();

/*
 * Drag-and-drop ordering for the front-page builder (progressive: the number boxes work without JavaScript).
 * Dragging a row renumbers the position boxes in the new order; rows with an empty box stay unnumbered
 * unless the table always numbers every row (data-sort-always).
 */
(function () {
  document.querySelectorAll('[data-sortable]').forEach(function (table) {
    var body = table.tBodies[0];
    var dragged = null;
    function renumber() {
      var n = 0;
      body.querySelectorAll('[data-sort-row]').forEach(function (row) {
        var box = row.querySelector('[data-sort-position]');
        if (!box) return;
        if (box.hasAttribute('data-sort-always') || box.value !== '') { n += 1; box.value = n; }
      });
    }
    body.querySelectorAll('[data-sort-row]').forEach(function (row) {
      row.addEventListener('dragstart', function (e) { dragged = row; row.classList.add('dragging'); e.dataTransfer.effectAllowed = 'move'; });
      row.addEventListener('dragend', function () { row.classList.remove('dragging'); dragged = null; renumber(); });
      row.addEventListener('dragover', function (e) {
        if (!dragged || dragged === row) return;
        e.preventDefault();
        var box = row.getBoundingClientRect();
        body.insertBefore(dragged, (e.clientY - box.top) > box.height / 2 ? row.nextSibling : row);
      });
      // Dropping an unnumbered story among numbered ones adds it to the top stories.
      row.addEventListener('drop', function (e) {
        e.preventDefault();
        var box = dragged && dragged.querySelector('[data-sort-position]');
        if (box && box.value === '' && row.querySelector('[data-sort-position]') && row.querySelector('[data-sort-position]').value !== '') box.value = '99';
      });
    });
  });
})();

/*
 * Video upload (Video studio). Videos are too large for one request, so the file is sent in small parts
 * (see App\Services\Media\ChunkedUpload), with progress and automatic retries; the last part returns the
 * video's page, which the browser then opens. Without JavaScript the form explains that it is needed.
 */
(function () {
  var form = document.querySelector('[data-video-upload]');
  if (!form || !window.fetch || !window.FormData || !window.Promise) return;
  var token = (document.querySelector('meta[name="csrf-token"]') || {}).content;
  var input = form.querySelector('input[type="file"]');
  var title = form.querySelector('input[name="title"]');
  var bar = form.querySelector('progress');
  var status = form.querySelector('[data-upload-status]');
  var button = form.querySelector('button');
  form.querySelectorAll('[data-needs-js]').forEach(function (el) { el.hidden = true; });
  if (button) button.disabled = false;

  function say(text) { status.hidden = !text; status.textContent = text; }
  function wait(ms) { return new Promise(function (resolve) { setTimeout(resolve, ms); }); }
  function megabytes(bytes) { return (bytes / 1048576).toFixed(bytes < 10485760 ? 1 : 0); }
  function uuid() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
    var b = new Uint8Array(16);
    window.crypto.getRandomValues(b);
    b[6] = (b[6] & 0x0f) | 0x40;
    b[8] = (b[8] & 0x3f) | 0x80;
    var h = Array.prototype.map.call(b, function (x) { return (x + 256).toString(16).slice(1); }).join('');
    return h.slice(0, 8) + '-' + h.slice(8, 12) + '-' + h.slice(12, 16) + '-' + h.slice(16, 20) + '-' + h.slice(20);
  }

  form.addEventListener('submit', function (event) {
    event.preventDefault();
    var file = input.files && input.files[0];
    if (!file) { say('Choose a video file first.'); return; }
    var url = form.getAttribute('data-chunk-url');
    var chunkBytes = parseInt(form.getAttribute('data-chunk-bytes'), 10);
    var maxBytes = parseInt(form.getAttribute('data-max-bytes'), 10);
    if (file.size > maxBytes) { say('The video is too large: the limit is ' + Math.round(maxBytes / 1048576) + ' MB. Export it at 720p or shorten it, and try again.'); return; }
    var total = Math.max(1, Math.ceil(file.size / chunkBytes));
    var id = uuid();
    button.disabled = true;
    bar.hidden = false;

    function send(index, attempt) {
      var body = new FormData();
      body.append('upload_id', id);
      body.append('index', String(index));
      body.append('total', String(total));
      body.append('size', String(file.size));
      body.append('name', file.name);
      body.append('title', title ? title.value : '');
      body.append('chunk', file.slice(index * chunkBytes, Math.min(file.size, (index + 1) * chunkBytes)), 'part');
      var sent = Math.min(file.size, index * chunkBytes);
      bar.value = Math.floor(sent * 100 / file.size);
      say(index === total - 1 ? 'Checking the video (format and virus scan)… Please keep this page open.'
        : 'Uploading the video… ' + bar.value + '% (' + megabytes(sent) + ' of ' + megabytes(file.size) + ' MB). Please keep this page open.');
      return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': token }, body: body })
        .then(function (response) {
          return response.json().catch(function () { return {}; }).then(function (data) {
            if (response.ok) return data;
            if (response.status === 419) throw new Error('Your session has expired. Reload the page (sign in again if asked), then try again.');
            if (response.status === 422 || response.status === 403 || response.status === 413) throw new Error(data.message || 'The video could not be uploaded.');
            var e = new Error('retry'); e.retry = true; throw e;
          });
        }, function () { var e = new Error('retry'); e.retry = true; throw e; })
        .catch(function (error) {
          if (!error.retry) throw error;
          if (attempt >= 4) throw new Error('The upload stopped because of a connection problem. Check your internet connection, then try again.');
          say('Connection problem. Trying again in a moment… Please keep this page open.');
          return wait(2000 * attempt).then(function () { return send(index, attempt + 1); });
        })
        .then(function (data) { return index + 1 < total ? send(index + 1, 1) : data; });
    }

    send(0, 1).then(function (data) {
      bar.value = 100;
      say(data.message || 'Video uploaded.');
      window.location.assign(data.url);
    }).catch(function (error) {
      button.disabled = false;
      bar.hidden = true;
      say(error.message);
      status.setAttribute('tabindex', '-1');
      status.focus();
    });
  });
})();

/*
 * "Post a video" (Admin\VideoLinkController): when a link is pasted or typed, ask the server for the video's title
 * and caption (oEmbed, or the TikTok page) and fill in the headline if it is still empty or holds only a link, and the
 * short text (a TikTok caption) if it is still empty. Without JavaScript the
 * "Fill in from the link" button does the same with a page reload.
 * Saving can take a while (the server opens short links and copies the video's picture): after the first press every
 * button is disabled and a message asks to keep the page open, so a second tap cannot post the video twice (the
 * server refuses a repeat as well).
 */
(function () {
  var form = document.querySelector('[data-video-link-form]');
  if (!form) return;
  var input = form.querySelector('[data-video-link-url]');
  var title = form.querySelector('[data-video-link-title]');
  var text = form.querySelector('[data-video-link-text]');
  var status = form.querySelector('[data-video-link-status]');
  var token = (document.querySelector('meta[name="csrf-token"]') || {}).content;
  var last = '';
  if (!input || !title || !status) return;

  // The live region stays in the page; the message is a paragraph inside it, so screen readers announce it.
  function say(text) {
    status.replaceChildren();
    if (!text) return;
    var p = document.createElement('p');
    p.className = 'notice';
    p.textContent = text;
    status.appendChild(p);
  }

  // The same test as the server's: one word that is a web address is not a headline.
  function onlyALink(value) {
    value = value.trim();
    // site.example/page is an address; "4.5/5" or "₦1.2k/litre" is not (the last dotted part must be letters).
    return value !== '' && !/\s/.test(value) && /^(?:[a-z][a-z0-9+.-]*:\/\/|www\.|(?:[\p{L}\p{N}-]+\.)+\p{L}{2,}\/)/iu.test(value);
  }

  var busy = false;
  form.addEventListener('submit', function (event) {
    if (busy) { event.preventDefault(); return; }
    busy = true;
    var submitter = event.submitter;
    // Disabled a moment later, once the browser has taken the pressed button's value ("publish", "review"...) into
    // what it sends: a button disabled before that would not be sent.
    window.setTimeout(function () { form.querySelectorAll('button').forEach(function (b) { b.disabled = true; }); }, 0);
    say(submitter && submitter.value === 'lookup' ? 'Looking up the video… keep this page open.' : 'Saving… this can take a few seconds. Keep this page open.');
  });

  // Coming back with the browser's Back button must not leave the form locked.
  window.addEventListener('pageshow', function () {
    if (!busy) return;
    busy = false;
    form.querySelectorAll('button').forEach(function (b) { b.disabled = false; });
    say('');
  });

  function lookUp() {
    var url = input.value.trim();
    if (busy || !url || url === last) return;
    last = url;
    say('Looking up the video…');
    var body = new FormData();
    body.append('video_url', url);
    fetch(form.getAttribute('data-lookup-url'), { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': token }, body: body })
      .then(function (response) { return response.json().catch(function () { return {}; }); })
      .then(function (data) {
        if (busy || input.value.trim() !== url) return;
        if (!data || !data.ok) {
          say((data && (data.message || (data.errors && data.errors.video_url && data.errors.video_url[0]))) || 'This link could not be checked. You can still type a headline and save.');
          return;
        }
        if (data.title && (!title.value.trim() || onlyALink(title.value))) title.value = data.title;
        if (data.text && text && !text.value.trim()) text.value = data.text;
        say(data.title
          ? 'Found the ' + data.platform + ' video' + (data.author ? ' by ' + data.author : '') + '. Check the headline, then publish or save.'
          : 'This is a ' + data.platform + ' video, but its title could not be read. Type a headline.');
      })
      .catch(function () { if (!busy) say('This link could not be checked just now. You can still type a headline and save.'); });
  }

  input.addEventListener('paste', function () { window.setTimeout(lookUp, 0); });
  input.addEventListener('change', lookUp);
})();

/*
 * The file buyers get (shop product form). It is sent in small parts as soon as it is chosen (App\Services\Media\
 * ChunkedUpload); the last answer is a code the form saves with the product. The Save button waits for it.
 */
(function () {
  if (!window.fetch || !window.FormData || !window.Promise) return;
  document.querySelectorAll('[data-file-upload]').forEach(function (box) {
  var form = box.closest('form');
  var input = box.querySelector('input[type=file]');
  var code = box.querySelector('input[type=hidden]');
  var bar = box.querySelector('progress');
  var status = box.querySelector('[data-status]');
  var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content;
  var size = parseInt(box.getAttribute('data-chunk-bytes'), 10);
  var max = parseInt(box.getAttribute('data-max-bytes'), 10);

  function busy(on) {
    holdSave(form, on);
    input.disabled = on;
    bar.hidden = !on;
  }
  function id() {
    if (window.crypto.randomUUID) return window.crypto.randomUUID();
    return '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, function (c) {
      return (c ^ window.crypto.getRandomValues(new Uint8Array(1))[0] & 15 >> c / 4).toString(16);
    });
  }

  input.addEventListener('change', function () {
    var file = input.files[0];
    if (!file) return;
    if (file.size > max) {
      input.value = '';
      status.textContent = 'This file is too large. The limit is ' + Math.round(max / 1048576) + ' MB.';
      return;
    }
    var upload = id();
    var total = Math.max(1, Math.ceil(file.size / size));
    busy(true);

    function send(index, attempt) {
      bar.value = Math.floor(index * 100 / total);
      status.textContent = index === total - 1 ? 'Checking the file. Keep this page open.' : 'Uploading: ' + bar.value + '%. Keep this page open.';
      var body = new FormData();
      body.append('upload_id', upload);
      body.append('index', String(index));
      body.append('total', String(total));
      body.append('size', String(file.size));
      body.append('name', file.name);
      body.append('chunk', file.slice(index * size, Math.min(file.size, (index + 1) * size)), 'part');
      return fetch(box.getAttribute('data-url'), { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }, body: body })
        .then(function (r) {
          return r.json().catch(function () { return {}; }).then(function (data) {
            if (r.ok) return data;
            var error = new Error(r.status === 419 ? 'You were signed out. Reload the page and try again.' : data.message || 'The file could not be uploaded.');
            error.final = r.status < 500 && r.status !== 429;
            throw error;
          });
        })
        .catch(function (error) {
          if (error.final || attempt >= 4) throw error.final ? error : new Error('The upload stopped. Check your internet connection and choose the file again.');
          return new Promise(function (resolve) { setTimeout(resolve, 2000 * attempt); }).then(function () { return send(index, attempt + 1); });
        })
        .then(function (data) { return attempt === 1 && index + 1 < total ? send(index + 1, 1) : data; });
    }

    send(0, 1).then(function (data) {
      code.value = data.token;
      status.textContent = file.name + ' is uploaded. Press Save to keep it.';
    }).catch(function (error) {
      status.textContent = error.message;
    }).then(function () {
      input.value = '';
      busy(false);
    });
  });
  });
})();

/**
 * Product pictures: photos straight from a phone are made smaller before they are sent, so several fit in one save.
 * A picture this browser cannot read is sent as it is; the server checks every picture anyway.
 */
(function () {
  if (!window.createImageBitmap || !window.DataTransfer) return;
  document.querySelectorAll('input[type=file][data-shrink]').forEach(function (input) {
    input.addEventListener('change', function () {
      var file = input.files[0];
      if (!file || file.size < 1500000) return;
      holdSave(input.form, true);
      input.disabled = true;
      createImageBitmap(file, { imageOrientation: 'from-image' }).then(function (image) {
        var scale = Math.min(1, 2000 / Math.max(image.width, image.height));
        var canvas = document.createElement('canvas');
        canvas.width = Math.round(image.width * scale);
        canvas.height = Math.round(image.height * scale);
        var pen = canvas.getContext('2d');
        pen.fillStyle = '#fff';
        pen.fillRect(0, 0, canvas.width, canvas.height);
        pen.drawImage(image, 0, 0, canvas.width, canvas.height);
        return new Promise(function (resolve) { canvas.toBlob(resolve, 'image/jpeg', 0.9); });
      }).then(function (blob) {
        if (!blob || blob.size >= file.size || input.files[0] !== file) return;
        var kept = new DataTransfer();
        kept.items.add(new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }));
        input.files = kept.files;
      }).catch(function () { /* sent as it is */ }).then(function () {
        input.disabled = false;
        holdSave(input.form, false);
      });
    });
  });
})();

/** The buttons of a form wait until everything that is still uploading or being made smaller is ready. */
function holdSave(form, on) {
  form.waitingFor = Math.max(0, (form.waitingFor || 0) + (on ? 1 : -1));
  form.querySelectorAll('button').forEach(function (b) { b.disabled = form.waitingFor > 0; });
}

document.querySelectorAll('[data-print]').forEach(function (button) {
  button.hidden = false;
  button.addEventListener('click', function () { window.print(); });
});

/** Two quick presses on Save send a form once. The browser's Back button gives a working form again. */
document.querySelectorAll('form[data-once]').forEach(function (form) {
  form.addEventListener('submit', function (event) {
    if (form.sent) event.preventDefault();
    form.sent = true;
  });
  window.addEventListener('pageshow', function () { form.sent = false; });
});
