const {chromium} = require('playwright');
const fs = require('node:fs');
const assert = require('node:assert/strict');
const base = 'http://shop/admin/index.php?route=';
const route = 'extension/ocn_backup/module/backup';
let phase = 'launch';
async function login(page, username) {
  const request = page.request;
  const login = await (await request.get(base + 'common/login')).text();
  const token = login.match(/login_token=([a-zA-Z0-9]+)/)[1];
  const result = await (await request.post(base + 'common/login.login&login_token=' + token,
    {form:{username, password:process.env.TEST_PASSWORD}})).json();
  const auth = result.redirect.match(/user_token=([a-zA-Z0-9]+)/)[1];
  return path => base + path + '&user_token=' + auth;
}

const local = 'http://127.0.0.1:8797/';
const prefix = '/screens/rescue-'+process.env.RESCUE_CASE+'-';
const shot = (page, name) => page.screenshot({path:prefix+name+'.png', fullPage:true});
async function run(browser) {
  const page = await browser.newPage({viewport:{width:1280,height:890}});
  page.setDefaultTimeout(45000);
  phase = 'admin offline';
  assert.equal((await page.request.get('http://shop/admin/')).status(),503);
  const key = fs.readFileSync('/handoff/key','utf8').trim();
  assert.equal(key.length,48);
  phase='login';
  const submit = async selector => {
    const [response] = await Promise.all([page.waitForResponse(r=>r.request().isNavigationRequest()), page.locator(selector).click()]);
    console.log(phase, response.status());
    await page.waitForLoadState();
    assert.ok(response.ok());
  };
  await page.goto(local);
  await page.fill('#key', key);
  await submit('form button');
  await page.locator('summary').click();
  await shot(page,'preview');
  const other = await browser.newPage();
  await other.goto(local);
  await other.fill('#key',key);
  const replay = await Promise.all([other.waitForResponse(r=>r.request().isNavigationRequest()), other.locator('form button').click()]);
  assert.equal(replay[0].status(),403);
  await other.close();
  assert.equal((await page.request.post(local,{form:{action:'activate',csrf:'invalid'}})).status(),403);
  phase='rehearse';
  await submit('button[form=operation]');
  assert.equal(await page.getAttribute('#confirm','pattern'),'1');
  await page.locator('summary').click();
  await shot(page,'tested');
  await page.fill('#confirm','1');
  await page.check('[name=tested]');
  await page.check('[name=accept]');
  phase='activate';
  await submit('button[form=operation]');
  assert.equal(await page.locator('#operation input[name=action]').inputValue(),'rollback');
  await shot(page,'active');
  phase='store';
  const store = await browser.newPage({viewport:{width:1350,height:830}});
  await store.goto('http://shop/');
  assert.ok(await store.locator('#common-home').count());
  assert.ok(await store.locator('#content a[href*="product/product"]').count());
  await shot(store,'store');
  phase='admin login';
  const url = await login(store,'admin');
  phase='order 401';
  await store.goto(url('sale/order.info')+'&order_id=401');
  const items = store.locator('#order-product');
  assert.match(await items.innerText({timeout:5000}), /Synthetic product/);
  await items.locator('xpath=ancestor::table[1]').screenshot({path:prefix+'order.png'});
  console.log('PASS active storefront, login and order 401');
  await store.close();
  phase='rollback';
  await page.check('[name=tested]');
  await page.check('[name=accept]');
  await submit('button[form=operation]');
  assert.equal((await page.request.get('http://shop/admin/')).status(),503);
  await page.goto(local+'?lang=en');
  assert.match(await page.locator('h1').innerText(), /Previous state restored/);
  await shot(page,'rollback');
  phase='close';
  await submit('.actions form button');
  await page.waitForTimeout(800);
  await assert.rejects(page.request.get(local,{timeout:1500}));
  console.log('PASS single use, CSRF, rollback, shutdown');
}
(async()=>{
  const executablePath = '/ms-playwright/'+fs.readdirSync('/ms-playwright').find(s=>s.startsWith('chromium-'))+'/chrome-linux64/chrome';
  const browser = await chromium.launch({executablePath});
  try { await run(browser); } finally {await browser.close();}
})().catch(err=>{
  console.error('FAIL',phase,err.name,err.stack.match(/rescue\.cjs:\d+/)?.[0]);
  process.exitCode=1;
});
