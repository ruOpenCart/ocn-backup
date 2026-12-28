const {chromium}=require('playwright');
const fs=require('node:fs');
const assert=require('node:assert/strict');
const base='http://shop/admin/index.php?route=';
const route='extension/ocn_backup/module/backup';
const errors=[];
let phase='launch';

async function login(browser,username) {
  const page=await browser.newPage({viewport:{width:1440,height:1024}});
  page.on('pageerror',error=>errors.push(error.name));
  phase='login '+username;
  const html=await (await page.request.get(base+'common/login')).text();
  const token=html.match(/login_token=([a-zA-Z0-9]+)/)[1];
  const login=await (await page.request.post(base+'common/login.login&login_token='+token,
    {form:{username,password:process.env.TEST_PASSWORD}})).json();
  const url=suffix=>base+route+suffix+'&user_token='+login.redirect.match(/user_token=([a-zA-Z0-9]+)/)[1];
  const root=page.locator('#ocn-backup');
  const panel=page.locator('#bk-page-version');
  async function open(lang='ru-ru') {
    await page.context().addCookies([{name:'language',value:lang,url:'http://shop/'}]);
    await page.goto(url(''));
    if(username==='admin') await page.waitForSelector('#bk-tab-schedule:not([hidden])',{timeout:45000});
    await page.locator('html').evaluate((html,dark)=>html.setAttribute('data-bs-theme',dark?'dark':'light'),lang==='en-gb');
    const tab=page.locator('#bk-tab-version');
    assert.equal((await tab.innerText()).trim(),lang==='en-gb'?'Version':'Версия');
    await page.locator('#bk-tab-create').focus();
    await page.keyboard.press('End');
    assert.equal(await tab.getAttribute('aria-selected'),'true');
    await panel.waitFor({state:'visible'});
    const docs=panel.locator('[data-component="module"]').getByRole('link',{name:lang==='en-gb'?/^Documentation/:/^Документация/});
    assert.ok(await docs.isVisible());
    assert.equal(await docs.getAttribute('href'),'https://opencart.name/projects/ocn/backup/');
    assert.equal(await docs.getAttribute('target'),'_blank');
    assert.equal(await docs.getAttribute('rel'),'noopener noreferrer');
    await page.evaluate(()=>document.fonts.ready);
  }
  async function post(action,fields={},expected=200,suffix='.release') {
    const csrf=await root.getAttribute('data-csrf');
    const response=await page.request.post(url(suffix),{form:{action,csrf,...fields},timeout:120000});
    assert.equal(response.status(),expected,action+' HTTP '+response.status());
    const data=await response.json();
    if (expected!==200) assert.ok(data.error);
    return data;
  }
  async function shot(name) {
    assert.ok(await panel.isVisible());
    assert.doesNotMatch(await root.innerText(),/user_token|login_token|csrf|password|\/var\/www|undefined/i);
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    await root.screenshot({path:'screens/version-'+process.env.ACCEPT_RUN+'-'+name+'.png',animations:'disabled'});
  }
  return {page,root,panel,open,post,shot,api:(action,fields)=>post(action,fields,200,'.api')};
}

async function info(browser,candidate=false) {
  const {page,panel,open,post,shot}=await login(browser,'admin');
  for (const lang of ['ru-ru','en-gb']) {
    phase='info '+lang;
    await open(lang);
    const text=await panel.innerText();
    for (const value of ['OCN Backup','OCN Kit','4.1.0.4','PHP','8.1']) assert.ok(text.includes(value),value);
    const moduleRow=panel.locator('[data-component="module"]');
    assert.equal(await moduleRow.locator('strong').innerText(),candidate?'1.5.0':process.env.VERSION_FROM);
    if (candidate) assert.equal(await moduleRow.locator('td:first-of-type small').count(),0,'Unexpected prerelease label');
    const help=panel.locator('[data-component="kit"] [data-bs-toggle="tooltip"]');
    await help.hover();
    const tooltip=page.locator('.tooltip-inner');
    await tooltip.waitFor({state:'visible',timeout:4000});
    assert.match(await tooltip.innerText(),lang==='ru-ru'?/встроенной библиотеки/:/shared OCN component library/);
    await shot(lang+'-tooltip');
    await page.mouse.move(1,1);
    await tooltip.waitFor({state:'hidden',timeout:4000});
    assert.equal(await panel.locator('[data-ocn-version-check]').count(),1);
    if (process.env.ACCEPT_CASE==='ai') assert.ok(await panel.locator('[data-ocn-theme-version]').isVisible());
    await shot(lang);
    if (lang==='ru-ru') {
      await panel.screenshot({path:'screens/version-'+process.env.ACCEPT_RUN+'-panel.png',animations:'disabled'});
    }
    await page.setViewportSize({width:390,height:844});
    await shot(lang+'-mobile');
    for (const url of ['https://opencart.name/projects/ocn/backup/','https://github.com/ruOpenCart/ocn-backup','https://github.com/ruOpenCart/ocn-kit','https://opencart.name/projects/ocn/kit']) {
      const link=panel.locator('a[href="'+url+'"][target="_blank"]');
      assert.ok(await link.isVisible());
      assert.equal(await link.getAttribute('rel'),'noopener noreferrer');
      await page.context().route(url,route=>route.fulfill({contentType:'text/html',body:'OCN Backup'}));
      const [popup]=await Promise.all([page.waitForEvent('popup',{timeout:5000}),link.click()]);
      await popup.waitForLoadState();
      assert.equal(popup.url(),url);
      assert.ok(await popup.evaluate(()=>window.opener===null && document.referrer===''));
      await popup.close();
      assert.ok(await panel.isVisible());
    }
    await page.setViewportSize({width:1440,height:1024});
  }
  await post('check',{csrf:'invalid'},403);
  await page.close();
  console.log('PASS Version RU/EN, desktop and mobile, compatibility, release source state and CSRF');
}

