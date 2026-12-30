const assert=require('node:assert/strict');
module.exports=async(page,post,openTab)=>{
  const data=await post('destinations',{op:'status'});
  assert.equal(data.rows.s3.s3.reused,1);
  assert.equal(data.rows.minio.reason,'quota');
  assert.doesNotMatch(JSON.stringify(data),/test\.invalid|vault\.key|\/var\/www|password/);
  for (const lang of ['ru-ru','en-gb']) {
    await page.context().addCookies([{name:'language',value:lang,url:'http://shop/'}]);
    await page.reload();
    if(lang==='en-gb')await page.locator('html').evaluate(el=>el.setAttribute('data-bs-theme','dark'));
    await openTab('services');
    const root=page.locator('#bk-destinations');
    await root.locator('progress').waitFor();
    const grid=root.locator('.row').filter({has:page.locator('progress')}).first();
    assert.match(await grid.innerText(),lang==='ru-ru'?/Проверено частей/:/Parts verified/);
    const shot=async(el,n)=>el.screenshot({path:'screens/s3160-'+n+'.png',animations:'disabled'});
    await shot(grid,lang);
    if(lang==='en-gb'){
      await page.setViewportSize({width:390,height:844});
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
      await shot(grid.locator('.border.rounded.p-3').first(),'mobile');
    }
  }
  console.log('PASS RU EN mobile quota, resumption and restore status');
};