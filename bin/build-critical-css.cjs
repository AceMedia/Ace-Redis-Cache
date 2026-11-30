/**
 * Build one local, static guest document. This developer tool never runs in PHP.
 * Run with Node and Playwright installed in the build environment.
 */
'use strict';
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { chromium } = require('playwright');

const sha = bytes => crypto.createHash('sha256').update(bytes).digest('hex');
const limit = (condition, message) => { if (!condition) throw new Error(message); };

function readLocal(file, maxBytes) {
  const stat = fs.statSync(file);
  limit(stat.isFile() && stat.size <= maxBytes, 'Input is missing or too large: ' + file);
  const bytes = fs.readFileSync(file);
  const text = bytes.toString('utf8');
  limit(Buffer.from(text).equals(bytes), 'Only unchanged UTF-8 input is supported.');
  return text;
}

async function firstContentfulPaint(page) {
  return page.evaluate(() => {
    const existing = performance.getEntriesByName('first-contentful-paint', 'paint')[0];
    if (existing) return existing.startTime;
    if (!window.PerformanceObserver || !PerformanceObserver.supportedEntryTypes.includes('paint')) return null;
    return new Promise(resolve => {
      const observer = new PerformanceObserver(list => {
        const first = list.getEntriesByName('first-contentful-paint')[0];
        if (first) finish(first.startTime);
      });
      function finish(value) {
        observer.disconnect();
        clearTimeout(timer);
        resolve(value);
      }
      const timer = setTimeout(() => finish(null), 750);
      observer.observe({type:'paint', buffered:true});
    });
  });
}

