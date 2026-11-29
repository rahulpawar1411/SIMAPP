/* ReeferON DF — lightweight shell cache (PWA). Login/API always network-first. */
const CACHE = 'reeferon-shell-v2-logo';
const SHELL = [
  './login.php',
  './manifest.webmanifest',
  './assets/css/app.css',
  './assets/js/app.js',
  './assets/js/pwa-install.js',
  './assets/img/logo.png',
  './assets/img/pwa-icon-192.png',
  './assets/img/pwa-icon-512.png',
  './assets/img/pwa-icon-512-maskable.png',
  './assets/img/apple-touch-icon.png',
  './assets/img/favicon.png'
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE).then((cache) => cache.addAll(SHELL).catch(() => undefined)).then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) =>
      Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k)))
    ).then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;

  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;

  // Never cache APIs / POST pages / health
  if (url.pathname.includes('/api/') || url.pathname.endsWith('/health.php')) {
    return;
  }

  // HTML / PHP — network first, fallback cache (offline login shell)
  if (req.mode === 'navigate' || url.pathname.endsWith('.php')) {
    event.respondWith(
      fetch(req)
        .then((res) => {
          const copy = res.clone();
          if (res.ok && url.pathname.endsWith('login.php')) {
            caches.open(CACHE).then((c) => c.put(req, copy)).catch(() => undefined);
          }
          return res;
        })
        .catch(() => caches.match(req).then((hit) => hit || caches.match('./login.php')))
    );
    return;
  }

  // Static assets — cache first
  if (url.pathname.includes('/assets/')) {
    event.respondWith(
      caches.match(req).then((hit) => {
        if (hit) return hit;
        return fetch(req).then((res) => {
          if (res.ok) {
            const copy = res.clone();
            caches.open(CACHE).then((c) => c.put(req, copy)).catch(() => undefined);
          }
          return res;
        });
      })
    );
  }
});
