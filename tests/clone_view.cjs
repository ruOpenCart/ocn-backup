// Render the captured synthetic storefront offline. Serve only known static
// assets, disable JS and do not contact a live service, even over loopback.
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const origin = 'http://127.0.0.1:49172';
(async()=>{
  const executablePath = '/ms-playwright/'+fs.readdirSync('/ms-playwright').find(s=>s.startsWith('chromium-'))+'/chrome-linux64/chrome';
  const browser = await chromium.launch({executablePath});
  try {
    for(const variant of ['stock','ai','re1','re2']) {
      const root = fs.realpathSync('/input/clone-'+variant);
      const name = fs.existsSync(path.join(root,'catalog.html')) ? 'catalog' : 'index';
      const html = fs.readFileSync(path.join(root,name+'.html'),'utf8');
      assert.match(html,/OCN TEST/);
      assert.doesNotMatch(html,/PRIVATE-CANARY|(?:login|user)_token=|OCN_TRANSFER_PASSWORD/i);
      const viewport = variant==='ai' ? {width:1024,height:1024} :
        variant==='re1' ? {width:390,height:950} : {width:1440,height:950};
      const page = await browser.newPage({viewport,javaScriptEnabled:false,serviceWorkers:'block'});
      let css=0;
      await page.route('**/*',route=>{
        const url = new URL(route.request().url());
        if (url.origin!==origin) return route.abort();
        if(url.pathname==='/')return route.fulfill({contentType:'text/html; charset=utf-8',body:html});
        const name = path.resolve(root,'.'+decodeURIComponent(url.pathname));
        if (!name.startsWith(root+'/') || !/\.(css|png|jpe?g|webp|gif|svg|ico|woff2?|ttf)$/i.test(name) ||
          !fs.existsSync(name) || fs.realpathSync(name)!==name) return route.abort();
        if(name.endsWith('.css')) ++css;
        return route.fulfill({path:name});
      });
      await page.goto(origin+'/');
      await page.evaluate(()=>document.fonts.ready);
      assert.ok(css>0,'Expected a local stylesheet');
      await page.screenshot({path:'/output/stable120-'+variant+'.png',animations:'disabled'});
      console.log('PASS static clone',variant,name,css,'stylesheets');
      await page.close();
    }
  } finally {await browser.close();}
})().catch(err=>{console.error(err.message);process.exitCode=1;});
