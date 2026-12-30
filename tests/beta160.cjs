const assert=require('node:assert/strict');
const fs=require('node:fs');
module.exports=async(page,post,openTab,phase)=>{
  const name=process.env.ACCEPT_CASE;
  const path='screens/'+process.env.ACCEPT_RUN+'.json';
  const before=phase==='beta160-before';
  const v=before?'1.5.0':'1.6.0-beta.1';
  assert.ok((await page.locator('.bk-head').innerText()).includes(v));
  const settings={enabled:1,profile:'full',daily:9,weekly:3,probe_days:7,time:'04:25',tested:1};
  if(before){
    await post('schedule',settings);
    let job=await post('start',{profile:'full'});
    for(let n=0;n<40&&job.state!=='done';n++)job=await post('step',{id:job.id,cursor:job.cursor});
    assert.equal(job.state,'done');
  }
  const data=await post('status');
  const copy=data.copies[0];
  assert.equal(data.copies.length,1);
  for(const [k,value] of Object.entries(settings))if(k!=='tested')assert.equal(k==='enabled'?Number(data.schedule[k]):data.schedule[k],value);
  const proof=JSON.stringify([copy.id,copy.sha256,copy.tables,copy.files,data.schedule.next]);
  if(before){
    fs.writeFileSync(path,proof);
    console.log('PASS 1.5.0 backup and schedule',name,copy.tables,copy.files);
    return;
  }
  assert.equal(fs.readFileSync(path,'utf8'),proof);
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
  const shot=async(el,label)=>el.screenshot({path:'screens/beta160-'+name+'-'+label+'.png',animations:'disabled'});
  await shot(page.locator('#bk-readiness'),'ready');
  await openTab('version');
  await shot(page.locator('#bk-page-version'),'version');
  const home=await page.request.get('http://shop/');
  const html=await home.text();
  assert.ok(home.ok()&&html.includes('</html>'));
  if(['ai','re5','re6'].includes(name))assert.ok(html.includes('extension/ocn_theme_ai_simple/'));
  console.log('PASS upgrade, schedule, digest, restore, chain, rights, live file guard, UI, storefront',name);
};
