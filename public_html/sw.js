const CACHE_NAME = 'sfv-static-v2';
const STATIC_ASSETS = [
  './manifest.webmanifest',
  './assets/sfv-logo-c.png',
  './assets/icon-192.png',
  './assets/icon-512.png'
];

const OFFLINE_HTML = `<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Offline · SFV TSV Hungen</title>
<style>
  *{box-sizing:border-box}
  body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;background:#f3f6fa;color:#0e131a;font:16px/1.55 system-ui,-apple-system,sans-serif}
  .card{max-width:400px;width:100%;background:#fff;border:1px solid #dfe5ee;border-radius:22px;padding:30px 26px;text-align:center;box-shadow:0 16px 40px -18px rgba(0,0,0,.18)}
  .dot{width:54px;height:54px;border-radius:50%;background:#e8f1fc;color:#0d4ea6;display:grid;place-items:center;font-size:26px;margin:0 auto 14px}
  h1{margin:0 0 8px;font-size:22px;color:#0d4ea6}
  p{margin:0 0 20px;color:#525d6b;font-size:14.5px}
  button{min-height:46px;padding:0 24px;border:0;border-radius:999px;background:#0d4ea6;color:#fff;font:700 15px system-ui,sans-serif;cursor:pointer}
  button:active{transform:scale(.97)}
</style>
</head>
<body>
  <main class="card">
    <div class="dot">📡</div>
    <h1>Gerade offline</h1>
    <p>Der <strong>Sportförderverein TSV 1848 Hungen e.V.</strong> ist aktuell ohne Internetverbindung nicht erreichbar. Bitte prüfe dein Netz und versuche es erneut.</p>
    <button type="button" onclick="location.reload()">Erneut versuchen</button>
  </main>
</body>
</html>`;

self.addEventListener('install', event => {
  event.waitUntil(
    caches.open(CACHE_NAME).then(cache =>
      Promise.allSettled(STATIC_ASSETS.map(url => cache.add(url)))
    )
  );
  self.skipWaiting();
});

self.addEventListener('activate', event => {
  event.waitUntil(
    caches.keys().then(keys =>
      Promise.all(keys.filter(k => k.startsWith('sfv-static-') && k !== CACHE_NAME).map(k => caches.delete(k)))
    )
  );
  self.clients.claim();
});

self.addEventListener('fetch', event => {
  const req = event.request;
  if (req.method !== 'GET') return;

  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;
  if (url.pathname.includes('/api/') || url.pathname.includes('/uploads/')) return;

  if (req.mode === 'navigate') {
    event.respondWith(
      fetch(req).catch(() =>
        new Response(OFFLINE_HTML, {
          status: 503,
          headers: { 'Content-Type': 'text/html; charset=UTF-8' }
        })
      )
    );
    return;
  }

  if (url.pathname.endsWith('.webmanifest')) {
    event.respondWith(
      fetch(req).then(res => {
        if (res && res.ok) {
          const copy = res.clone();
          caches.open(CACHE_NAME).then(cache => cache.put(req, copy));
        }
        return res;
      }).catch(() => caches.match(req))
    );
    return;
  }

  if (url.pathname.includes('/assets/')) {
    event.respondWith(
      caches.match(req).then(cached => {
        if (cached) return cached;
        return fetch(req).then(res => {
          if (res && res.ok) {
            const copy = res.clone();
            caches.open(CACHE_NAME).then(cache => cache.put(req, copy));
          }
          return res;
        });
      })
    );
  }
});