async function apply(browser) {
  const fields={version:'1.5.0',tested:'1',ocn_risk_ack:'1'};
  const observer=await login(browser,'observer');
  phase='read only';
  await observer.open();
  await observer.post('apply',fields,403);
  await observer.page.close();
  const {page,root,panel,open,post,api,shot}=await login(browser,'admin');
  phase='catalog';
  await open();
  const check=panel.locator('[data-ocn-version-check]');
  const install=panel.locator('button[data-version="1.5.0"]');
  async function catalog() {
    const reply=page.waitForResponse(r=>r.url().includes('backup.release') && r.request().method()==='POST');
    await check.click();
    const data=await (await reply).json();
    if (data.error) console.error('Catalog error',data.error);
    assert.match(data.summary,/Новая версия 1\.5\.0(?!\d|-|\.\d)/);
    assert.equal(data.current,process.env.VERSION_FROM);
    assert.ok(data.releases.find(item=>item.version==='1.5.0')?.can_update,data.releases[0]?.reason);
    await install.waitFor({state:'visible',timeout:4000});
  }
  await catalog();
  await shot('fixture');
  phase='confirmations';
  for (const missing of ['csrf','tested','ocn_risk_ack']) await post('apply',{...fields,[missing]:''},403);
  const before=await api('status');
  assert.equal(before.copies.length,1);
  assert.ok(before.schedule.enabled);
  const old=before.copies[0];
  phase='busy';
  let job=await api('start',{profile:'database'});
  assert.notEqual(job.state,'done');
  await post('apply',fields,409);
  for (let i=0;i<25 && job.state!=='done';i++) job=await api('step',{id:job.id,cursor:job.cursor});
  assert.equal(job.state,'done');
  const idle=await api('status');
  assert.equal(idle.copies.length,2);
  console.log('PASS denied without rights, CSRF, independent backup or test consent and during active backup');
  phase='manual consent';
  await catalog();
  let prompt='';
  page.once('dialog',async dialog=>{prompt=dialog.message();await dialog.dismiss();});
  await install.click();
  assert.match(prompt,/1\.5\.0(?!\d|-|\.\d)/);
  assert.match(prompt,/независимую резервную копию/);
  assert.match(prompt,/тестовом магазине/);
  phase='apply';
  page.once('dialog',dialog=>dialog.accept());
  const response=page.waitForResponse(r=>r.url().includes('backup.release') && r.request().method()==='POST');
  await install.click();
  const result=await (await response).json();
  if (result.error) console.error('Apply error',result.error);
  assert.equal(result.version,'1.5.0');
  await root.locator('.bk-head').filter({hasText:/1\.5\.0(?!\d|-|\.\d)/}).waitFor({timeout:15000});
  await page.click('#bk-tab-version');
  await shot('installed');
  phase='restore';
  const after=await api('status');
  if (['1.3.0-alpha.1','1.3.0-beta.1','1.3.0-rc.1','1.3.0','1.4.0-alpha.1','1.4.0-beta.1','1.4.0-rc.1','1.4.0','1.4.1','1.5.0-beta.1','1.5.0-rc.1'].includes(process.env.VERSION_FROM)) {
    assert.deepEqual(after.schedule,before.schedule);
  } else {
    const {heartbeat,cron_state,nearest,stats,rules,report,report_at,report_count,...saved}=after.schedule;
    assert.deepEqual(saved,before.schedule);
    assert.deepEqual({heartbeat,cron_state,nearest,stats,rules,report,report_at,report_count},
      {heartbeat:null,cron_state:'waiting',nearest:before.schedule.next,stats:[],rules:[],report:false,report_at:null,report_count:0});
  }
  assert.deepEqual(after.copies,idle.copies);
  const trial=await api('restore',{id:old.id,digest:old.sha256});
  assert.equal(trial.restored,old.id);
  assert.equal(trial.files,old.files);
  await page.close();
  console.log('PASS cancelled install, confirmed local '+process.env.VERSION_FROM+' to stable ZIP 1.5.0, old copies preserved and restored');
}

(async()=>{
  const executablePath='/ms-playwright/'+fs.readdirSync('/ms-playwright').find(s=>s.startsWith('chromium-'))+'/chrome-linux64/chrome';
  const browser=await chromium.launch({executablePath});
  try {
    if (['info','candidate'].includes(process.argv[2])) await info(browser,process.argv[2]==='candidate'); else await apply(browser);
    assert.deepEqual(errors,[]);
  } finally {await browser.close();}
})().catch(error=>{
  console.error('FAIL',phase,error.name,error.stack.match(/version\.cjs:\d+/)?.[0],error.name==='AssertionError'?error.message.slice(0,90):'');
  process.exitCode=1;
});
