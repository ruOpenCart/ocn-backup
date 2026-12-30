const assert=require('node:assert/strict');
module.exports=async (page,post,openTab)=>{
  const data=await post('restore_history');
  const {rows,now}=data;
  assert.equal(rows.length,11);
  assert.equal(rows.filter(r=>r.state==='applied').length,6);
  assert.equal(rows.filter(r=>r.state==='undone').length,3);
  assert.equal(rows.filter(r=>r.window==='reversed').length,3);
  assert.equal(rows.filter(r=>r.state==='failed'&&r.reverse).length,1);
  assert.equal(rows.at(-1).type,'trial');
  assert.equal(rows[0].type,'order');
  assert.equal(rows[0].window,'open');
  assert.ok(rows[0].until>now && rows[0].until<=now+300);
  assert.equal(rows.filter(r=>r.window==='open').length,1);
  for(const row of rows){
    assert.deepEqual(Object.keys(row).sort(),['at','point','reverse','state','type','until','window']);
    assert.match(row.point,/^[a-f0-9]{12}$/);
    assert.ok(row.until===null || (row.until>row.at && row.until-row.at<=300));
  }
  await post('restore_history',{csrf:'wrong'},403);
  const card=page.locator('#bk-restores');
  const capture=async name=>{
    await page.evaluate(()=>document.fonts.ready);
    assert.doesNotMatch(await card.innerText(),/undefined|user_token|login_token|@|Fixture|RC28|Demo|\.jpg|\.php|probe-secret/i);
    await card.screenshot({path:'screens/history160-'+name+'.png'});
  };
  await openTab('log');
  await card.locator('[data-window=open]').waitFor();
  assert.equal(await card.locator('tbody tr').count(),8);
  await capture('ru');
  await page.click('#bk-rh-more');
  assert.equal(await card.locator('tbody tr').count(),11);
  await page.selectOption('#bk-rh-type','order');
  assert.equal(await card.locator('tbody tr').count(),3);
  await page.setViewportSize({width:390,height:844});
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
  await capture('mobile');
  await page.selectOption('#bk-rh-state','failed');
  assert.ok(await card.locator('table').isHidden());
  await page.setViewportSize({width:1440,height:1024});
  await page.context().addCookies([{name:'language',value:'en-gb',url:'http://shop/'}]);
  await page.reload();
  await page.locator('html').evaluate(el=>el.setAttribute('data-bs-theme','dark'));
  await openTab('log');
  await card.locator('[data-window=open]').waitFor();
  await capture('en-dark');
  console.log('PASS 11 events, applied/undo/failure, privacy, deadlines, pagination, filters, reload, RU/EN, 390px');
};
