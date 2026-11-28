// Keeps the Field work page and its scripts on the phone, so a canvasser or coordinator can open it
// where there is no signal. Only that page and the site's built files are kept; everything else goes
// straight to the network as usual. Signing in again clears the saved page.
const CACHE = 'field-v1';
const FIELD = /^\/(membership|coordinator)\/field\/?$/;

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(
    caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k)))).then(() => self.clients.claim()),
));

const fromNetwork = (request, timeoutMs) => new Promise((resolve, reject) => {
    const timer = setTimeout(() => reject(new Error('slow')), timeoutMs);
    fetch(request).then((r) => { clearTimeout(timer); resolve(r); }, (e) => { clearTimeout(timer); reject(e); });
});

self.addEventListener('fetch', (e) => {
    const request = e.request;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    // The sign-in page: whoever signs in next must not see someone else's saved page.
    if (request.mode === 'navigate' && url.pathname === '/login') {
        e.waitUntil(caches.delete(CACHE));
        return;
    }

    // The Field work page: fresh when there is signal (waiting up to 6 s on a weak one), saved copy otherwise.
    if (request.mode === 'navigate' && FIELD.test(url.pathname)) {
        e.respondWith((async () => {
            try {
                const response = await fromNetwork(request, 6000);
                if (response.ok && !response.redirected) {
                    const cache = await caches.open(CACHE);
                    await cache.put(url.pathname, response.clone());
                }
                return response;
            } catch {
                const saved = await caches.match(url.pathname);
                return saved || Response.error();
            }
        })());
        return;
    }

    // Built scripts and styles never change under the same name: keep them once, reuse them.
    if (url.pathname.startsWith('/build/')) {
        e.respondWith((async () => {
            const saved = await caches.match(request);
            if (saved) return saved;
            const response = await fetch(request);
            if (response.ok) (await caches.open(CACHE)).put(request, response.clone());
            return response;
        })());
    }
});
