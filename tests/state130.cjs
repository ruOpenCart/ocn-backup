const assert = require('node:assert/strict');
const fs = require('node:fs');
const {chromium} = require('playwright');

async function showState(browser) {
  assert.match(process.env.ACCEPT_RUN, /^bkstate130[a-f0-9]{12}$/);
  const page = await browser.newPage({viewport:{width:1440,height:1024}});
  const base = 'http://shop/admin/index.php?route=';
  const html = await (await page.request.get(base+'common/login')).text();
  const nonce = html.match(/login_token=([a-zA-Z0-9]+)/)[1];
  const login = await (await page.request.post(base+'common/login.login&login_token='+nonce,
    {form:{username:'admin',password:process.env.TEST_PASSWORD}})).json();
  const token = login.redirect.match(/user_token=([a-zA-Z0-9]+)/)[1];
  await page.context().addCookies([{name:'language',value:'ru-ru',url:'http://shop/'}]);
  await page.goto(base+'extension/ocn_backup/module/backup&user_token='+token);
  const root = page.locator('#ocn-backup');
  await root.locator('.bk-head').filter({hasText:'1.3.0'}).waitFor();
  assert.doesNotMatch(await root.locator('.bk-head').innerText(),/1\.3\.0-/);
  async function shot(name) {
    await page.evaluate(()=>document.fonts.ready);
    const text = await root.innerText();
    assert.doesNotMatch(text,/user_token|login_token|csrf|test\.invalid|password|\/var\/www|https?:\/\/|undefined/i);
    assert.ok(!text.includes(token) && !text.includes(process.env.TEST_PASSWORD));
    await root.screenshot({path:'screens/state130-'+name+'.png',animations:'disabled'});
  }
  await page.locator('#bk-tab-services').click();
  const destinations = page.locator('#bk-destinations');
  await destinations.locator('input[value=s3]').waitFor();
  for (const name of ['s3','webdav']) assert.ok(await destinations.locator('input[value='+name+']').isChecked());
  assert.equal(await destinations.getByText('В очереди · 1',{exact:true}).count(),2);
  assert.equal(await destinations.locator('input[type=number]').inputValue(),'32768');
  await shot('mock-destinations');
  await page.locator('#bk-tab-copies').click();
  await page.locator('#bk-trash summary').click();
  await page.locator('#bk-trash .bk-trash-row').waitFor();
  assert.equal(await page.locator('#bk-trash .bk-trash-row').count(),1);
  assert.equal(await page.locator('#bk-amount').innerText(),'2');
  await shot('trash');
  console.log('PASS stable UI with RC mock destinations, queue counts, rate, copies and trash');
}

(async()=>{
  const executablePath='/ms-playwright/'+fs.readdirSync('/ms-playwright').find(s=>s.startsWith('chromium-'))+'/chrome-linux64/chrome';
  const browser=await chromium.launch({executablePath});
  try { await showState(browser); } finally {await browser.close();}
})().catch(e=>{
  console.error('FAIL state130 UI',e.name,e.stack.match(/state130\.cjs:\d+/)?.[0]);
  process.exitCode=1;
});