async function build(htmlFile, cssFile, outDir, sizes, {onReport} = {}) {
  const html = readLocal(htmlFile, 524288);
  const stylesheet = readLocal(cssFile, 262144);
  const checksum = sha(stylesheet);
  const documentHash = sha(html);
  limit(sizes.length >= 2 && sizes.length <= 6 && new Set(sizes).size === sizes.length, 'Choose two to six distinct viewports (e.g. 390x844 1365x768).');
  const viewports = sizes.map(size => {
    limit(/^\d{3,4}x\d{3,4}$/.test(size), 'Invalid viewport: ' + size);
    const dimensions = size.split('x').map(Number);
    limit(Math.min(...dimensions) >= 240 && Math.max(...dimensions) <= 4096, 'Viewport outside 240–4096 pixels.');
    return dimensions;
  });
  const links = html.match(/<link\b[^<>]*>/gi) || [];
  const candidates = links.filter(tag => /\brel\s*=\s*(["'])stylesheet\1/i.test(tag));
  limit(candidates.length === 1, 'Supply a document with exactly one ordinary stylesheet.');
  const link = candidates[0];
  limit(html.split(link).length === 2 && !/<\/style|url\s*\(|@(?:import|font-face|keyframes)|\\/i.test(stylesheet),
    'Ambiguous link or unsupported external font, image, import, animation or CSS escape.');
  const hrefMatch = /\shref\s*=\s*(["'])([^"']+)\1/i.exec(link);
  limit(hrefMatch, 'The stylesheet must have a quoted absolute HTTPS URL.');
  const href = hrefMatch[2];
  const url = new URL(href);
  limit(url.protocol === 'https:' && !url.username && !url.password && !url.hash && !url.search, 'Use a plain HTTPS asset URL.');
  limit(path.posix.basename(url.pathname) === path.basename(cssFile) && path.basename(cssFile).endsWith('.' + checksum + '.css'),
    'The original linked CSS filename must contain its complete SHA-256 digest.');
  const pageUrl = new URL('/__arc_snapshot__', url.origin).href;
  const browser = await chromium.launch();
  const selected = new Set();
  const screenshots = [];
  const samples = [];
  let ruleList;
  async function render(width, height, source) {
    const context = await browser.newContext({ viewport:{width,height}, javaScriptEnabled:false, serviceWorkers:'block' });
    const page = await context.newPage();
    const unexpected = [];
    await page.route('**/*', route => {
      if (route.request().url() === pageUrl) return route.fulfill({contentType:'text/html; charset=utf-8',body:source});
      if (route.request().url() === href) return route.fulfill({contentType:'text/css; charset=utf-8',body:stylesheet});
      unexpected.push(route.request().url()); return route.abort();
    });
    await page.goto(pageUrl);
    limit(!unexpected.length, 'Additional assets are unsupported; nothing was fetched.');
    return {page,context};
  }

  try {
    for (const [width,height] of viewports) {
      const {page,context} = await render(width,height,html);
      try {
        const scan = await page.evaluate(expected => {
          const fail = message => {throw new Error(message);};
          if (document.compatMode !== 'CSS1Compat' || document.styleSheets.length !== 1 ||
            document.querySelector('script,style,base,iframe,object,embed,template,noscript,video,canvas,svg,math,form,input,select,textarea,img,picture,source,meta[http-equiv]')) {
            fail('This build supports static, asset-independent HTML in standards mode.');
          }
          const all = [...document.querySelectorAll('*')];
          if (all.length > 3000 || all.some(el=>[...el.attributes].some(a=>a.name==='style' || a.name.startsWith('on')))) fail('Unsupported inline behaviour, style or document size.');
          const sheet = document.styleSheets[0];
          const owner = sheet.ownerNode;
          if (owner.parentElement !== document.head || owner.href !== expected || !['','all'].includes(owner.media) ||
            [...owner.attributes].some(a=>!['rel','href','id','type','media'].includes(a.name))) fail('Unsupported stylesheet attributes, placement or URL.');
          const visible = all.filter(el=>{
            const box=el.getBoundingClientRect();
            return box.width && box.height && box.bottom>0 && box.top<innerHeight && box.right>0 && box.left<innerWidth;
          });
          const included = new Set(visible);
          for (const el of visible) for (const sibling of el.parentElement?.children||[]) {
            if (getComputedStyle(sibling).display === 'none') included.add(sibling);
          }
          const chosen = [];
          function walk(rules,prefix,active) {
            return [...rules].map((rule,index)=>{
              const id=prefix+index;
              if(rule instanceof CSSMediaRule) {
                if(!/^\(\s*(?:min|max)-(?:width|height)\s*:\s*\d+px\s*\)$/i.test(rule.conditionText)) fail('Only simple pixel viewport media queries are supported.');
                return {condition:rule.conditionText,children:walk(rule.cssRules,id+'.',active && matchMedia(rule.conditionText).matches)};
              }
              if(!(rule instanceof CSSStyleRule) || rule.selectorText.replace(/:root\b/g,'').includes(':')) fail('Unsupported rule, pseudo-element or interactive selector.');
              if(active && [...included].some(el=>el.matches(rule.selectorText))) chosen.push(id);
              return {id,text:rule.cssText};
            });
          }
          return {rules:walk(sheet.cssRules,'',true),chosen};
        },href);
        ruleList=scan.rules;scan.chosen.forEach(id=>selected.add(id));
        screenshots.push(await page.screenshot());
        if (onReport) {
          samples.push({width, height, ordinaryFcpMs:await firstContentfulPaint(page)});
        }
      } finally {await context.close();}
    }
    const serialize = rules => rules.map(rule=>{
      if(!rule.children) return selected.has(rule.id)?rule.text:'';
      const inner=serialize(rule.children);
      return inner?'@media '+rule.condition+'{'+inner+'}':'';
    }).filter(Boolean).join('\n');
    const critical=serialize(ruleList);
    limit(critical && !critical.includes('<') && Buffer.byteLength(critical)<=8192, 'No usable critical CSS within the 8 KiB inline limit.');
    for (let i=0;i<viewports.length;i++) {
      const [width,height]=viewports[i];
      const {page,context}=await render(width,height,html.replace(link,()=>'<style>'+critical+'</style>'));
      try {
        limit((await page.screenshot()).equals(screenshots[i]), 'First-screen pixel comparison failed at '+width+'x'+height);
        if (onReport) {
          samples[i].criticalOnlyFcpMs = await firstContentfulPaint(page);
          samples[i].pixelsMatch = true;
        }
      }
      finally {await context.close();}
    }
    const manifest=JSON.stringify({format:1,document:documentHash,stylesheet:checksum,href,link,viewports,critical});
    limit(Buffer.byteLength(manifest)<=32768,'Manifest exceeds 32 KiB.');
    fs.mkdirSync(outDir,{recursive:true});
    const target=path.join(outDir,documentHash+'.json');
    const temporary=target+'.'+crypto.randomUUID()+'.tmp';
    try {fs.writeFileSync(temporary,manifest,{flag:'wx'});fs.renameSync(temporary,target);}
    finally {if(fs.existsSync(temporary)) fs.unlinkSync(temporary);}
    if (onReport) {
      onReport({
        schemaVersion:1,
        manifest:target,
        browser:'Chromium '+browser.version(),
        measurement:'One unthrottled local sample per variant and viewport. The critical-only preview omits the full stylesheet. No visitor tracking.',
        ordinaryStylesheetBytes:Buffer.byteLength(stylesheet),
        inlineCriticalCssBytes:Buffer.byteLength(critical),
        viewports:samples
      });
    }
    return target;
  } finally {await browser.close();}
}

if(require.main===module) {
  const args = process.argv.slice(2);
  const report = args.includes('--report');
  const [html,css,destination,...viewports]=args.filter(arg => arg !== '--report');
  if(!html||!css||!destination) {console.error('Usage: node build-critical-css.cjs page.html name.SHA256.css theme/arc-critical-css 390x844 1365x768 [--report]');process.exitCode=1;}
  else {
    const options = report ? {onReport: result => console.log(JSON.stringify(result))} : {};
    build(html,css,destination,viewports,options).then(file => {
      if (!report) console.log(file);
    }).catch(e=>{console.error(e.message);process.exitCode=1;});
  }
}
module.exports={build};
