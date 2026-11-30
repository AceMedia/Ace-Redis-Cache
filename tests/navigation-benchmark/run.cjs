'use strict';
const http = require('node:http');
const { mkdtemp, rm } = require('node:fs/promises');
const { tmpdir } = require('node:os');
const { join } = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const warm = process.argv.includes('--warm');
// ARC rejects pages containing local development-server asset references on non-standard ports.
const origin = warm ? 'http://127.0.0.1' : 'http://127.0.0.1:19319';
const sizes = warm ? ['small','large'] : ['default'];
const pathFor = (name, current = trial) => '/arc-bench-' +
    (warm ? current.size + '-' + current.arm + '-' : '') + name + '/';
const rttMs = warm ? 120 : 0;
const bytesPerSecond = warm ? 400000 : 0;
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
const isHit = header => /^HIT(?:$|[ (\-;])/.test(header || '');
const warmChecks = [];
const pairs = Number(process.argv[2] || 5);
if (!Number.isInteger(pairs) || pairs < 1 || pairs > 100) throw Error('Choose 1 to 100 pairs per outcome.');
let trial;
const rows = [];
let browserVersion;
const server = http.createServer((request, response) => {
    const current = trial;
    if (!current) { response.writeHead(503).end(); return; }
    const path = new URL(request.url, origin).pathname;
    const upstream = http.request({
        hostname: '127.0.0.1', port: 19320, path: request.url, method: request.method,
        headers: { ...request.headers, ...(warm ? { 'accept-encoding': 'identity' } : {}), host: new URL(origin).host, 'x-arc-bench-arm': current.arm },
    }, async incoming => {
        const entry = { path, purpose: request.headers['sec-purpose'] || 'navigation', bytes: 0, status: incoming.statusCode, done: false,
            cache: incoming.headers['x-acerediscache'] || '', early: incoming.headers['x-ace-early'] || '',
            encoding: incoming.headers['content-encoding'] || 'identity' };
        current.responses.push(entry);
        try {
            if (rttMs) await sleep(rttMs);
            response.writeHead(incoming.statusCode, incoming.headers);
            response.flushHeaders();
            for await (const chunk of incoming) {
                if (bytesPerSecond) await sleep(chunk.length * 1000 / bytesPerSecond);
                await new Promise((resolve, reject) => response.write(chunk, err => err ? reject(err) : resolve()));
                entry.bytes += chunk.length;
            }
            entry.done = true;
            response.end();
        } catch (error) { response.destroy(error); }
    });
    upstream.on('error', err => { response.destroy(err); });
    request.pipe(upstream);
});
async function runTrial(arm, destination, pair, size) {
    trial = { arm, size, responses: [] };
    const profile = await mkdtemp(join(tmpdir(), 'arc-nav-profile-'));
    let context;
    try {
        context = await chromium.launchPersistentContext(profile, {
            executablePath: process.env.CHROMIUM_PATH || undefined, headless: true,
            serviceWorkers: 'block', args: ['--no-proxy-server'],
        });
        browserVersion = context.browser().version();
        const page = context.pages()[0];
        const first = await page.goto(origin + pathFor('source'));
        assert.equal(first.status(), 200);
        const rules = await page.locator('script[type="speculationrules"]').evaluateAll(nodes =>
            nodes.flatMap(node => JSON.parse(node.textContent).prefetch || []));
        const eager = rules.filter(r => r.eagerness === 'eager' && JSON.stringify(r.where).includes(pathFor('predicted')));
        assert.equal(eager.length, arm === 'treatment' ? 1 : 0, 'Unexpected ARC rules for ' + arm);
        assert.ok(rules.some(r => r.eagerness === 'conservative'), 'Use the native conservative baseline.');
        // Hold pointer intent constant, including when the keyboard visitor chooses the alternative.
        await page.locator('#arc-predicted').hover();
        await page.waitForTimeout(1200);
        const link = page.locator('#arc-' + destination);
        await link.focus();
        await Promise.all([page.waitForURL(origin + pathFor(destination), { waitUntil: 'load' }), link.press('Enter')]);
        const metrics = await page.evaluate(() => {
            const n = performance.getEntriesByType('navigation')[0];
            return { ttfbMs: n.responseStart - n.startTime, loadMs: n.loadEventEnd - n.startTime, delivery: n.deliveryType };
        });
        assert.ok(metrics.loadMs > 0 && metrics.ttfbMs >= 0);
        const destinations = trial.responses.filter(r => [pathFor('predicted'), pathFor('alternative')].includes(r.path));
        assert.ok(destinations.length && destinations.every(r => r.done && r.bytes > 0 && r.status === 200), 'Incomplete destination responses.');
        const documents = trial.responses.filter(r => r.path === pathFor('source') || destinations.includes(r));
        if (warm) {
            assert.ok(documents.some(r => r.path === pathFor('source')), 'Missing source response.');
            for (const doc of documents) {
                assert.ok(isHit(doc.cache), 'Cold measured response: ' + JSON.stringify(doc));
                assert.equal(doc.encoding, 'identity', 'Expected identity-encoded document.');
            }
        }
        const prefetched = destinations.filter(r => r.purpose.includes('prefetch'));
        const unused = prefetched.filter(r =>
            r.path !== pathFor(destination) || metrics.delivery !== 'navigational-prefetch');
        const destinationBodyBytes = destinations.reduce((sum, r) => sum + r.bytes, 0);
        const unusedPrefetchBodyBytes = unused.reduce((sum, r) => sum + r.bytes, 0);
        return { pair, arm, destination, size, ...metrics, prefetched: prefetched.length,
            destinationBodyBytes, unusedPrefetchBodyBytes,
            destinationResponses: destinations, ...(warm ? { documents } : {}) };
    } finally {
        if (context) await context.close();
        await rm(profile, { recursive: true, force: true });
    }
}
async function warmAll() {
    for (const size of sizes) for (const arm of ['control','treatment']) {
        trial = { arm, size, responses: [] };
        for (const name of ['source','predicted','alternative']) {
            const path = pathFor(name);
            let verified = false;
            for (let attempt = 0; attempt < 4; attempt++) {
                const response = await fetch(origin + path, { redirect: 'error' });
                await response.arrayBuffer();
                assert.equal(response.status, 200);
                if (isHit(response.headers.get('x-acerediscache'))) {
                    warmChecks.push({ path, cache: response.headers.get('x-acerediscache') });
                    verified = true;
                    break;
                }
            }
            assert.ok(verified, 'WordPress failed to warm ' + path + ': ' + JSON.stringify(trial.responses.slice(-1)));
        }
    }
}
const median = values => {
    const v = [...values].sort((a, b) => a-b), mid = Math.floor(v.length / 2);
    return v.length % 2 ? v[mid] : (v[mid - 1] + v[mid]) / 2;
};
(async () => {
    await new Promise((resolve, reject) => server.once('error', reject).listen(warm ? 80 : 19319, '127.0.0.1', resolve));
    try {
        if (warm) await warmAll();
        for (let pair = 0; pair < pairs; pair++) {
            const destinations = pair % 2 ? ['alternative', 'predicted'] : ['predicted', 'alternative'];
            const arms = pair % 2 ? ['treatment', 'control'] : ['control', 'treatment'];
            for (const size of pair % 2 ? [...sizes].reverse() : sizes) {
                for (const destination of destinations) {
                    for (const arm of arms) {
                        rows.push(await runTrial(arm, destination, pair + 1, size));
                    }
                }
            }
        }
        const summaries = [];
        for (const size of sizes) {
            for (const destination of ['predicted', 'alternative']) {
                const deltas = [];
                for (let pair = 1; pair <= pairs; pair++) {
                    const pick = arm => rows.find(r => r.arm === arm && r.size === size && r.destination === destination && r.pair === pair);
                    const c = pick('control'), t = pick('treatment');
                    deltas.push([t.ttfbMs - c.ttfbMs, t.loadMs - c.loadMs, t.destinationBodyBytes - c.destinationBodyBytes]);
                }
                summaries.push({size, destination, medianPairedTtfbDeltaMs: median(deltas.map(v => v[0])),
                    medianPairedLoadDeltaMs: median(deltas.map(v => v[1])),
                    medianPairedBodyDeltaBytes: median(deltas.map(v => v[2]))});
            }
        }
        console.log(JSON.stringify({browserVersion, warm, rttMs, bytesPerSecondPerResponse:bytesPerSecond,warmChecks, pairsPerOutcome:pairs, dwellMs:1200, summaries, rows}, null, 2));
    } finally { server.close(); }
})().catch(e => { console.error(e); process.exitCode = 1; });
