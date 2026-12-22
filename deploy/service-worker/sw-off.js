/*
 * Switches the service worker (public/sw.js) off for every reader. Not used while all is well.
 *
 * How to switch it off:
 *   1. Replace the whole content of public/sw.js with this file.
 *   2. In public/assets/site.js, delete the block that calls navigator.serviceWorker.register.
 *   3. Release as usual. Do not delete public/sw.js: browsers that have the old worker must be able to fetch this one.
 * A reader's browser picks it up on their next visit: it deletes the kept offline files, removes itself, and pages load
 * as they did before there was a service worker. Leave this file at /sw.js for good, or until a new worker replaces it.
 * Step 1 alone already stops the old worker; step 2 stops pages from registering it again.
 *
 * Rolling back to an image from before the worker does not remove the service worker: /sw.js then answers 404, and
 * browsers keep the worker they already have. If the worker itself is the fault, release these steps instead (or after
 * the rollback, on top of the older code).
 */
self.addEventListener('install', function () { self.skipWaiting(); });

self.addEventListener('activate', function (event) {
  event.waitUntil(caches.keys().then(function (names) {
    return Promise.all(names.filter(function (name) { return name.indexOf('mirror-offline-') === 0; })
      .map(function (name) { return caches.delete(name); }));
  }).then(function () { return self.registration.unregister(); }));
});
