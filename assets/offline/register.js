/* One registration per public site. A pre-existing web app keeps its scope and manifest. */
(() => {
    const home = document.currentScript && new URL(document.currentScript.src).searchParams.get('arc_home');
    if (!home || !window.isSecureContext || !('serviceWorker' in navigator)) return;
    const scope = new URL(home);
    if (scope.origin !== location.origin) return;
    const endpoint = name => {
        const url = new URL(scope);
        url.searchParams.set('aceredis_offline', name);
        return url.href;
    };
    const otherManifest = () => document.querySelector('link[rel~="manifest"]:not([data-arc-offline])');
    function isOurs(reg) {
        const workers = [reg.active, reg.waiting, reg.installing].filter(Boolean);
        return reg.scope === scope.href && workers.length > 0 && workers.every(worker => worker.scriptURL === endpoint('worker'));
    }
    async function yieldToProvider() {
        document.querySelector('link[data-arc-offline]')?.remove();
        const current = await navigator.serviceWorker.getRegistration(scope.href);
        if (current && isOurs(current)) {
            const worker = current.active || current.waiting || current.installing;
            worker.postMessage('arc-offline-retire');
        }
    }
    async function register() {
        const registrations = await navigator.serviceWorker.getRegistrations();
        const local = registrations.find(isOurs);
        const overlaps = reg => scope.href.startsWith(reg.scope) || reg.scope.startsWith(scope.href);
        if (registrations.some(reg => !isOurs(reg) && overlaps(reg)) || otherManifest()) {
            await yieldToProvider();
            return;
        }
        const response = await fetch(endpoint('state'), {method: 'HEAD', credentials: 'same-origin', cache: 'no-store', redirect: 'error'});
        if (response.headers.get('X-Ace-Offline') !== 'guest') return;
        if (!local) {
            // An existing site's startup scripts can register while our state request is in flight.
            const latest = await navigator.serviceWorker.getRegistrations();
            if (otherManifest() || latest.some(reg => !isOurs(reg) && overlaps(reg))) return;
            if (!latest.some(isOurs)) await navigator.serviceWorker.register(endpoint('worker'), {scope: scope.href, updateViaCache: 'none'});
        }
        if (otherManifest()) { await yieldToProvider(); return; }
        if (!document.querySelector('link[data-arc-offline]')) {
            const link = document.createElement('link');
            link.rel = 'manifest';
            link.href = endpoint('manifest');
            link.dataset.arcOffline = '';
            document.head.append(link);
        }
        const observer = new MutationObserver(() => {
            if (otherManifest()) {
                observer.disconnect();
                yieldToProvider().catch(() => {});
            }
        });
        observer.observe(document.head, {childList: true, subtree: true, attributes: true, attributeFilter: ['rel']});
        window.addEventListener('pagehide', () => observer.disconnect(), {once: true});
    }
    const start = () => register().catch(() => {});
    if (document.readyState === 'complete') start();
    else window.addEventListener('load', start, {once: true});
})();
