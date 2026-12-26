const {chromium} = require('playwright');
const fs = require('node:fs');
const assert = require('node:assert/strict');
const base = 'http://shop/admin/index.php?route=';
const route = 'extension/ocn_backup/module/backup';
let phase = 'launch';
async function verifyTabs(page) {
  const tabs=page.locator('#ocn-backup [role=tab][data-tab]');
  const names=['create','copies','schedule','cloud','history','log','wizard','version'];
  assert.deepEqual(await tabs.evaluateAll(nodes=>nodes.map(n=>n.dataset.tab)),names);
  await page.waitForSelector('#bk-tab-cloud');
  await page.waitForSelector('#bk-tab-schedule');
  await tabs.first().focus();
  const selected=async name=>{
    phase='navigation '+name;
    const state=await tabs.evaluateAll(nodes=>nodes.map(n=>{
      const panel=document.getElementById(n.getAttribute('aria-controls'));
      return {
        name:n.dataset.tab,selected:n.getAttribute('aria-selected')==='true',
        focus:n===document.activeElement,stop:n.tabIndex===0,
        visible:!!panel?.getClientRects().length,
        linked:panel?.getAttribute('role')==='tabpanel' && panel.getAttribute('aria-labelledby')===n.id
      };
    }));
    assert.ok(state.every(t=>t.linked));
    for (const flag of ['selected','focus','stop','visible']) {
      assert.deepEqual(state.filter(t=>t[flag]).map(t=>t.name),[name],flag);
    }
    assert.ok(await page.locator('#bk-risk').isVisible());
  };
  await selected('create');
  for (const name of names.slice(1)) {
    await page.keyboard.press('ArrowRight');
    await selected(name);
  }
  for (const [key,name] of [['Home','create'],['End','version'],['ArrowLeft','wizard'],['Home','create']]) {
    await page.keyboard.press(key);
    await selected(name);
  }
  await page.setViewportSize({width:390,height:844});
  for (const tab of await tabs.all()) {
    await tab.click();
    assert.equal(await tab.getAttribute('aria-selected'),'true');
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
  }
  await page.setViewportSize({width:1440,height:1024});
  await page.click('#ocn-backup [data-tab=wizard]');
  console.log('PASS tabs, active panel, keyboard, mobile');
}
async function login(page, username) {
  const request = page.request;
  const login = await (await request.get(base + 'common/login')).text();
  const token = login.match(/login_token=([a-zA-Z0-9]+)/)[1];
  const result = await (await request.post(base + 'common/login.login&login_token=' + token,
    {form:{username, password:process.env.TEST_PASSWORD}})).json();
  const auth = result.redirect.match(/user_token=([a-zA-Z0-9]+)/)[1];
  return path => base + path + '&user_token=' + auth;
}
async function run(browser) {
  for (const username of ['admin','observer']) {
    const page = await browser.newPage({viewport:{width:1440,height:1024}});
    const errors = [];
    page.on('pageerror',e=>errors.push(e.name));
    const link = await login(page,username);
    for (const lang of username==='admin'?['ru-ru','en-gb']:['ru-ru']) {
      phase = 'diagnostics '+username+' '+lang;
      await page.context().addCookies([{name:'language',value:lang,url:'http://shop/'}]);
      await page.goto(link(route));
      const csrf = await page.locator('#ocn-backup').getAttribute('data-csrf');
      const call = (action,token=csrf) => page.request.post(link(route+'.api'),{form:{csrf:token,action}});
      assert.equal((await call('diagnostics','wrong')).status(),403);
      const before = await (await call('status')).json();
      const data = await (await call('diagnostics')).json();
      assert.deepEqual(Object.keys(data).sort(),['checks','free','memory','php','seconds']);
      assert.match(data.memory,/^(?:-1|[0-9]+[KMG]?)$/);
      assert.ok(Number.isInteger(data.seconds) && data.seconds>=0);
      assert.match(await page.locator('#bk-cloud > summary').textContent(),lang==='en-gb'?/experimental feature/:/экспериментальная функция/);
      assert.ok(data.free>16777216 && /^8\.\d+\.\d+$/.test(data.php));
      assert.equal(Object.keys(data.checks).length,16);
      for (const [key,value] of Object.entries(data.checks)) {
        const right = ['create','download','restore','delete','schedule','history'].includes(key);
        assert.equal(value,!right || username==='admin',key);
      }
      if (lang==='en-gb') await page.locator('html').evaluate(el=>el.setAttribute('data-bs-theme','dark'));
      const wizard = page.locator('#bk-wizard');
      if (username==='admin') await verifyTabs(page);
      else await page.click('#ocn-backup [data-tab=wizard]');
      await page.waitForSelector('#bk-w-list span');
      await page.evaluate(()=>document.fonts.ready);
      for (const [i,key] of ['server','rights','cron'].entries()) {
        phase = key+' '+username+' '+lang;
        if (i) await page.click('#bk-w-next');
        const text = await wizard.innerText();
        assert.doesNotMatch(text,/undefined|user_token|login_token|\/var\/www|password|csrf/i);
        assert.equal(await wizard.locator('#bk-w-list > div').count(),[6,7,3][i]);
        assert.equal(await page.locator('#bk-w-host').isVisible(),i===0);
        if (i!==1) assert.match(text,/SSH.*cron/);
        if (i===0) {
          assert.match(text,/memory_limit/);
          assert.match(text,/max_execution_time/);
          const unlimited = lang==='en-gb'?'No PHP limit':'Без лимита PHP';
          assert.equal(await page.locator('#bk-w-memory').innerText(),data.memory==='-1'?unlimited:data.memory);
          assert.equal(await page.locator('#bk-w-time').innerText(),data.seconds===0?unlimited:data.seconds+(lang==='en-gb'?' s':' с'));
        }
        if (username==='admin' || i===1) await page.locator('#ocn-backup').screenshot({path:'screens/wizard-'+process.env.ACCEPT_RUN+'-'+username+'-'+lang+'-'+key+'.png',animations:'disabled'});
        await page.setViewportSize({width:390,height:844});
        assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
        await page.setViewportSize({width:1440,height:1024});
      }
      await page.click('#bk-w-prev');
      await wizard.locator('[data-step="2"]').click();
      await page.click('#bk-w-refresh');
      await page.waitForSelector('#bk-w-refresh:enabled');
      await page.click('#bk-w-schedule');
      await page.waitForSelector('#bk-schedule[open]');
      assert.equal(await page.locator('[data-tab=schedule]').getAttribute('aria-selected'),'true');
      await page.click('#ocn-backup [data-tab=wizard]');
      await page.click('#bk-w-profiles');
      assert.equal(await page.locator('[data-tab=create]').getAttribute('aria-selected'),'true');
      assert.ok(await wizard.isHidden());
      assert.deepEqual((await (await call('status')).json()).schedule,before.schedule);
    }
    assert.deepEqual(errors,[]);
    await page.close();
  }
  console.log('PASS Wizard diagnostics, admin and observer privileges, CSRF, fresh cron, both languages, both themes, mobile, no schedule changes');
}
(async()=>{
  const executablePath = '/ms-playwright/'+fs.readdirSync('/ms-playwright').find(s=>s.startsWith('chromium-'))+'/chrome-linux64/chrome';
  const browser = await chromium.launch({executablePath});
  try { await run(browser); } finally {await browser.close();}
})().catch(err=>{
  console.error('FAIL',phase,err.name,err.stack.match(/wizard\.cjs:\d+/)?.[0],err.name==='AssertionError'?err.message.slice(0,40):'');
  process.exitCode=1;
});
