/*
 * Service worker of The Naija Mirror. Its only job: when a public page cannot be loaded because there is no
 * connection, show /offline.html instead of the browser's error screen. site.js registers it on public pages.
 *
 * It keeps only the files listed in FILES. It never keeps or serves a story, a list, or anything about a reader:
 * every page comes from the network, exactly as without this file. Sign-in, reader, preview and staff pages, and
 * every form sent, are left to the browser (PRIVATE; site.js has the same list, OfflinePageTest checks both).
 *
 * After a change to one of the FILES, raise VERSION: the new copies are fetched and the old ones deleted. The cookie page
 * names the store (resources/views/pages/cookies.blade.php), so change it there too.
 * To switch it off for every reader: deploy/service-worker/sw-off.js says how.
 */
var VERSION = 'v1';
var PREFIX = 'mirror-offline-';
var CACHE = PREFIX + VERSION;
var PAGE = '/offline.html';
// The "?offline" addresses are used by the offline page alone, so no other page is ever given a kept file.
var FILES = [PAGE, '/assets/offline.css?offline', '/assets/theme-init.js?offline'];
var PRIVATE = /^\/(admin|advertiser|login|logout|confirm-password|invitations|reader|membership|newsletter|preview|complaints|cart|studio|partners|wholesale|storytellers\/tell-us-your-story|shop\/(?:order|pay|paid|practice|download|file|reminder|withdraw|ticket|back-in-stock|[a-z0-9-]+\/design))(\/|$)/i;

self.addEventListener('install', function (event) {
  event.waitUntil(caches.open(CACHE).then(function (cache) {
    // Fresh copies past the browser's own cache, and without cookies.
    return cache.addAll(FILES.map(function (file) { return new Request(file, { cache: 'reload', credentials: 'omit' }); }));
  }).then(function () { return self.skipWaiting(); }));
});

self.addEventListener('activate', function (event) {
  event.waitUntil(caches.keys().then(function (names) {
    return Promise.all(names.filter(function (name) { return name.indexOf(PREFIX) === 0 && name !== CACHE; })
      .map(function (name) { return caches.delete(name); }));
  }));
});

function kept(file) {
  return caches.open(CACHE).then(function (cache) { return cache.match(file, { ignoreVary: true }); });
}

self.addEventListener('fetch', function (event) {
  var request = event.request;
  var url = new URL(request.url);
  if (request.method !== 'GET' || url.origin !== self.location.origin) return;

  if (request.mode === 'navigate') {
    if (PRIVATE.test(url.pathname)) return;
    event.respondWith(fetch(request).catch(function () {
      return kept(PAGE).then(function (page) { return page || Response.error(); });
    }));
    return;
  }

  var file = url.pathname + url.search;
  if (FILES.indexOf(file) > 0) {
    event.respondWith(kept(file).then(function (copy) { return copy || fetch(request); }));
  }
});
