const { chromium } = require('../../theme/build/qa/node_modules/playwright');
const fs = require('node:fs');
const path = require('node:path');
(async () => {
  const prefix = process.argv[2] === 'rc140' ? 'rc140-rescue' : 'rescue140';
  const browser = await chromium.launch({channel: 'msedge', headless:true});
  try {
    for (const name of ['choose','review']) {
      const page = await browser.newPage({viewport:{width:1100,height:840}, colorScheme:name==='choose'?'light':'dark',javaScriptEnabled:false});
      const body = fs.readFileSync(path.join(__dirname,'screens/rescue140',name+'.html'),'utf8');
      if (body.includes('csrf') || /[0-9a-f]{48}/.test(body)) throw Error('unsafe capture');
      await page.setContent(body);
      await page.screenshot({path:path.join(__dirname,'../screens/'+prefix+'-'+name+'.png'),fullPage:true});
      await page.setViewportSize({width:390,height:844});
      if (await page.evaluate(()=>document.documentElement.scrollWidth)>390) throw Error('mobile overflow');
      await page.close();
    }
  } finally {await browser.close();}
})();
