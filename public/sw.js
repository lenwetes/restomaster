const CACHE_NAME = 'restomaster-cache-v3';
const STATIC_ASSETS = [
    '/favicon.svg',
    '/favicon.ico',
    '/manifest.json',
    '/js/pos-offline.js'
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME).then((cache) => {
            return cache.addAll(STATIC_ASSETS);
        }).then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) => {
            return Promise.all(
                keys.filter((key) => key !== CACHE_NAME).map((key) => caches.delete(key))
            );
        }).then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    // Only intercept GET requests
    if (event.request.method !== 'GET') {
        return;
    }

    const url = new URL(event.request.url);

    // Cache build assets (CSS, JS, fonts, images) and Google Fonts / Material Symbols for true offline POS
    const isFontAsset = url.origin === 'https://fonts.googleapis.com' || url.origin === 'https://fonts.gstatic.com';
    if (url.pathname.startsWith('/build/') || url.pathname.startsWith('/images/') || isFontAsset) {
        event.respondWith(
            caches.match(event.request).then((cachedResponse) => {
                if (cachedResponse) {
                    return cachedResponse;
                }
                return fetch(event.request).then((networkResponse) => {
                    if (networkResponse && networkResponse.status === 200) {
                        const responseToCache = networkResponse.clone();
                        caches.open(CACHE_NAME).then((cache) => {
                            cache.put(event.request, responseToCache);
                        });
                    }
                    return networkResponse;
                }).catch(() => caches.match(event.request));
            })
        );
        return;
    }

    // Network-first with cache fallback for standard navigation
    event.respondWith(
        fetch(event.request).catch(() => caches.match(event.request))
    );
});
