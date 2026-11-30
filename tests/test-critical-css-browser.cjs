'use strict';
const {chromium}=require('playwright');
const {build}=require('../bin/build-critical-css.cjs');
const assert=require('node:assert/strict');
const {execFileSync}=require('node:child_process');
const crypto=require('node:crypto');
const fs=require('node:fs');
const os=require('node:os');
const path=require('node:path');

(async()=>{
  const root=fs.mkdtempSync(path.join(os.tmpdir(),'arc-critical-test-'));
  try {
    const fixture=path.join(__dirname,'fixtures/critical-css');
    const css=fs.readFileSync(path.join(fixture,'fixture.css'),'utf8');
    const hash=crypto.createHash('sha256').update(css).digest('hex');
    const name='main.'+hash+'.css';
    const href='https://fixture.invalid/wp-content/themes/test/'+name;
    const url='https://fixture.invalid/';
    const tag='<link rel="stylesheet" id="theme-css" href="'+href+'" media="all">';
    const html=fs.readFileSync(path.join(fixture,'fixture.html'),'utf8').replace('<!--STYLES-->',tag);
    const theme=path.join(root,'theme');
    const target=path.join(theme,'arc-critical-css');
    fs.mkdirSync(theme);
    const cssFile=path.join(theme,name), pageFile=path.join(root,'page.html');
    fs.writeFileSync(cssFile,css);fs.writeFileSync(pageFile,html);
    const sizes=['390x844','1365x768'];
    const originalManifest=await build(pageFile,cssFile,target,sizes);
    const originalBytes=fs.readFileSync(originalManifest);
    const output=execFileSync(process.execPath,[path.join(__dirname,'../bin/build-critical-css.cjs'),pageFile,cssFile,target,...sizes,'--report'],{encoding:'utf8'});
    const report=JSON.parse(output);
    assert.equal(report.schemaVersion,1);
    assert.equal(report.manifest,originalManifest);
    assert.deepEqual(fs.readFileSync(report.manifest),originalBytes);
    assert.equal(report.ordinaryStylesheetBytes,Buffer.byteLength(css));
    assert.equal(report.inlineCriticalCssBytes,Buffer.byteLength(JSON.parse(originalBytes).critical));
    assert.deepEqual(report.viewports.map(sample=>[sample.width,sample.height]),[[390,844],[1365,768]]);
    for(const sample of report.viewports){
      assert.equal(sample.pixelsMatch,true);
      for(const timing of [sample.ordinaryFcpMs,sample.criticalOnlyFcpMs]){
        assert.ok(timing===null || (Number.isFinite(timing) && timing>=0));
      }
    }
    execFileSync(process.env.ARC_TEST_PHP||'php',[path.join(__dirname,'test-critical-css.php'),root],{stdio:'inherit'});
    const built=fs.readFileSync(path.join(root,'built.html'),'utf8');
    fs.writeFileSync(pageFile,html.replace('</body>','<script>void 0</script></body>'));
    await assert.rejects(build(pageFile,cssFile,target,['390x844','1365x768']),/static/);
    const browser=await chromium.launch();
    try {
      for(const mode of ['matched-mobile','matched-desktop','other-size','no-js','blocked-script','blocked-style','unsupported-browser','missing-old-url','retained-old-url']){
        const viewport=mode==='matched-desktop'?{width:1365,height:768}:mode==='other-size'?{width:410,height:860}:{width:390,height:844};
        const context=await browser.newContext({viewport,javaScriptEnabled:mode!=='no-js',serviceWorkers:'block'});
        try {
          if(mode==='unsupported-browser') await context.addInitScript(()=>{customElements.define=()=>{throw new Error('Unsupported built-in');};});
          const page=await context.newPage();
          let release,received;
          const gate=new Promise(resolve=>{release=resolve;});
          const requested=new Promise(resolve=>{received=resolve;});
          await page.route('**/*',async route=>{
            if(route.request().url()===href){
              received();await gate;
              return mode==='missing-old-url'?route.fulfill({status:404,body:''}):route.fulfill({contentType:'text/css',body:css});
            }
            if(route.request().url()!==url) return route.abort();
            const headers=mode==='blocked-script'?{'Content-Security-Policy':"script-src 'none'"}:mode==='blocked-style'?{'Content-Security-Policy':"style-src 'self'"}:{};
            return route.fulfill({headers,contentType:'text/html',body:built});
          });
          const loaded=page.goto(url);
          await requested;
          try {
            await page.waitForFunction(()=>!!document.querySelector('link'));
            const media=await page.locator('link').evaluate(el=>el.media);
            assert.equal(media,mode.startsWith('matched')||mode.endsWith('old-url')?'print':'all',mode+' changed native stylesheet fallback');
          } finally { release(); }
          await loaded;
          if(mode==='missing-old-url') {
            await page.waitForFunction(()=>document.querySelector('link').media==='all' && !document.head.querySelector(':scope > style'));
            assert.notEqual(await page.locator('footer button').evaluate(el=>getComputedStyle(el).paddingLeft),'24px');
          } else {
            await page.waitForFunction(()=>getComputedStyle(document.querySelector('footer button')).paddingLeft==='24px');
          }
          assert.equal(await page.locator('link').evaluate(el=>el.media),'all');
        } finally {await context.close();}
      }
      console.log('Verified measured viewports, native fallbacks and final complete styles in Chromium '+browser.version());
    } finally {await browser.close();}
  } finally {fs.rmSync(root,{recursive:true,force:true});}
})().catch(error=>{console.error(error);process.exitCode=1;});
