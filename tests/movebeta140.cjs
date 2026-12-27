const {chromium}=require('playwright');
const fs=require('node:fs');
const http=require('node:http');
const assert=require('node:assert/strict');
const host=name=>'http://'+name+':8081/';
const healthy=async name=>{
  const res=await fetch(host(name),{redirect:'manual',signal:AbortSignal.timeout(45000)});
  return res.status===200 && (await res.text()).includes('common-home');
};
let selected='origin';
let stage='start';
const gateway=http.createServer(async(req,res)=>{
  try{
    if(!await healthy(selected)){
      assert.equal(selected,'destination');
      assert(await healthy('origin'));
      selected='origin';
    }
    res.writeHead(302,{location:host(selected),'cache-control':'no-store'}).end();
  }catch{res.writeHead(502).end();}
});
(async()=>{
  await new Promise(resolve=>gateway.listen(0,'127.0.0.1',resolve));
  const entry='http://127.0.0.1:'+gateway.address().port+'/';
  const bin='/ms-playwright/'+fs.readdirSync('/ms-playwright').find(s=>s.startsWith('chromium-'))+'/chrome-linux64/chrome';
  const browser=await chromium.launch({executablePath:bin});
  try{
    for(const [step,name] of [['before','origin'],['after','destination'],['rollback','origin']]){
      stage=step;
      if(step==='after') selected='destination';
      if(step==='rollback'){
        fs.writeFileSync('/gate/down','1');
        assert.equal((await fetch(host('destination'))).status,503);
      }
      const page=await browser.newPage({viewport:{width:1440,height:940}});
      const leaks=[];
      await page.route('**/*',r=>{
        const url=new URL(r.request().url());
        if(url.hostname==='127.0.0.1' || url.hostname===name) return r.continue();
        if(['origin','destination'].includes(url.hostname)) leaks.push(url.hostname);
        return r.abort();
      });
      const res=await page.goto(entry,{waitUntil:'load',timeout:90000});
      assert.equal(res.status(),200);
      assert.equal(selected,name);
      assert.equal(new URL(page.url()).origin,new URL(host(name)).origin);
      assert(await page.locator('#common-home').isVisible());
      assert.equal(await page.locator('base').first().getAttribute('href'),host(name));
      assert((await page.locator('#content img').count())>0);
      assert.deepEqual(leaks,[]);
      assert(!/PRIVATE-CANARY|SYNTHETIC-ORDER|user_token|login_token/.test(await page.locator('body').innerText()));
      await page.screenshot({path:'/out/'+step+'.png',animations:'disabled'});
      const admin=await page.goto(host(name)+'admin/',{waitUntil:'load',timeout:90000});
      assert.equal(admin.status(),200);
      assert(await page.locator('input[name=username]').isVisible());
      assert(await page.locator('input[name=password]').isVisible());
      assert.deepEqual(leaks,[]);
      await page.close();
      console.log('PASS '+step+' -> '+name+', HTTP 200 storefront and admin login, expected base, no cross-host resources');
    }
  }finally{await browser.close();}
})().catch(e=>{console.error('FAIL '+stage+' '+e.name+' '+e.stack.match(/client\.cjs:\d+/)?.[0]);process.exitCode=1;})
.finally(()=>gateway.close());
