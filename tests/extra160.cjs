const assert=require('node:assert/strict');
module.exports=async(page,post,openTab)=>{
  const form=page.locator('#bk-tools .bx-entity');
  const panel=page.locator('#bk-record-result');
  const select=form.locator('select').first();
  const shot=name=>form.screenshot({path:'screens/extra160-'+name+'.png'});
  const preview=async(kind,record,fields)=>{
    const result=await post('entity_plan',{kind,record,...(fields?{fields,setting_key:fields}:{})});
    assert.doesNotMatch(JSON.stringify(result),/CANARY|example.invalid|Sample street|192\.0\.2\.1/);
    return result;
  };
  for(const [kind,id,key,reason] of [
    ['customer',91002,null,'customer_identity'],['manufacturer',91006,null,'dependency:store'],
    ['setting',1,'config_test_secret','setting_forbidden'],['setting',1,'config_stock_display','setting_invalid'],
    ['setting',1,'config_maintenance','setting_forbidden'],['setting',1,'config_mail_smtp_password','setting_forbidden'],
    ['setting',888889,'config_pagination','dependency:store']
  ]){
    const data=await preview(kind,id,key);
    console.log(kind,data.state,data.blockers);
    assert.ok(!data.token&&data.state==='blocked'&&data.blockers.includes(reason));
  }
  const show=async ru=>{
    await page.context().addCookies([{name:'language',value:ru?'ru-ru':'en-gb',url:'http://shop/'}]);
    await page.reload();
    if(!ru)await page.locator('html').evaluate(el=>el.setAttribute('data-bs-theme','dark'));
    await openTab('copies');
    await form.locator(':scope > summary').click();
  };
  const plan=async(kind,id)=>{
    await select.selectOption(kind);
    await form.locator('input[type=number]').fill(String(kind==='setting'?id-1:id));
    await page.click('#bk-record-plan');
    await page.waitForSelector('#bk-record-result[data-state=ready]');
  };
  await show(false);
  await plan('manufacturer',91004);
  await shot('en-dark');
  await show(true);
  for(const [kind,id] of [['customer',91001],['manufacturer',91004],['information',91005],['setting',1]]){
    const key=kind==='setting'?'config_pagination':null;
    const data=await preview(kind,id,key);
    console.log('preview',kind,data.state,data.blockers);
    assert.equal(data.state,'ready');
    await plan(kind,id);
    await shot(kind);
    if(key){
      assert.deepEqual(data.setting,{key,current:'33',backup:'12'});
      await page.setViewportSize({width:390,height:844});
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
      assert.ok(await panel.getByText('config_pagination',{exact:true}).isVisible());
      await shot('mobile');
      await page.setViewportSize({width:1440,height:1024});
    }
    await panel.locator('input[type=checkbox]').check();
    await require('./confirm160.cjs')(page,form,post);
    await page.waitForSelector('#bk-record-result[data-state=applied]',{timeout:90000});
    await shot(kind+'-done');
    const repeat=await preview(kind,id,key);
    assert.equal(repeat.state,'blocked');
    assert.ok(repeat.blockers.includes(key?'setting_same':'occupied:'+kind));
    {
      await panel.locator('input[type=checkbox]').check();
      await page.click('#bk-record-undo');
      await page.waitForSelector('#bk-record-result[data-state=undone]');
      const after=await preview(kind,id,key);
      assert.equal(after.state,'ready');
      if(key)assert.deepEqual(after.setting,data.setting);
      else {
        await plan(kind,id);
        await panel.locator('input[type=checkbox]').check();
        await require('./confirm160.cjs')(page,form,post);
        await page.waitForSelector('#bk-record-result[data-state=applied]',{timeout:90000});
      }
    }
    console.log('PASS',kind);
  }
  await form.locator('select').last().selectOption('config_product_count');
  await page.click('#bk-record-plan');
  await page.waitForSelector('#bk-record-result[data-state=ready]');
  await panel.locator('input[type=checkbox]').check();
  await require('./confirm160.cjs')(page,form,post);
  await page.waitForSelector('#bk-record-result[data-state=applied]',{timeout:90000});
  assert.ok((await preview('setting',1,'config_product_count')).blockers.includes('setting_same'));
  await panel.locator('input[type=checkbox]').check();
  await page.click('#bk-record-undo');
  await page.waitForSelector('#bk-record-result[data-state=undone]');
  console.log('PASS missing setting restored and undone');
  const history=await post('restore_history');
  assert.equal(history.rows.filter(r=>r.state==='applied').length,8);
  assert.equal(history.rows.filter(r=>r.state==='undone').length,5);
  assert.equal(history.rows[0].state,'undone');
  assert.doesNotMatch(JSON.stringify(history),/CANARY|example.invalid|Sample street/);
  await openTab('log');
  const card=page.locator('#bk-restores');
  await card.locator('tbody tr').first().waitFor();
  await page.click('#bk-rh-more');
  assert.equal(await card.locator('tbody tr').count(),14);
  assert.doesNotMatch(await card.innerText(),/CANARY|example.invalid|Sample street|undefined/);
  await card.screenshot({path:'screens/extra160-history.png'});
  console.log('PASS history and privacy');
};
