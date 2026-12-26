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
    const target = url(action)+params;
    const result = await (action === 'extension/module.uninstall'
      ? await request.post(target,{form:{ocn_risk_ack:'1',ocn_keep:'1'}})
      : await request.get(target)).json();
    assert.ok(result.success);
  };
  const moduleArgs = '&extension=ocn_backup&code=backup';
  let csrf;
  const install = async (zip, version) => {
    phase = 'upload '+version;
    const upload = await request.post(url('marketplace/installer.upload'), {multipart:{
      file:{name:'ocn_backup.ocmod.zip', mimeType:'application/zip', buffer:fs.readFileSync(zip)}
    }});
    assert.ok((await upload.json()).success);
    const list = await (await request.get(url('marketplace/installer.list'))).text();
    const id = list.split('<tr').find(row=>row.includes('OCN Backup')).match(/extension-install-(\d+)/)[1];
    const args = '&extension_install_id='+id;
    let next = url('marketplace/installer.install')+args+'&page=1';
    for (let i=0; next && i<20; i++) {
      const step = await (await request.get(next)).json();
      assert.ok(!step.error);
      next = step.next?.replaceAll('&amp;', '&');
    }
    assert.ok(!next);
    await command('extension/module.install',moduleArgs);
    phase = 'installed '+version;
    await page.goto(url(route));
    assert.equal(await page.locator('#menu-ocn').count(),1);
    const root = page.locator('#ocn-backup');
    csrf = await root.getAttribute('data-csrf');
    assert.equal((await root.locator('.bk-head').innerText()).match(/OCN Backup\s+(\S+)/)?.[1],version);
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
  const old = await install('/previous.zip',process.env.UPGRADE_FROM);
  let job = await post('start',{profile:'full',gzip:'1'});
  for (let step=0; step<20 && job.state!=='done'; step++) job = await post('step',{id:job.id,cursor:job.cursor});
  assert.equal(job.state,'done');
  const initial = (await post('status')).copies;
  assert.equal(initial.length,1);
  const copy = initial[0];
  assert.equal(copy.consistency,'frozen');
  assert.equal(copy.sha256,job.sha256);
  await command('extension/module.uninstall',moduleArgs);
  await command('marketplace/installer.uninstall',old);
  await command('marketplace/installer.delete',old);
  await install('/package.zip','1.0.0');
  for (const selector of ['link[href*="ocn_backup/admin/view/stylesheet/backup.css"]','script[src*="ocn_backup/admin/view/javascript/backup.js"]']) {
    assert.equal(await page.locator(selector).evaluate(node=>new URL(node.href || node.src).searchParams.get('v')), '1.0.0');
  }
  assert.deepEqual((await post('status')).copies,initial);
  const result = await post('restore',{id:copy.id,digest:copy.sha256});
  assert.equal(result.restored,copy.id);
  assert.equal(result.files,copy.files);
  phase = 'screens';
  await page.context().addCookies([{name:'language',value:'ru-ru',url:'http://shop/'}]);
  await page.reload();
  await page.click('#ocn-backup [data-tab=copies]');
  await page.waitForSelector('#bk-copies details');
  await page.click('#ocn-backup [data-tab=log]');
  await page.waitForFunction(()=>Number(document.querySelector('#bk-total').textContent)>100);
  assert.match(await page.locator('h1').innerText(), /Резервные копии/);
  if (['re1','re2'].includes(variant)) await page.locator('html').evaluate(el=>el.setAttribute('data-bs-theme','dark'));
  await page.evaluate(()=>document.fonts.ready);
  await page.locator('#content').screenshot({path:'screens/upgrade-'+variant+'-'+process.env.UPGRADE_FROM+'.png',animations:'disabled'});
  phase = 'storefront';
  const home = await request.get('http://shop/');
  assert.equal(home.status(),200);
  const html = await home.text();
  assert.ok(html.includes('</html>'));
  if (variant==='ai') assert.ok(html.includes('extension/ocn_theme_ai_simple/'));
  console.log('PASS preserved',process.env.UPGRADE_FROM,'and restored with 1.0.0',variant,copy.tables,copy.files);
}

(async()=>{
  const executablePath = '/ms-playwright/'+fs.readdirSync('/ms-playwright').find(s=>s.startsWith('chromium-'))+'/chrome-linux64/chrome';
  const browser = await chromium.launch({executablePath});
  try { await verify(browser); } finally { await browser.close(); }
})().catch(err=>{
  console.error('FAIL',phase,err.name,err.stack.match(/upgrade\.cjs:\d+/)?.[0]);
  process.exitCode=1;
});
