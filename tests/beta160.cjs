const assert=require('node:assert/strict');
const fs=require('node:fs');
module.exports=async(page,post,openTab,phase)=>{
  const name=process.env.ACCEPT_CASE;
  const path='screens/'+process.env.ACCEPT_RUN+'.json';
  const before=phase==='beta160-before';
  const prior=name==='re5'?'1.5.0':'1.6.0';
  const v=phase==='beta160-after'?(process.env.BRIDGE_FROM||'1.7.0'):prior;
  assert.ok((await page.locator('.bk-head').innerText()).includes(v));
  const settings={enabled:1,profile:'full',daily:9,weekly:3,probe_days:7,time:'04:25',tested:1};
  if(before){
    await post('schedule',settings);
    let job=await post('start',{profile:'full'});
    for(let n=0;n<40&&job.state!=='done';n++)job=await post('step',{id:job.id,cursor:job.cursor});
    assert.equal(job.state,'done');
  }
  const data=await post('status');
  const changed=name==='stock'&&phase==='beta160-rollback';
  const copy=changed?data.copies.find(p=>p.id===JSON.parse(fs.readFileSync(path))[0]):data.copies[0];
  if(!changed)assert.equal(data.copies.length,1);
  for(const [k,value] of Object.entries(settings))if(k!=='tested')assert.equal(k==='enabled'?Number(data.schedule[k]):data.schedule[k],value);
  const proof=JSON.stringify([copy.id,copy.sha256,copy.tables,copy.files,data.schedule.next]);
  if(before){
    fs.writeFileSync(path,proof);
    console.log('PASS prior backup and schedule',name,copy.tables,copy.files);
    return;
  }
  assert.equal(fs.readFileSync(path,'utf8'),proof);
  if(phase==='beta160-rollback'){
    assert.equal((await post('chain',{id:copy.id})).status,'ok');
    await openTab('version');
    await page.locator('#bk-page-version').screenshot({path:'screens/stable170-'+name+'-rollback.png'});
    console.log('PASS manual rollback, schedule, next, digest and chain');
    return;
  }
  assert.equal(data.schedule.chain_span,1);
  const base={id:copy.id,digest:copy.sha256};
  await post('restore',{...base,digest:'0'.repeat(64)},409);
  const trial=await post('restore',base);
  assert.equal(trial.restored,copy.id);
  assert.equal(trial.files,copy.files);
  assert.equal((await post('chain',{id:copy.id})).status,'ok');
  await post('file_plan',{...base,key:'../config.php'},403);
  const list=await post('destinations',{op:'status'});
  assert.ok(list.rows.sftp&&list.rows.s3);
  assert.doesNotMatch(JSON.stringify(list),/password|vault\.key|user_token/);
  await page.context().addCookies([{name:'language',value:'ru-ru',url:'http://shop/'}]);
  await page.reload();
  await openTab('overview');
  if(name==='re5'||name==='re2')await page.locator('html').evaluate(el=>el.setAttribute('data-bs-theme','dark'));
  await page.waitForSelector('#bk-readiness[data-state=pass]',{timeout:7000});
  const shot=async(el,label)=>el.screenshot({path:'screens/'+(process.env.BRIDGE_FROM?'bridge170-':'stable170-')+name+'-'+label+'.png',animations:'disabled'});
  await page.setViewportSize({width:1728,height:1266});
  await shot(page.locator('#bk-readiness'),'ready');
  await openTab('services');
  await page.waitForSelector('#bk-server');
  await shot(page.locator('#bk-server'),'server');
  const policy={op:'policy',hold:'8',pause:'15',hours:'0',providers:'',tested:'1',ocn_risk_ack:'1'};
  await post('destinations',{...policy,hold:'366'},409);
  await post('destinations',{...policy,ocn_risk_ack:'0'},409);
  const saved=await post('destinations',policy);
  assert.equal(saved.server.hold,8);
  const live=await post('status');
  assert.equal(live.health.pause_ms,15);
  assert.equal(live.health.hold_days,8);
  await post('destinations',{...policy,hold:'0',pause:'0'});
  await openTab('wizard');
  await page.waitForSelector('#bk-path .bk-step .is-ok');
  assert.equal(await page.locator('#bk-path .bk-step').count(),4);
  await shot(page.locator('#bk-onboarding'),'wizard');
  await openTab('overview');
  await page.locator('#bk-timeline summary').click();
  await shot(page.locator('#bk-timeline'),'timeline');
  await openTab('version');
  await shot(page.locator('#bk-page-version'),'version');
  for(const lang of ['ru-ru','en-gb']){
    await page.context().addCookies([{name:'language',value:lang,url:'http://shop/'}]);
    await page.reload();
    await openTab('version');
    const version=page.locator('#bk-page-version');
    for(const link of ['https://github.com/ruOpenCart/ocn-backup','https://opencart.name/projects/ocn/backup']){
      const a=version.locator('a[href^="'+link+'"]').first();
      assert.equal(await a.getAttribute('target'),'_blank');
      assert.match(await a.getAttribute('rel'),/noopener/);
      assert.match(await a.getAttribute('rel'),/noreferrer/);
      assert.doesNotMatch(await a.getAttribute('href'),/token/i);
    }
    assert.ok((await page.locator('#bk-risk').innerText()).includes(lang==='ru-ru'?'Автор не несёт никакой ответственности':'The author accepts no liability whatsoever'));
    await openTab('overview');
    await page.locator('html').evaluate(el=>el.setAttribute('data-bs-theme','dark'));
    await page.setViewportSize({width:390,height:844});
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    await shot(page.locator('#bk-readiness'),'mobile-'+lang);
    await openTab('wizard');
    await page.waitForSelector('#bk-path .bk-step');
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    await shot(page.locator('#bk-onboarding'),'mobile-wizard-'+lang);
    await openTab('services');
    await page.waitForSelector('#bk-server');
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    await shot(page.locator('#bk-server'),'mobile-server-'+lang);
    await page.setViewportSize({width:1728,height:1266});
  }
  const home=await page.request.get('http://shop/');
  const html=await home.text();
  assert.ok(home.ok()&&html.includes('</html>'));
  if(['ai','re5','re6'].includes(name))assert.ok(html.includes('extension/ocn_theme_ai_simple/'));
  console.log('PASS upgrade, schedule, digest, restore, chain, rights, live file guard, UI, storefront',name);
};
