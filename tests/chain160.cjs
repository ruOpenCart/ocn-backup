const assert=require('node:assert/strict');
module.exports=async(page,post,openTab)=>{
  const status=await post('status');
  const delta=status.copies.find(p=>p.parent&&p.profile==='custom'&&p.files>1000&&status.copies.some(c=>c.parent===p.id));
  assert.ok(delta);
  const result=await post('chain',{id:delta.id});
  assert.equal(result.status,'ok');
  assert.equal(Object.keys(result.groups).length,8);
  assert.equal(status.schedule.chain_span,3);
  const cfg={enabled:1,profile:'full',tested:1,time:'03:00',daily:1,weekly:0};
  await post('schedule',{...cfg,chain_span:2},409);
  const shot=async (el,name)=>el.screenshot({path:'screens/chain160-'+name+'.png',animations:'disabled'});
  for(const lang of ['ru-ru','en-gb']){
    await page.context().addCookies([{name:'language',value:lang,url:'http://shop/'}]);
    await page.reload();
    if(lang==='en-gb')await page.locator('html').evaluate(el=>el.setAttribute('data-bs-theme','dark'));
    await openTab('copies');
    const row=page.locator('#bk-copies > div').filter({has:page.locator('details code',{hasText:delta.sha256})});
    assert.equal(await row.locator('[data-action=delete]').count(),0);
    await row.getByRole('button',{name:/Проверить цепочку|Check chain/}).click();
    const report=row.locator('.bk-chain-report[data-state=ok]');
    await report.waitFor({timeout:60000});
    assert.equal(await report.locator('.bk-chain-table > div').count(),9);
    assert.doesNotMatch(await report.innerText(),/undefined|NaN|token/i);
    await shot(report,lang);
    if(lang==='ru-ru'){
      await page.setViewportSize({width:390,height:844});
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
      await shot(report,'mobile');
      await page.setViewportSize({width:1440,height:1024});
      await openTab('schedule');
      await page.waitForSelector('#bk-chain-span');
      assert.equal(await page.inputValue('#bk-chain-span'),'3');
      await page.selectOption('#bk-chain-span','7');
      await page.check('#bk-enabled');
      assert.ok(await page.isVisible('#bk-tested'));
      await page.locator('#bk-tested').evaluate(el=>el.click());
      await page.click('#bk-save-schedule');
      await page.waitForFunction(()=>document.querySelector('#bk-schedule-result').textContent.length>0);
      assert.equal((await post('status')).schedule.chain_span,7);
      await shot(page.locator('#bk-chain-policy'),'policy');
    }
  }
  console.log('PASS chain reports, parent protected, RU/EN, mobile, save interval');
};
