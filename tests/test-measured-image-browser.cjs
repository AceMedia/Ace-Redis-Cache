/** Run with Playwright, php and a disposable WP_PATH available. */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const os = require('node:os');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { chromium } = require('playwright');
const { sample, profileFor } = require('../bin/measure-lcp-image.cjs');

async function test() {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'arc-measured-image-'));
  const original = '<!doctype html><meta name="viewport" content="width=device-width"><picture>' +
    '<source media="(max-width: 600px)" srcset="/small.png"><source srcset="/large.png">' +
    '<img id="hero" src="/fallback.png" style="width:90vw;height:60vh" loading="lazy"></picture>';
  const image = fs.readFileSync(path.join(__dirname,'../assets/images/ace-media-logo-pure.png'));
  let html = original;
  const server = http.createServer((request, response) => {
    if (request.url === '/') {
      response.setHeader('content-type','text/html');
      response.end(html);
    } else {
      response.setHeader('content-type','image/png');
      response.end(image);
    }
  });
  let browser;
  try {
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const url = 'http://127.0.0.1:' + server.address().port + '/';
    browser = await chromium.launch(process.env.CHROMIUM_PATH ? {executablePath:process.env.CHROMIUM_PATH} : {});
    const sizes = [{width:390,height:844}, {width:1365,height:768}];
    const before = [];
    for (let i=0; i<3; i++) for (const size of sizes) before.push(await sample(browser,url,size));
    const profile = profileFor(url,before);
    assert.ok(profile, JSON.stringify(before));
    for (const item of before) {
      assert.equal(item.currentSrc, url + (item.viewport.width < 600 ? 'small.png' : 'large.png'));
      assert.equal(item.downloads, 1);
    }
    assert.equal(profileFor(url,before.map((item,i)=> i ? item : {...item,tag:'H1',image:null})),null);
    assert.equal(profileFor(url,before.map((item,i)=> i ? item : {...item,image:'different'})),null);
    fs.writeFileSync(path.join(dir,'page.html'),original);
    fs.writeFileSync(path.join(dir,'profile.json'),JSON.stringify(profile));
    fs.writeFileSync(path.join(dir,'apply.php'), `<?php
require_once getenv('ARC_TEST_MEASURED_IMAGE');
$profile = json_decode(file_get_contents(getenv('ARC_TEST_FIXTURE').'/profile.json'), true);
echo \\AceMedia\\RedisCache\\MeasuredImage::apply_profile(file_get_contents(getenv('ARC_TEST_FIXTURE').'/page.html'), $profile['url'], $profile, time());
`);
    html = execFileSync('wp',['--path='+process.env.WP_PATH,'--skip-plugins','--skip-themes','eval-file',path.join(dir,'apply.php')],
      {encoding:'utf8',env:{...process.env,ARC_TEST_FIXTURE:dir,ARC_TEST_MEASURED_IMAGE:path.join(__dirname,'../includes/class-measured-image.php')}});
    const after = [];
    for (let i=0; i<3; i++) for (const size of sizes) after.push(await sample(browser,url,size));
    for (let i=0; i<after.length; i++) {
      assert.equal(after[i].currentSrc,before[i].currentSrc);
      assert.equal(after[i].priority,'high');
      assert.equal(after[i].loading,'eager');
      assert.equal(after[i].downloads,1);
    }
    console.log(JSON.stringify({before,after}));
  } finally {
    if (browser) await browser.close();
    server.close();
    fs.rmSync(dir,{recursive:true,force:true});
  }
}
test().catch(error=>{console.error(error);process.exitCode=1;});
