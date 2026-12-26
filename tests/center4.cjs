const { chromium } = require('playwright');
const fs = require('node:fs');
const assert = require('node:assert/strict');
const admin = 'http://shop/admin/index.php?route=';
const route = 'extension/ocn_backup/module/backup';
const variant = process.env.ACCEPT_CASE;
let phase = 'launch';

async function verify(browser) {
  const page = await browser.newPage({viewport: {width:1440, height:1024}});
  const request = page.request;
  phase = 'login';
  const form = await (await request.get(admin+'common/login')).text();
  const token = form.match(/login_token=([a-zA-Z0-9]+)/)[1];
  const login = await (await request.post(admin+'common/login.login&login_token='+token,
    {form:{username:'admin', password:process.env.TEST_PASSWORD}})).json();
  const auth = login.redirect.match(/user_token=([a-zA-Z0-9]+)/)[1];
  const url = path => admin + path + '&user_token=' + auth;
  const command = async (action, params) => {
    phase = action;
    const result = await (await request.get(url(action)+params)).json();
    assert.ok(result.success);
  };
  const moduleArgs = '&extension=ocn_backup&code=backup';
  let csrf;
  const install = async (zip, version, updater=false) => {
    phase = 'upload '+version;
    const upload = await request.post(url('marketplace/installer.upload'), {multipart:{
      file:{name:updater?'ocn_updater.ocmod.zip':'ocn_backup.ocmod.zip', mimeType:'application/zip', buffer:fs.readFileSync(zip)}
    }});
    assert.ok((await upload.json()).success);
    let id;
    for(let p=1;p<=6 && !id;p++){
      const list = await (await request.get(url('marketplace/installer.list')+'&page='+p)).text();
      const row=list.split('<tr').find(row=>row.includes(updater?'Updater':'OCN Backup'));
      id=row?.match(/extension-install-(\d+)/)?.[1];
    }
    assert.ok(id);
    const args = '&extension_install_id='+id;
    let next = url('marketplace/installer.install')+args+'&page=1';
    for (let i=0; next && i<20; i++) {
      const step = await (await request.get(next)).json();
      assert.ok(!step.error);
      next = step.next?.replaceAll('&amp;', '&');
    }
    assert.ok(!next);
    if (updater) return;
    await command('extension/module.install',moduleArgs);
    phase = 'installed '+version;
    await page.goto(url(route));
    assert.equal(await page.locator('#menu-ocn').count(),1);
    const root = page.locator('#ocn-backup');
    csrf = await root.getAttribute('data-csrf');
    assert.ok((await page.locator('#content').innerText()).includes(version));
    console.log('PASS installed',version);
    return args;
  };
  const post = async (action, fields={}) => {
    phase = action;
    const result = await request.post(url(route+'.api'),{form:{action,csrf,...fields},timeout:120000});
    if (result.status()!==200) console.error(action,result.status());
    assert.equal(result.status(),200);
    return result.json();
  };
  const center = 'extension/ocn_updater/other/updater';
  await page.context().addCookies([{name:'language',value:'ru-ru',url:'http://shop/'}]);
  if (variant==='re1') await install('screens/updater4.zip','updater',true);
  await command('extension/other.install','&extension=ocn_updater&code=updater');
  phase='optional integration';
  const first=await page.goto(url(center));
  console.log('Center HTTP',first.status());
  assert.equal(first.status(),200);
  assert.equal(await page.locator('#ocn-backup-policy').count(),0);
  await install('/package.zip','1.0.0-beta.4');
  phase='policy';
  await page.goto(url(center));
  const policy=page.locator('#ocn-backup-policy');
  const current=page.locator('[aria-labelledby="updater-state"] dd').first();
  const apply=page.locator('#confirm-apply');
  assert.match(await policy.innerText(), /OCN Backup/);
  console.log('PASS policy',variant,await page.locator('#updater-state').innerText(),await current.innerText());
  const shot=async name=>{
    await page.evaluate(()=>{window.scrollTo(0,0); return document.fonts.ready;});
    assert.doesNotMatch(await page.locator('#content').innerText(), /user_token|login_token|OCN_RESTORE_PASSWORD/);
    const box=await page.locator('#content').boundingBox();
    await page.screenshot({path:'screens/'+process.env.ACCEPT_RUN+'-'+name+'.png',animations:'disabled',
      clip:{x:box.x,y:box.y,width:box.width,height:variant==='re2'?1000:920}});
  };
  await shot('policy');
  if (variant==='re2') {
    assert.equal(await current.innerText(),'4.1.0.4.RE2');
    assert.equal(await apply.count(),0);
    const blocked=await request.post(url(center+'.apply'),{form:{confirm:'1',revision:'0'.repeat(64)}});
    assert.match(await blocked.text(),/Состояние магазина изменилось|store has changed|operation is unavailable/i);
    assert.equal((await post('status')).copies.length,0);
    await page.context().addCookies([{name:'language',value:'en-gb',url:'http://shop/'}]);
    await page.goto(url(center));
    assert.match(await policy.innerText(), /OCN Backup.+(?:backup|copy|snapshot)/i);
    await shot('en');
    console.log('PASS no redundant patch, stale plan rejected');
    return;
  }
  const submit=async()=>{
    await apply.check();
    await Promise.all([
      page.waitForNavigation({timeout:180000}),
      page.locator('form:has(#confirm-apply) button').click({timeout:180000})
    ]);
  };
  let job=await post('start',{profile:'database'});
  phase='reject busy';
  await submit();
  assert.equal(await current.innerText(),'4.1.0.4.RE1');
  assert.match(await page.locator('#content > .container-fluid > .alert-danger').innerText(),/OCN Backup/);
  assert.equal((await post('status')).copies.length,0);
  await shot('blocked');
  console.log('PASS busy job prevented patch before write');
  for (let step=0; step<20 && job.state!=='done'; step++) job = await post('step',{id:job.id,cursor:job.cursor});
  assert.equal(job.state,'done');
  phase='apply';
  await submit();
  console.log('After submit',await page.locator('#updater-state').innerText(),await current.innerText());
  await shot('result');
  assert.equal(await current.innerText(),'4.1.0.4.RE2');
  const id=await page.locator('#ocn-backup-result code').innerText();
  const copies=(await post('status')).copies;
  assert.equal(copies.length,2);
  const copy=copies.find(row=>row.id===id);
  assert.equal(copy.profile,'full');
  assert.equal(copy.consistency,'frozen');
  const result=await post('restore',{id,digest:copy.sha256});
  assert.equal(result.restored,id);
  assert.equal(result.files,copy.files);
  const home=await request.get('http://shop/');
  assert.equal(home.status(),200);
  assert.ok((await home.text()).includes('</html>'));
  console.log('PASS automatic point, trial restore and storefront',copy.tables,copy.files);
}

(async()=>{
  const executablePath = '/ms-playwright/'+fs.readdirSync('/ms-playwright').find(s=>s.startsWith('chromium-'))+'/chrome-linux64/chrome';
  const browser = await chromium.launch({executablePath});
  try { await verify(browser); } finally { await browser.close(); }
})().catch(err=>{
  console.error('FAIL',phase,err.name,err.stack.match(/center4\.cjs:\d+/)?.[0]);
  process.exitCode=1;
});
