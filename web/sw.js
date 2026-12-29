/* Gold Manager Service Worker — SIP-0136 */
const APP_VERSION = '2026.12.29-10';
const CACHE_STATIC  = 'gm-static-' + APP_VERSION;
const OFFLINE_URL   = '/offline.html';

const STATIC_ASSETS = [
  '/css/site.css',
  '/css/bootstrap-icons.css',
  '/img/icon-192.png',
  OFFLINE_URL,
];

/* Patterns that must NEVER be served from cache */
const BYPASS_PATTERNS = [
  /\/fixture\/events/,
  /\/fixture\/stream/,
  /\/site\/events/,
  /[?&]_pjax/,
];

/* ── install: cache static assets, do NOT skip waiting ─────────────────── */
self.addEventListener('install', e => {
  e.waitUntil(
    caches.open(CACHE_STATIC).then(c => Promise.all(
      STATIC_ASSETS.map(url => fetch(url).then(response => {
        if (!response.ok) return null;
        return c.put(url, response);
      }).catch(() => null))
    ))
  );
  /* intentionally no skipWaiting() — UI controls the update timing */
});

/* ── activate: delete old caches, claim clients ────────────────────────── */
self.addEventListener('activate', e => {
  e.waitUntil(
    caches.keys().then(keys =>
      Promise.all(
        keys.filter(k => k !== CACHE_STATIC).map(k => caches.delete(k))
      )
    ).then(() => self.clients.claim())
  );
});

/* ── message: controlled skipWaiting from UI banner ────────────────────── */
self.addEventListener('message', e => {
  if (e.data && e.data.action === 'skipWaiting') {
    self.skipWaiting();
  }
});

/* ── fetch strategy ─────────────────────────────────────────────────────── */
self.addEventListener('fetch', e => {
  const req = e.request;
  const url = new URL(req.url);

  /* Never intercept non-GET, cross-origin, or bypass patterns */
  if (req.method !== 'GET') return;
  if (url.origin !== self.location.origin) return;
  if (BYPASS_PATTERNS.some(p => p.test(url.pathname + url.search))) return;

  /* Static assets: cache-first */
  if (/\.(css|js|svg|png|ico|woff2?|ttf|eot)(\?.*)?$/.test(url.pathname)) {
    e.respondWith(
      caches.match(req).then(cached => cached || fetch(req).then(res => {
        if (res.ok) {
          const toCache = res.clone();
          caches.open(CACHE_STATIC).then(c => c.put(req, toCache));
        }
        return res;
      }))
    );
    return;
  }

  /* HTML pages: network-first with offline fallback */
  if (req.headers.get('accept') && req.headers.get('accept').includes('text/html')) {
    e.respondWith(
      fetch(req).catch(() =>
        caches.match(OFFLINE_URL).then(r => r || new Response('Offline', { status: 503 }))
      )
    );
    return;
  }

  /* Everything else (JSON API, etc.): network-only */
});
