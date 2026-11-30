'use strict';
const http = require('node:http');
const { mkdtemp, rm } = require('node:fs/promises');
const { tmpdir } = require('node:os');
const { join } = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const origin = 'http://127.0.0.1:19319';
const pathFor = name => '/arc-bench-' + name + '/';
const pairs = Number(process.argv[2] || 5);
if (!Number.isInteger(pairs) || pairs < 1 || pairs > 100) throw Error('Choose 1 to 100 pairs per outcome.');
let trial;
const rows = [];
let browserVersion;
const server = http.createServer((request, response) => {
    const current = trial;
    const path = new URL(request.url, origin).pathname;
    const upstream = http.request({
        hostname: '127.0.0.1', port: 19320, path: request.url, method: request.method,
        headers: { ...request.headers, host: '127.0.0.1:19319', 'x-arc-bench-arm': current.arm },
    }, incoming => {
        const entry = { path, purpose: request.headers['sec-purpose'] || 'navigation', bytes: 0, status: incoming.statusCode, done: false };
        current.responses.push(entry);
        incoming.on('data', data => { entry.bytes += data.length; });
        incoming.once('end', () => { entry.done = true; });
        response.writeHead(incoming.statusCode, incoming.headers);
        incoming.pipe(response);
    });
    upstream.on('error', err => { response.destroy(err); });
    request.pipe(upstream);
});
async function runTrial(arm, destination, pair) {
    trial = { arm, responses: [] };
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
        const eager = rules.filter(r => r.eagerness === 'eager' && JSON.stringify(r.where).includes('/arc-bench-predicted/'));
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
        const prefetched = destinations.filter(r => r.purpose.includes('prefetch'));
        const unused = prefetched.filter(r =>
            r.path !== pathFor(destination) || metrics.delivery !== 'navigational-prefetch');
        const destinationBodyBytes = destinations.reduce((sum, r) => sum + r.bytes, 0);
        const unusedPrefetchBodyBytes = unused.reduce((sum, r) => sum + r.bytes, 0);
        return { pair, arm, destination, ...metrics, prefetched: prefetched.length,
            destinationBodyBytes, unusedPrefetchBodyBytes,
            destinationResponses: destinations };
    } finally {
        if (context) await context.close();
        await rm(profile, { recursive: true, force: true });
    }
}
const median = values => {
    const v = [...values].sort((a, b) => a-b), mid = Math.floor(v.length / 2);
    return v.length % 2 ? v[mid] : (v[mid - 1] + v[mid]) / 2;
};
(async () => {
    await new Promise((resolve, reject) => server.once('error', reject).listen(19319, '127.0.0.1', resolve));
    try {
        for (let pair = 0; pair < pairs; pair++) {
            for (const destination of pair % 2 ? ['alternative','predicted'] : ['predicted','alternative']) {
                for (const arm of pair % 2 ? ['treatment','control'] : ['control','treatment']) {
                    rows.push(await runTrial(arm, destination, pair + 1));
                }
            }
        }
        const summaries = [];
        for (const destination of ['predicted','alternative']) {
            const deltas = [];
            for (let pair = 1; pair <= pairs; pair++) {
                const pick = arm => rows.find(r => r.arm === arm && r.destination === destination && r.pair === pair);
                const c = pick('control'), t = pick('treatment');
                deltas.push([t.ttfbMs-c.ttfbMs,t.loadMs-c.loadMs,t.destinationBodyBytes-c.destinationBodyBytes]);
            }
            summaries.push({destination, medianPairedTtfbDeltaMs:median(deltas.map(v => v[0])),
                medianPairedLoadDeltaMs:median(deltas.map(v => v[1])), medianPairedBodyDeltaBytes:median(deltas.map(v => v[2]))});
        }
        console.log(JSON.stringify({browserVersion, pairsPerOutcome:pairs, dwellMs:1200, summaries, rows}, null, 2));
    } finally { server.close(); }
})().catch(e => { console.error(e); process.exitCode = 1; });
