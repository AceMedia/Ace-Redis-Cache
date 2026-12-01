/** Measure an anonymous public document in fresh Chromium contexts. */
'use strict';
const { chromium, devices } = require('playwright');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');

const digest = value => crypto.createHash('sha256').update(value).digest('hex');
const viewports = [{width:390, height:844}, {width:1365, height:768}];

async function sample(browser, url, viewport) {
  const device = viewport.width < 600 ? devices['Pixel 7'] : {};
  const context = await browser.newContext({...device, viewport, serviceWorkers:'block', acceptDownloads:false});
  try {
    const page = await context.newPage();
    await context.route('**/*', route => ['GET', 'HEAD'].includes(route.request().method()) ? route.continue() : route.abort());
    await page.addInitScript(() => {
      window.arcLcp = null;
      new PerformanceObserver(list => {
        for (const entry of list.getEntries()) {
          const img = entry.element;
          const fields = ['src', 'srcset', 'sizes', 'id', 'class'];
          const image = img instanceof HTMLImageElement && img.currentSrc && !img.hasAttribute('data-src') && !img.hasAttribute('data-srcset')
            && !/^\s*auto(?:\s*,|\s*$)/i.test(img.sizes)
            && ![...(img.closest('picture')?.querySelectorAll('source') || [])].some(source => /^\s*auto(?:\s*,|\s*$)/i.test(source.sizes));
          window.arcLcp = {tag:img?.tagName || null, ms:Math.round(entry.startTime),
            attributes:image ? fields.map(name => img.getAttribute(name) || '') : null,
            currentSrc:image ? img.currentSrc : null, priority:image ? img.fetchPriority : null,
            loading:image ? img.loading : null};
        }
      }).observe({type:'largest-contentful-paint', buffered:true});
    });
    const response = await page.goto(url, {waitUntil:'domcontentloaded',timeout:45000});
    if (!response || response.status() !== 200 || page.url() !== url) throw new Error('Use the final URL of a public HTTP 200 page.');
    await page.waitForLoadState('load', {timeout:45000});
    // Use a bounded observation window for late, above-the-fold rendering.
    await page.waitForTimeout(2500);
    const result = await page.evaluate(() => {
      const result = window.arcLcp;
      if (!result?.attributes) return result;
      const candidates = [...document.images].filter(image => ['src', 'srcset', 'sizes', 'id', 'class']
        .every((field, i) => (image.getAttribute(field) || '') === result.attributes[i]));
      const preloads = [...document.querySelectorAll('link[rel~="preload"][as="image"]')];
      const conflict = candidates.length !== 1 || [...document.images].some(image => image !== candidates[0] && image.fetchPriority === 'high');
      return {...result, conflict, alreadyPreloaded:preloads.length > 0,
        downloads:performance.getEntriesByName(result.currentSrc, 'resource').length};
    });
    if (!result) return {viewport, tag:null, image:null};
    const {attributes, ...summary} = result;
    return {viewport, ...summary, image:attributes ? digest(attributes.join('\0')) : null};
  } finally { await context.close(); }
}

function profileFor(url, samples) {
  const image = samples[0]?.image;
  if (samples.length !== 6 || !image || samples.some(s => s.image !== image || s.conflict || s.alreadyPreloaded || s.downloads !== 1)
      || samples.every(s => s.priority === 'high' && s.loading !== 'lazy')) return null;
  return {format:1, url, image, measured:Math.floor(Date.now() / 1000)};
}

async function main() {
  const [input, directory] = process.argv.slice(2);
  const url = new URL(input);
  if (url.protocol !== 'https:' || url.username || url.password || url.search || url.hash) throw new Error('Supply a plain, public HTTPS URL.');
  const browser = await chromium.launch(process.env.CHROMIUM_PATH ? {executablePath:process.env.CHROMIUM_PATH} : {});
  try {
    const samples = [];
    for (let run = 0; run < 3; run++) {
      for (const viewport of viewports) samples.push(await sample(browser, url.href, viewport));
    }
    const profile = profileFor(url.href, samples);
    if (directory) {
      fs.mkdirSync(directory, {recursive:true});
      const destination = path.join(directory, digest(url.href) + '.json');
      const temporary = destination + '.' + crypto.randomUUID() + '.tmp';
      try {
        // A new ineligible measurement retires an older profile for this exact URL.
        fs.writeFileSync(temporary, JSON.stringify(profile || {format:1, url:url.href, image:null}), {flag:'wx'});
        fs.renameSync(temporary, destination);
      } finally { if (fs.existsSync(temporary)) fs.unlinkSync(temporary); }
    }
    console.log(JSON.stringify({url:url.href, browser:browser.version(), profile, samples}, null, 2));
  } finally { await browser.close(); }
}
if (require.main === module) main().catch(error => { console.error(error.message); process.exitCode = 1; });
module.exports = {sample, profileFor};
