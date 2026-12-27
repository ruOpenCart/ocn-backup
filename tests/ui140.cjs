// Offline Twig fixture. No connection to a store, all metrics are synthetic.
const { chromium }=require('../../theme/build/qa/node_modules/playwright');
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const base=path.join(__dirname,'screens/ui140');
const local=path.join(__dirname,'../ocn_backup.ocmod/admin/view');
(async()=>{
 const browser=await chromium.launch({channel:'msedge',headless:true});
 try {
  for(const lang of ['ru-ru','en-gb']){
   const page=await browser.newPage({viewport:{width:1440,height:960}});
   page.setDefaultTimeout(7000);
   const errors=[];
   page.on('pageerror',e=>errors.push(e.message));
   const now=Math.floor(Date.now()/1000);
   const item={profile:'full',files:4338,tables:160,bytes:43000000,structure:true,data:true,
    sha256:'c'.repeat(64),consistency:'frozen',completed:new Date().toISOString(),id:'a'.repeat(32)};
   const status={copies:[{...item,parent:'b'.repeat(32)},{...item,id:'b'.repeat(32),completed:new Date(Date.now()-86400000).toISOString()}],
    usage:{total:32e9,free:3e9,rate:5e8,days:6,span:864000,bytes:1e9},log:[],
    fleet:['unknown','failed','stale'].map((state,i)=>({state,name:'Test-'+i,at:now-i*50000,free:9e9,backup:now-120000}))};
   await page.route('**/*',async route=>{
    const req=route.request(),url=new URL(req.url()),p=url.pathname;
    if(url.host!=='local.test')return route.abort();
    if(p==='/admin/'){
      const body=fs.readFileSync(path.join(base,lang+'.html'),'utf8');
      return route.fulfill({contentType:'text/html',body:'<!doctype html><html data-bs-theme="'+(lang==='ru-ru'?'light':'dark')+'"><meta charset="utf-8"><link rel="stylesheet" href="/admin/view/stylesheet/bootstrap.css"><link rel="stylesheet" href="/admin/view/stylesheet/stylesheet.css"><style>#content{margin:0!important}</style>'+body+'</html>'});
    }
    if(p==='/fixture'){
      const key=req.postData().match(/name="action"\r\n\r\n(\w+)/)?.[1];
      return route.fulfill({json:key==='status'?status:key==='chain'?{status:'ok',chain:status.copies.map(c=>c.id),affected:[]}:{runnable:false,tables:[],files:{groups:{},count:0},groups:[],bytes:0,free:1e9}});
    }
    if(p.includes('..'))return route.abort();
    const file=p.startsWith('/extension/ocn_backup/admin/view/')?path.join(local,p.split('/view/')[1]):path.join(base,'upload',p);
    return fs.existsSync(file)?route.fulfill({path:file}):route.abort();
   });
   await page.goto('http://local.test/admin/');
   await page.locator('#bk-summary').getByText('Test-1').waitFor();
   assert.match(await page.locator('#bk-summary').innerText(),/≈ 6/);
   await page.locator('#bk-tab-copies').click();
   await page.getByRole('button',{name:lang==='ru-ru'?'Проверить цепочку':'Check chain'}).first().click();
   await page.getByText(/Chain verified|Цепочка проверена/).first().waitFor();
   await page.locator('#bk-tab-overview').click();
   await page.setViewportSize({width:390,height:844});
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=390));
   assert.deepEqual(errors,[]);
   console.log('PASS synthetic forecast, fleet, chain auto-open, mobile',lang);
   await page.close();
  }
 } finally {await browser.close();}
})().catch(e=>{console.error(e.message);process.exitCode=1});
