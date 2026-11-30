/* ARC_OFFLINE is added by WordPress. Each cache belongs to one site's complete scope. */
const scope = self.registration.scope;
const prefix = 'aceredis-offline:' + encodeURIComponent(scope) + ':';
const current = prefix + ARC_OFFLINE.version;
const home = new URL(ARC_OFFLINE.home);
const endpoint = name => {
    const url = new URL(home);
    url.searchParams.set('aceredis_offline', name);
    return url.href;
};
let retired = false;
let installTask = Promise.resolve();
let lastCheck = 0;
async function clean(keep) {
    const names = await caches.keys();
    await Promise.all(names.filter(name => name.startsWith(prefix) && name !== keep).map(name => caches.delete(name)));
}
async function retire() {
    retired = true;
    await installTask.catch(() => {});
    await clean(null);
    const mine = [self.registration.installing, self.registration.waiting, self.registration.active].filter(Boolean)
        .every(worker => worker.scriptURL === endpoint('worker'));
    if (mine) await self.registration.unregister();
}
self.addEventListener('install', event => {
    installTask = (async () => {
        if (ARC_OFFLINE.enabled) {
            const cache = await caches.open(current);
            await cache.put(endpoint('screen'), new Response(ARC_OFFLINE.screen, {headers: {
                'Content-Type': 'text/html; charset=utf-8', 'X-Robots-Tag': 'noindex',
                'Content-Security-Policy': "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'"
            }}));
            await cache.put(endpoint('icon'), new Response(ARC_OFFLINE.icon, {headers: {'Content-Type': 'image/svg+xml'}}));
        }
        await self.skipWaiting();
    })();
    event.waitUntil(installTask);
});
self.addEventListener('activate', event => {
    event.waitUntil((async () => {
        if (!ARC_OFFLINE.enabled) return retire();
        await clean(current);
        await self.clients.claim();
    })());
});
self.addEventListener('message', event => {
    if (event.data === 'arc-offline-retire' && event.source && new URL(event.source.url).origin === home.origin) {
        event.waitUntil(retire());
    }
});
async function checkStatus() {
    if (Date.now() - lastCheck < 3600000) return;
    lastCheck = Date.now();
    try {
        const response = await fetch(endpoint('state'), {method: 'HEAD', cache: 'no-store', credentials: 'same-origin', redirect: 'manual'});
        const state = response.headers.get('X-Ace-Offline');
        // Deactivation/removal makes this route an ordinary WordPress response.
        if (state === 'disabled' || response.type === 'opaqueredirect' ||
            (!state && (response.ok || [401, 403, 404, 410].includes(response.status)))) await retire();
    } catch (_) { /* A network outage is the reason the fallback exists. */ }
}
self.addEventListener('fetch', event => {
    const request = event.request;
    if (retired || !ARC_OFFLINE.enabled || request.method !== 'GET' || request.headers.has('Authorization')) return;
    const url = new URL(request.url);
    // An exact allowlist keeps admin, account, cart, drafts, API, query strings and all other paths on the network.
    if (url.href === endpoint('icon')) {
        event.respondWith(caches.match(endpoint('icon'), {cacheName: current}).then(hit => hit || fetch(request)));
        return;
    }
    if (request.mode !== 'navigate' || url.href !== home.href) return;
    event.waitUntil(checkStatus());
    event.respondWith((async () => {
        try { return await fetch(request); }
        catch (error) {
            // The server issues this short-lived marker only to a guest and clears it when WordPress sets login cookies.
            if (retired || !self.cookieStore) throw error;
            const cookies = await self.cookieStore.getAll();
            if (!cookies.some(cookie => cookie.name === ARC_OFFLINE.cookie && cookie.value === '1')
                || cookies.some(cookie => /^(?:aceredis_offline_private$|wordpress_logged_in_|wp-postpass_|wp_woocommerce_session_|woocommerce_(?:items_in_cart|cart_hash))/.test(cookie.name))) throw error;
            const screen = await caches.match(endpoint('screen'), {cacheName: current});
            if (!screen) throw error;
            return screen;
        }
    })());
});
