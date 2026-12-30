const assert=require('node:assert/strict');
module.exports=async (page,form,post)=>{
  await page.click('#bk-record-apply');
  await page.waitForSelector('#bk-record-result[data-state=pending]');
  const capture=async name=>form.screenshot({path:'screens/'+process.env.ACCEPT_RUN+'-record-'+name+'.png'});
  const product=await form.locator('select').first().inputValue()==='product';
  if(product)await capture('queue');
  let queued;
  const until=Date.now()+90000;
  while(Date.now()<until){
    const result=await post('status');
    if(result.paused){await page.waitForTimeout(1500);continue;}
    const job=result.job;
    assert.ok(job.background);
    queued??=job;
    assert.equal(job.id,queued.id);
    assert.notEqual(job.state,'failed');
    if(job.state==='done')break;
    await page.waitForTimeout(750);
  }
  await page.click('#bk-record-check');
  await page.waitForSelector('#bk-record-result[data-state=ready] .bx-safety');
  assert.ok(await page.isDisabled('#bk-record-apply'));
  assert.equal(await form.locator('.bx-safety small').first().innerText(),queued.id);
  if(product)await capture('confirm');
  await form.locator('input[type=checkbox]').check();
  await page.click('#bk-record-apply');
};
