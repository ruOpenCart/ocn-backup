const assert=require('node:assert/strict');
module.exports=async(page,post,openTab,phase)=>{
  const data=await post('destinations',{op:'status'});
  const denied=phase==='denied';
  const row=data.rows.sftp;
  if(denied) assert.equal(row.reason,'revoked');
  else {
    assert.equal(row.sftp.reused,1);
    assert.equal(row.probe,'passed');
  }
  assert.doesNotMatch(JSON.stringify(data),/openssh|sftp\.key|SHA256:|\/var\/www|password/);
  for (const lang of denied?['ru-ru']:['ru-ru','en-gb']) {
    await page.context().addCookies([{name:'language',value:lang,url:'http://shop/'}]);
    await page.reload();
    if(lang==='en-gb')await page.locator('html').evaluate(el=>el.setAttribute('data-bs-theme','dark'));
    await openTab('services');
    const card=page.locator('#bk-destinations .border.rounded.p-3').filter({has:page.locator('[data-sftp]')});
    await card.waitFor({timeout:8000});
    if(denied) assert.doesNotMatch(await card.innerText(),/Готово|Ключ сервера проверен/);
    assert.match(await card.innerText(),denied?/Сверьте отпечаток/:lang==='ru-ru'?/Ключ сервера проверен/:/Host key verified/);
    const shot=async n=>card.screenshot({path:'screens/sftp160-'+n+'.png',animations:'disabled'});
    await shot(denied?'denied':lang);
    if(!denied&&lang==='ru-ru'){
      await page.setViewportSize({width:390,height:844});
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
      await shot('mobile');
      await page.setViewportSize({width:1440,height:1024});
    }
  }
  console.log('PASS SFTP UI '+phase);
};