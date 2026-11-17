/* Service worker sederhana: cache shell aplikasi & halaman agenda untuk dilihat saat offline. */
const CACHE = 'hh-shell-v1';
const SHELL = ['/offline.html', '/manifest.webmanifest'];

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k)))).then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET') return;
    const url = new URL(req.url);
    if (url.origin !== self.location.origin) return;

    // Aset build bernama-hash: cache-first.
    if (url.pathname.startsWith('/build/')) {
        event.respondWith(
            caches.match(req).then((hit) => hit || fetch(req).then((res) => {
                const copy = res.clone();
                caches.open(CACHE).then((c) => c.put(req, copy));
                return res;
            })),
        );
        return;
    }

    // Halaman agenda (dilihat offline): network-first, jatuh ke cache.
    if (req.mode === 'navigate') {
        const cacheable = url.pathname.startsWith('/calendar');
        event.respondWith(
            fetch(req).then((res) => {
                if (cacheable && res.ok) {
                    const copy = res.clone();
                    caches.open(CACHE).then((c) => c.put(req, copy));
                }
                return res;
            }).catch(() => caches.match(req).then((hit) => hit || caches.match('/offline.html'))),
        );
    }
});
