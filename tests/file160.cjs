const assert=require('node:assert/strict');
const crypto=require('node:crypto');
module.exports=async(page,post,openTab)=>{
  const point=(await post('status')).copies[0];
  const base={id:point.id,digest:point.sha256};
  const hash=x=>crypto.createHash('sha256').update(x).digest('hex');
  const payload=name=>({...base,key:hash('web/image/catalog/demo/'+name)});
  const one='htc_touch_hd_1.jpg', two='htc_touch_hd_2.jpg';
  const actual=async name=>{
    const r=await page.request.get('http://shop/image/catalog/demo/'+name+'?check='+Date.now());
    return r.status()===404?null:hash(await r.body());
  };
  const initial=await actual(one);
  for(const key of ['../../config.php',hash('web/config.php'),hash('web/index.php'),hash('web/extension/ocn_backup/system/backup.php')]){
    await post('file_plan',{...base,key},409);
  }
  await post('file_plan',{...payload(one),digest:'0'.repeat(64)},409);
  await post('file_plan',{...payload(one),csrf:'bad'},403);
  const first=await post('file_plan',payload(one));
  assert.equal(first.before.sha256,initial);
  await post('file_prepare',{token:first.token},409);
  await post('file_apply',{token:first.token,tested:1,ocn_risk_ack:1},409);
  console.log('PASS protected paths, digest, rights, CSRF, consent and phase');
  const box=page.locator('#bk-file-browser'),panel=page.locator('#bk-file-plan');
  const shot=name=>panel.screenshot({path:'screens/file160-'+name+'.png'});
  const show=async ru=>{
    await page.context().addCookies([{name:'language',value:ru?'ru-ru':'en-gb',url:'http://shop/'}]);
    await page.reload();
    if(!ru)await page.locator('html').evaluate(el=>el.setAttribute('data-bs-theme','dark'));
    await openTab('copies');
    await page.click('#bk-browse');
    await box.locator('select').first().selectOption(point.id);
  };
  const wait=async state=>{
    await page.waitForSelector('#bk-file-plan[data-state="'+state+'"],#bk-file-plan[data-state=error]',{timeout:80000});
    assert.equal(await panel.getAttribute('data-state'),state);
  };
  const compare=async(name,state)=>{
    const input=box.locator('input[type=search]');
    await input.fill('htc_touch');await input.press('Enter');
    await input.fill(name);await input.press('Enter');
    console.log('Search',name,await box.locator('select').first().inputValue()===point.id);
    await box.locator('.bx-file').filter({hasText:name}).first().waitFor({timeout:12000}).catch(async error=>{
      console.log('Search failed',await box.locator('.bx-file').count(),(await box.locator('.bx-result').innerText()).slice(0,80));
      throw error;
    });
    await box.locator('.bx-file').filter({hasText:name}).locator('.bx-compare-file').click();
    await wait(state);
  };
  const submit=async state=>{
    assert.ok(await panel.locator('button').isDisabled());
    await panel.locator('input').check();
    await panel.locator('button').click();
    await wait(state);
  };
  await show(false);
  await compare(one,'changed');
  await shot('en-dark');
  await show(true);
  for(const name of [one,two]){
    const mode=name===one?'changed':'missing';
    await compare(name,mode);
    await shot(mode);
    const plan=await post('file_resume');
    if(name===one){
      await page.setViewportSize({width:390,height:844});
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
      await shot('mobile');
      await page.setViewportSize({width:1440,height:1024});
    }
    await submit('pending');
    for(let n=0;n<100;n++){
      await page.waitForTimeout(800);
      const status=await post('status');
      if(status.paused)continue;
      assert.notEqual(status.job.state,'failed');
      if(status.job.state==='done')break;
    }
    await panel.locator('button').click();
    await wait('ready');
    const ready=await post('file_resume');
    await post('file_apply',{token:plan.token,tested:1,ocn_risk_ack:1},409);
    await submit('applied');
    assert.equal(await actual(name),plan.backup.sha256);
    await shot(mode+'-applied');
    await post('file_apply',{token:ready.token,tested:1,ocn_risk_ack:1},409);
    if(name===one){
      await page.reload();await openTab('copies');await page.click('#bk-file-resume');await wait('applied');
      assert.equal(await box.locator('select').first().inputValue(),point.id);
    }
    await submit('undone');
    assert.equal(await actual(name),name===one?initial:null);
    await shot(mode+'-undo');
    console.log('PASS',mode,'HTTP SHA-256, protected write, replay refused and undo');
  }
  const rows=(await post('restore_history')).rows.filter(r=>r.type==='file');
  assert.deepEqual(rows.map(r=>r.state),['undone','applied','undone','applied']);
  assert.ok(!JSON.stringify(rows).includes('.jpg'));
  console.log('PASS file history, RU/EN, mobile');
};
