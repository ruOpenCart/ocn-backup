const assert=require('node:assert/strict');
module.exports=async(page,post,openTab,phase)=>{
  const state=await post('status');
  assert.equal(state.schedule.probe.state,phase);
  const passed=phase==='passed';
  const center=page.locator('#bk-readiness');
  const last=state.schedule.last_passed.full;
  for(const lang of ['ru-ru','en-gb']){
    await page.context().addCookies([{name:'language',value:lang,url:'http://shop/'}]);
    await page.reload();
    await openTab('overview');
    await center.waitFor({timeout:8000});
    if(lang==='en-gb')await page.locator('html').evaluate(el=>el.setAttribute('data-bs-theme','dark'));
    assert.equal(await center.getAttribute('data-state'),passed?'pass':'bad');
    assert.ok((await center.innerText()).includes(last.id.slice(0,8)));
    assert.doesNotMatch(await center.innerText(),/undefined|NaN|token|\/var\/www|readytrial/i);
    if(!passed){
      assert.equal(await center.locator('[data-risk="failed-full"]').count(),1);
      assert.equal(await center.locator('[data-risk="untested"]').count(),1);
    }
    const shot=async name=>center.screenshot({path:'screens/ready160-'+name+'.png',animations:'disabled'});
    await shot(phase+'-'+lang);
    if(lang==='ru-ru'&&!passed){
      await page.setViewportSize({width:390,height:844});
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
      await shot('mobile');
      await page.setViewportSize({width:1440,height:1024});
    }
  }
  if(passed){
    const checks=await page.evaluate(data=>{
      const verify=(change,code)=>{
        const detail=structuredClone(data);
        change(detail);
        document.dispatchEvent(new CustomEvent('bk-summary',{detail}));
        return !!document.querySelector('#bk-readiness[data-state=bad] [data-risk="'+code+'"]');
      };
      const stamp=Date.parse(data.copies[0].completed)/1000;
      return [
        verify(s=>s.copies=[],'empty'),
        verify(s=>s.copies[0].sha256='0'.repeat(64),'missing'),
        verify(s=>s.server_now=stamp+86400,'stale'),
        verify(s=>s.server_now=stamp-60,'clock'),
        verify(s=>s.copies[0].parent='missing','chain'),
        verify(s=>s.schedule.cron_state='late','late'),
        verify(s=>s.usage.free=0,'disk'),
        verify(s=>s.copies.forEach(c=>c.profile='database'),'partial'),
        verify(s=>{s.server_now=stamp+90000;s.copies.unshift({profile:'database',id:'db',completed:new Date(s.server_now*1000).toISOString()});},'stale')
      ];
    },state);
    console.log('risk checks',checks.join(','));
    assert.ok(checks.every(Boolean));
    await center.locator('button').first().click();
    await page.waitForSelector('#bk-readiness[data-state=pass]',{timeout:5000});
  }
  console.log('PASS readiness '+phase+' RU EN');
};