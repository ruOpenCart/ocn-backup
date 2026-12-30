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
async function run(browser) {
  const page = await browser.newPage({viewport:{width:1440,height:1024},locale:'en-GB'});
  page.setDefaultTimeout(30000);
  const request = page.request;
  if (process.env.ACCEPT_CASE && !['group170','ready160','sftp160','s3160','chain160','file160','extra','fields','beta-apply'].includes(process.argv[2])) {
    phase = 'storefront';
    const home = await request.get('http://shop/');
    assert.equal(home.status(),200);
    const html = await home.text();
    assert.ok(html.includes('</html>'));
    if (process.env.ACCEPT_CASE==='ai') assert.ok(html.includes('extension/ocn_theme_ai_simple/'));
  }
  phase = 'login';
  const url = await login(page, 'admin');
  if (process.argv[2]==='remove-package') {
    phase = 'remove-package';
    const list = await (await request.get(url('marketplace/installer.list'))).text();
    const id = list.split('<tr').find(row=>row.includes('OCN Backup')).match(/extension-install-(\d+)/)[1];
    const removed = await request.get(url('marketplace/installer.uninstall')+'&extension_install_id='+id);
    assert.ok((await removed.json()).success);
    console.log('PASS package uninstall');
    return;
  }
  const report = ['group170','beta160-rollback','beta160-after','ready160','sftp160','s3160','chain160','file160','extra','fields','beta-apply','report','cloud','interrupted','history-after','probe-ok','probe-failed'].includes(process.argv[2]);
  if (!report) {
  if (!(process.argv[2]==='beta160-before' && ['re5','re6'].includes(process.env.ACCEPT_CASE))) {
  phase = 'upload';
  const upload = await request.post(url('marketplace/installer.upload'), {multipart:{
    file:{name:'ocn_backup.ocmod.zip', mimeType:'application/zip', buffer:fs.readFileSync('/package.zip')}
  }});
  assert.ok((await upload.json()).success);
  phase = 'list';
  const list = await (await request.get(url('marketplace/installer.list'))).text();
  const id = list.split('<tr').find(row=>row.includes('OCN Backup')).match(/extension-install-(\d+)/)[1];
  phase = 'install';
  let next = url('marketplace/installer.install') + '&extension_install_id=' + id + '&page=1';
  for (let i=0; next && i<20; i++) {
    const step = await (await request.get(next)).json();
    assert.ok(!step.error);
    next = step.next?.replaceAll('&amp;', '&');
  }
  assert.ok(!next);
  }
  phase = 'module';
  const response = await request.get(url('extension/module.install') + '&extension=ocn_backup&code=backup');
  assert.ok((await response.json()).success);
  console.log('PASS installed ZIP');
  }
  phase = 'editor';
  const errors = [];
  page.on('pageerror', err=>errors.push(err.name));
  await page.goto(url(route));
  const root = page.locator('#ocn-backup');
  const openTab = async name => {
    const tab = root.locator('[data-tab="'+name+'"]');
    await tab.click();
    assert.equal(await tab.getAttribute('aria-selected'),'true');
    assert.ok(await page.locator('#bk-risk').isVisible());
  };
  assert.equal(await page.locator('#menu-ocn').count(), 1);
  const csrf = await root.getAttribute('data-csrf');
  const post = async (action, fields={}, status=200) => {
    const timeout = ['step','download','restore','entity_apply'].includes(action) ? 120000 : 30000;
    const res = await request.post(url(route+'.api'),{form:{action,csrf,...fields},timeout});
    if (action==='status' && res.status()===503 && process.env.ACCEPT_RUN?.startsWith('safety160-')) {
      return {paused:true};
    }
    if (res.status()!==status) console.log('HTTP',action,res.status());
    assert.equal(res.status(),status);
    return action === 'download' ? res.body() : res.json();
  };
  phase = 'rights';
  assert.equal(await root.getAttribute('data-create'),'1');
  await post('start',{csrf:'invalid'},403);
  phase='observer';
  const observer = await browser.newPage();
  const read = await login(observer,'observer');
  await observer.goto(read(route));
  const viewer = await observer.locator('#ocn-backup').getAttribute('data-csrf',{timeout:4000});
  for (const action of ['start','step','download','restore','delete','schedule','acknowledge','history','capture','changes','diff','compare','browse','storage_test','single_file','file_plan','file_prepare','file_apply','file_check','file_undo','file_resume','transfer_items','protect','undo','purge','rules','destinations','entity_batch','entity_plan','entity_prepare','entity_check','entity_result','entity_apply','entity_undo','restore_history','budget']) {
    const res = await observer.request.post(read(route+'.api'),{form:{action,csrf:viewer}});
    assert.equal(res.status(),403);
  }
  assert.equal(await observer.locator('#bk-restores').count(),0);
  await observer.close();
  if(process.argv[2]==='group170'){
    const status=await post('status');
    assert.equal(status.copies.length,4);
    const blocked=await post('entity_batch',{phase:'plan',kind:'product',ids:'97003,97004'});
    assert.equal(blocked.state,'blocked');
    await post('entity_batch',{phase:'apply',kind:'category',ids:'97005,97006'},409);
    await page.context().addCookies([{name:'language',value:'ru-ru',url:'http://shop/'}]);
    await page.evaluate(point=>sessionStorage.setItem('ocn-backup-batch:'+location.pathname,JSON.stringify({kind:'category',phase:'resume',point,ids:'97005,97006',digest:''})),status.copies[0].id);
    await page.reload();await openTab('copies');
    await page.waitForSelector('#bk-cmp-a option:nth-child(4)',{state:'attached'});
    await page.locator('#bk-comparison summary').click();
    await page.locator('#bk-cmp-a').selectOption({index:3});
    await page.locator('#bk-compare').click();
    await page.waitForSelector('.bk-delta');
    await page.locator('#bk-comparison').screenshot({path:'screens/stable170-stock-compare.png'});
    const found=await post('entity_batch',{phase:'search',kind:'category',query:'Demo'});
    assert(found.rows.some(x=>x.id===97006)&&!found.rows.some(x=>x.id===97005));
    await page.locator('.bx-entity > summary').click();
    const group=page.locator('#bk-batch');
    await group.locator('summary').click();
    await group.getByText('Проверить прерванную операцию').click();
    await group.getByText(/Запись заблокирована/).waitFor({timeout:6000});
    await group.screenshot({path:'screens/stable170-stock-partial.png'});
    await group.getByText('К выбору записей').click();
    await group.locator('select').selectOption('product');
    await group.locator('select').selectOption('category');
    await group.locator('input[type=search]').fill('Demo');
    await group.locator('.bx-row button').first().click();
    for(const id of [97007,97008])await group.locator('.bk-results input[value="'+id+'"]').check();
    await group.locator('button.btn-primary').click();
    await group.getByText(/Создать страховочную копию|Queue safety backup/).first().waitFor();
    assert((await group.locator('.bk-results input').first().boundingBox()).width<=20);
    await group.screenshot({path:'screens/stable170-stock-group.png'});
    assert.deepEqual(errors,[]);
    await openTab('services');
    const notice=page.locator('#bk-destinations .alert-warning').filter({hasText:'Прервано'});
    await notice.waitFor({timeout:6000});
    await notice.screenshot({path:'screens/stable170-stock-interrupted.png'});
    console.log('PASS group permissions, duplicate plan and visual comparison');
    return;
  }
  if(process.argv[2]==='safety-first'){
    let job=await post('start',{profile:'full'});
    for(let n=0;n<20 && job.state!=='done';n++)job=await post('step',{id:job.id,cursor:job.cursor});
    assert.equal(job.state,'done');
    const trial=await post('restore',{id:job.id,digest:job.sha256});
    assert.equal(trial.restored,job.id);
    console.log('PASS prepared trial store');
    return;
  }
  if(process.argv[2]?.startsWith('beta160-')){
    phase='beta upgrade';
    await require('./beta160.cjs')(page,post,openTab,process.argv[2]).catch(e=>{
      console.log(e.stack?.match(/beta160[.]cjs:[0-9]+/)?.[0],e.name);throw e;
    });
    assert.deepEqual(errors,[]);
    return;
  }
  if(process.argv[2]==='ready160'){
    phase='readiness';
    await require('./ready160.cjs')(page,post,openTab,process.argv[3]).catch(e=>{
      console.log(e.stack?.match(/ready160[.]cjs:[0-9]+/)?.[0],e.name);throw e;
    });
    assert.deepEqual(errors,[]);
    return;
  }
  if(process.argv[2]==='sftp160'){
    phase='OpenSSH reports';
    await require('./sftp160.cjs')(page,post,openTab,process.argv[3]);
    assert.deepEqual(errors,[]);
    return;
  }
  if(process.argv[2]==='s3160'){
    phase='S3 reports';
    await require('./s3160.cjs')(page,post,openTab);
    assert.deepEqual(errors,[]);
    return;
  }
  if(process.argv[2]==='chain160'){
    phase='incremental chains';
    await require('./chain160.cjs')(page,post,openTab).catch(error=>{
      console.log(error.stack?.match(/chain160[.]cjs:[0-9]+/)?.[0],error.name);throw error;
    });
    assert.deepEqual(errors,[]);
    return;
  }
  if(process.argv[2]==='file160'){
    phase='file restore';
    await require('./file160.cjs')(page,post,openTab).catch(error=>{
      console.log(error.stack?.match(/file160[.]cjs:[0-9]+/)?.[0],error.name);throw error;
    });
    assert.deepEqual(errors,[]);
    return;
  }
  if(process.argv[2]==='extra'){
    phase='additional entities';
    await require('./extra160.cjs')(page,post,openTab).catch(error=>{
      console.log(error.stack?.match(/extra160[.]cjs:[0-9]+/)?.[0],error.name);throw error;
    });
    assert.deepEqual(errors,[]);
    return;
  }
  if(process.argv[2]==='fields'){
    phase='field comparison';
    await require('./fields160.cjs')(page,post,openTab).catch(error=>{
      console.log(error.stack?.match(/fields160[.]cjs:[0-9]+/)?.[0],error.name);throw error;
    });
    assert.deepEqual(errors,[]);
    return;
  }
  if(process.argv[2]==='beta-apply'){
    phase='entity blocked';
    const fields={kind:'product',record:28};
    assert.ok(process.env.ACCEPT_RUN);
    const conflict=await post('entity_plan',fields);
    assert.equal(conflict.state,'blocked');
    assert.ok(conflict.blockers.includes('occupied:product'));
    const erased=await request.post(url('catalog/product.delete'),{form:{'selected[]':'28'}});
    assert.ok((await erased.json()).success);
    phase='order missing product';
    const orphan=await post('entity_plan',{kind:'order',record:93001});
    assert.equal(orphan.state,'blocked');
    assert.ok(orphan.blockers.includes('dependency:product'));
    assert.ok(!orphan.token);
    phase='entity auth';
    const plan=await post('entity_plan',fields);
    if(plan.state!=='ready')console.log(plan.blockers);
    assert.equal(plan.state,'ready');
    await post('entity_apply',{...fields,token:plan.token},409);
    await post('entity_apply',{...fields,token:plan.token,tested:1,ocn_risk_ack:1},409);
    phase='entity UI';
    await page.context().addCookies([{name:'language',value:'ru-ru',url:'http://shop/'}]);
    await page.reload();
    await openTab('copies');
    const form=page.locator('#bk-tools .bx-entity');
    await form.locator(':scope > summary').click();
    await form.locator('input[type=number]').fill('28');
    await page.click('#bk-record-plan');
    await page.waitForSelector('#bk-record-result[data-state=ready]');
    assert.ok(await page.isDisabled('#bk-record-apply'));
    const consent=form.locator('input[type=checkbox]');
    assert.ok((await consent.boundingBox()).width<=22);
    await consent.check();
    const capture=async name=>form.screenshot({path:'screens/'+process.env.ACCEPT_RUN+'-record-'+name+'.png'});
    await capture('plan');
    await require('./confirm160.cjs')(page,form,post);
    await page.waitForSelector('#bk-record-result[data-state=applied]',{timeout:90000});
    await capture('done');
    assert.equal((await post('entity_plan',fields)).state,'blocked');
    phase='product undo';
    await require('./undo.cjs')({page,post,form,fields,capture,openTab,url,route});
    await page.context().addCookies([{name:'language',value:'ru-ru',url:'http://shop/'}]);
    await page.setViewportSize({width:1440,height:1024});
    await page.goto(url(route));
    await openTab('copies');
    await form.locator(':scope > summary').click();
    assert.match(await form.locator(':scope > summary').innerText(),/Восстановить/);
    for(const [kind,record,counts,reasons] of [
      ['category',92002,{category:1,category_description:2,category_path:2,category_to_store:1,seo_url:1},
        ['occupied:category','occupied:category_path','keyword']],
      ['order',93001,{order:1,order_product:2,order_option:1,order_total:1,order_history:1},
        ['occupied:order','occupied:order_product','invoice','transaction']]
    ]){
      phase=kind+' preview';
      await form.locator('select').selectOption(kind);
      await form.locator('input[type=number]').fill(String(record));
      await page.click('#bk-record-plan');
      const panel=form.locator('#bk-record-result');
      await panel.locator('b').first().waitFor();
      assert.equal(await panel.getAttribute('data-state'),'ready',await panel.textContent());
      for(const [table,n] of Object.entries(counts)){
        assert.ok(await panel.getByText('oc_'+table+' × '+n,{exact:true}).isVisible(),table);
      }
      assert.ok(await page.isDisabled('#bk-record-apply'));
      await consent.check();
      await capture(kind+'-plan');
      phase=kind+' apply';
      await require('./confirm160.cjs')(page,form,post);
      await page.waitForSelector('#bk-record-result[data-state=applied]',{timeout:90000});
      await capture(kind+'-done');
      phase=kind+' undo';
      await require('./undo.cjs')({page,post,form,fields:{kind,record},capture,url});
      phase=kind+' repeat';
      const repeat=await post('entity_plan',{kind,record});
      assert.equal(repeat.state,'blocked');
      assert.ok(!repeat.token);
      for(const reason of reasons)assert.ok(repeat.blockers.includes(reason),reason);
      await page.click('#bk-record-plan');
      await page.waitForSelector('#bk-record-result[data-state=blocked]');
      assert.equal(await panel.locator('#bk-record-apply').count(),0);
      await panel.locator('details > summary').first().click();
      await capture(kind+'-blocked');
      console.log('PASS admin',kind,'linked rows, apply, repeat conflicts');
    }
    phase='restore history';
    await require('./history160.cjs')(page,post,openTab);
    assert.deepEqual(errors,[]);
    await page.context().addCookies([{name:'language',value:'en-gb',url:'http://shop/'}]);
    await page.reload();
    await page.locator('html').evaluate(el=>el.setAttribute('data-bs-theme','dark'));
    await openTab('copies');
    await form.locator(':scope > summary').click();
    await form.locator('input[type=number]').fill('28');
    await page.click('#bk-record-plan');
    await page.waitForSelector('#bk-record-result[data-state=blocked]');
    await capture('blocked');
    await page.setViewportSize({width:390,height:844});
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    await capture('mobile');
    console.log('PASS admin entity auth, stock deletion, preview, apply, repeat, RU/EN, mobile');
    await uninstallBeta();
    return;
  }
  if (process.argv[2]?.startsWith('history-')) {
    phase = 'history';
    await post('capture',{csrf:'invalid'},403);
    await openTab('history');
    await page.check('#bk-git');
    const response = page.waitForResponse(r=>r.url().includes('backup.api') && r.request().postData()?.includes('capture'));
    await page.click('#bk-capture');
    const result = await (await response).json();
    assert.ok(result.revisions?.[0].commit);
    if (!report) return;
    const [now,old] = result.revisions;
    const fields = {id:now.id,base:old.id};
    await post('diff',{...fields,path:'../../config.php'},409);
    await post('changes',{...fields,id:'../'},409);
    const changes = (await post('changes',fields)).changes;
    console.log('changes',changes.length);
    assert.equal(changes.length,4);
    assert.equal(changes.filter(x=>x.kind==='deleted').length,1);
    assert.equal(changes.filter(x=>x.kind==='modified').length,1);
    for(const lang of ['ru-ru','en-gb']){
      phase='history '+lang;
      await page.context().addCookies([{name:'language',value:lang,url:'http://shop/'}]);
      await page.reload();
      if (lang==='en-gb') await page.locator('html').evaluate(el=>el.setAttribute('data-bs-theme','dark'));
      await openTab('history');
      const selectFile= async name=>page.locator('#bk-changes button').filter({hasText:name}).first().click();
      await selectFile('markup.twig');
      await page.waitForFunction(()=>document.querySelector('#bk-diff').textContent.includes('<script>'));
      assert.equal(await page.locator('#bk-diff script').count(),0);
      await page.selectOption('#bk-change-kind','modified');
      await page.fill('#bk-change-search','shipping');
      assert.equal(await page.locator('#bk-changes button').count(),1);
      await page.fill('#bk-change-search','');
      await page.selectOption('#bk-change-kind','all');
      await selectFile('shipping.twig');
      await page.waitForFunction(()=>document.querySelector('#bk-diff').textContent.includes('3 000'));
      assert.equal((await page.locator('#bk-before').innerText()).length,64);
      assert.equal((await page.locator('#bk-after').innerText()).length,64);
      await page.evaluate(()=>document.fonts.ready);
      await page.locator('#bk-history-panel').screenshot({path:'screens/history-'+lang+'.png',animations:'disabled'});
      await page.setViewportSize({width:390,height:844});
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
      await page.setViewportSize({width:1440,height:1024});
    }
    assert.deepEqual(errors, []);
    console.log('PASS history UI, diff, escaped HTML, access, search, filters, mobile');
    return;
  }
  if (['cloud','interrupted','cloud-install'].includes(process.argv[2])) {
    phase = process.argv[2];
    const {cloud} = await post('status');
    assert.equal(cloud.mode,'mock');
    assert.ok(!JSON.stringify(cloud).includes('synthetic'));
    if (!report) return;
    const states = Object.values(cloud.providers).map(p=>p.state);
    assert.deepEqual(states, phase==='cloud' ? ['verified','verified','verified'] : ['paused','quota','revoked']);
    for (const lang of phase==='cloud'?['en-gb','ru-ru']:['ru-ru']) {
      await page.context().addCookies([{name:'language',value:lang,url:'http://shop/'}]);
      await page.reload();
      await openTab('cloud');
      if (lang==='en-gb') await page.locator('html').evaluate(el=>el.setAttribute('data-bs-theme','dark'));
      await page.waitForSelector('#bk-cloud-mode');
      await page.evaluate(()=>document.fonts.ready);
      assert.equal(await page.locator('#bk-cloud [data-provider]').count(),3);
      await page.locator('#bk-cloud').screenshot({path:'screens/'+phase+'-'+lang+'.png',animations:'disabled'});
      const fragment = await page.locator('#bk-cloud').evaluate(panel=>panel.outerHTML);
      const sanitized = fragment.replaceAll('<code>https://oauth.yandex.ru/verification_code</code>', '')
        .replaceAll('placeholder="http://127.0.0.1:4387/callback"', '');
      assert.ok(!/user_token|csrf|https?:|<script| on\w+=/i.test(sanitized));
      fs.writeFileSync('screens/'+phase+'-'+lang+'.html',fragment);
      await page.setViewportSize({width:390,height:844});
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
      await page.setViewportSize({width:1440,height:1024});
    }
    assert.deepEqual(errors, []);
    console.log('PASS UI',phase,states);
    return;
  }
  if (process.argv[2]?.startsWith('probe-')) {
    phase = process.argv[2];
    const state = phase === 'probe-ok' ? 'passed' : 'failed';
    if (state === 'passed') {
      const planner = await browser.newPage();
      const endpoint = await login(planner,'planner');
      await planner.goto(endpoint(route));
      assert.equal(await planner.locator('#bk-schedule').getAttribute('data-edit'),'1');
      const csrf = await planner.locator('#ocn-backup').getAttribute('data-csrf');
      assert.ok(await planner.locator('#bk-probe-days').isDisabled());
      const attempt = await planner.request.post(endpoint(route+'.api'), {form:{
        csrf,action:'schedule',enabled:'1',tested:'1',time:'03:00',profile:'full',daily:'7',weekly:'4',probe_days:'1'
      }});
      assert.equal(attempt.status(),403);
      const plan={csrf,action:'schedule',enabled:'1',tested:'1',time:'03:00',profile:'full',daily:'7',weekly:'4'};
      const savePlan = values => planner.request.post(endpoint(route+'.api'), {form:{...plan,...values}});
      assert.equal((await savePlan({probe_days:'0'})).status(),403);
      assert.equal((await savePlan({profile:'database'})).status(),409);
      assert.equal((await savePlan({enabled:'0'})).status(),409);
      const existing=(await post('status')).schedule;
      const saved=await savePlan({time:existing.time,daily:existing.daily,weekly:existing.weekly});
      assert.equal(saved.status(),200);
      assert.equal((await saved.json()).probe_days,7);
      console.log('PASS schedule-only edits preserve trial, profile and switch');
      await planner.close();
      console.log('PASS schedule operator without restore permission denied automatic trial');
    }
    const status = await post('status');
    assert.equal(status.schedule.probe.state,state);
    assert.equal(status.schedule.probe_days,7);
    assert.ok(!JSON.stringify(status).match(/OCN_PROBE|point_ticket|ocnprobe|probe-secret/i));
    for (const lang of ['en-gb','ru-ru']) {
      await page.context().addCookies([{name:'language',value:lang,url:'http://shop/'}]);
      await page.reload();
      await openTab('schedule');
      if (lang==='en-gb') await page.locator('html').evaluate(el=>el.setAttribute('data-bs-theme','dark'));
      await page.waitForSelector('#bk-probe-result[data-state="'+state+'"]');
      assert.match(await page.locator('#bk-probe-result').innerText(),lang==='ru-ru'?/Всего/:/Total/);
      assert.match(await page.locator('#bk-probe-detail').innerText(),lang==='ru-ru'?/витрин/:/Storefront/);
      if(state==='failed')assert.match(await page.locator('#bk-probe-reason').innerText(),lang==='ru-ru'?/права/:/privileges/);
      else assert.ok(await page.locator('#bk-probe-reason').isHidden());
      assert.doesNotMatch(await page.locator('#bk-schedule').innerText(),/undefined|user_token|login_token|probe-secret/);
      await page.evaluate(()=>document.fonts.ready);
      await page.locator('#bk-schedule').screenshot({path:'screens/'+phase+'-'+process.env.ACCEPT_RUN+'-'+lang+'.png'});
      if(await page.locator('#bk-tab-overview').count()){
        await openTab('overview');
        await page.locator('.bk-bars').first().waitFor({timeout:5000});
        if (state==='passed') {
          assert.equal(status.schedule.probe.sha256,status.copies.find(c=>c.id===status.schedule.probe.id).sha256);
          assert.ok(await root.locator('.bk-hero .bk-signal.pass').isVisible());
          for(const digest of [null,'0'.repeat(64)]){
            await page.evaluate(({status,digest})=>{
              const detail=structuredClone(status);
              const point=detail.schedule.probe;
              for (const c of detail.copies) if (c.id===point.id) c.sha256=digest;
              document.dispatchEvent(new CustomEvent('bk-summary',{detail}));
            },{status,digest});
            assert.equal(await root.locator('.bk-hero .bk-signal.pass').count(),0);
          }
          await page.evaluate(detail=>document.dispatchEvent(new CustomEvent('bk-summary',{detail})),status);
          assert.ok(await root.locator('.bk-hero .bk-signal.pass').isVisible());
          console.log('PASS automatic restore bound to current manifest hash');
        }
        await root.screenshot({path:'screens/overview-'+phase+'-'+process.env.ACCEPT_RUN+'-'+lang+'.png'});
        await openTab('schedule');
      }
      await page.setViewportSize({width:390,height:844});
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
      await page.setViewportSize({width:1440,height:1024});
    }
    assert.deepEqual(errors, []);
    // Render the sanitized offline runner report in the real schedule panel.
    // The networked shop must never run the isolated clone.
    const fixture='screens/storefront160-'+state+'.json';
    if(process.env.ACCEPT_RUN?.startsWith('probe160-') && fs.existsSync(fixture)){
      const isolated=JSON.parse(fs.readFileSync(fixture,'utf8'));
      assert.equal(isolated.state,state);
      await page.route('**/*backup.api*',async route=>{
        if(!/name="action"\r?\n\r?\nstatus\r?\n/.test(route.request().postData()||''))return route.continue();
        await route.fulfill({json:{...status,schedule:{...status.schedule,probe:isolated}}});
      });
      await page.reload();
      await openTab('schedule');
      await page.waitForSelector('#bk-probe-result[data-state="'+state+'"]');
      assert.match(await page.locator('#bk-probe-detail').innerText(),state==='passed'?/витрина загружена/:/витрины не пройдена/);
      if(state==='failed')assert.match(await page.locator('#bk-probe-reason').innerText(),/Главная страница/);
      await page.evaluate(()=>document.fonts.ready);
      await page.locator('.bk-probe').screenshot({path:'screens/storefront160-'+state+'.png'});
      console.log('PASS isolated report rendering',state);
    }
    console.log('PASS trial report',state);
    return;
  }
  if (['schedule','probe'].includes(process.argv[2])) {
    phase = 'schedule settings';
    const config = {time:'03:00',profile:'full',enabled:'1',daily:7,weekly:4};
    await post('schedule', config, 403);
    await post('schedule', {...config, tested:'1',time:'25:00'},409);
    await post('schedule', {...config, tested:'1',daily:0},409);
    await post('schedule', {...config, tested:'1',probe_days:2},409);
    assert.equal((await post('status')).schedule.enabled,false);
    await openTab('schedule');
    await page.check('#bk-enabled');
    await page.selectOption('#bk-schedule-profile','full');
    if (process.argv[2]==='probe') await page.selectOption('#bk-probe-days','7');
    await page.check('#bk-tested');
    await page.click('#bk-save-schedule');
    await page.waitForFunction(()=>document.querySelector('#bk-schedule-result').textContent.length>0);
    const saved = (await post('status')).schedule;
    assert.ok(saved.enabled && saved.profile==='full' && saved.next);
    if (process.argv[2]==='probe') assert.equal(saved.probe_days,7);
    console.log('PASS schedule permissions, validation, confirmation and save');
    return;
  }
  if (report) {
    phase = 'report';
    const alerts = (await post('status')).schedule.alerts;
    assert.equal(alerts.length,4);
    for (const lang of ['en-gb','ru-ru']) {
      await page.context().addCookies([{name:'language',value:lang,url:'http://shop/'}]);
      await page.reload();
      await openTab('schedule');
      if (lang==='en-gb') await page.locator('html').evaluate(el=>el.setAttribute('data-bs-theme','dark'));
      await page.waitForSelector('#bk-alerts li');
      await page.evaluate(()=>document.fonts.ready);
      await page.locator('#bk-schedule').screenshot({path:'screens/schedule-'+lang+'.png',animations:'disabled'});
      await page.setViewportSize({width:390,height:844});
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
      await page.setViewportSize({width:1440,height:1024});
    }
    await page.click('#bk-acknowledge');
    await page.waitForSelector('#bk-alerts',{state:'hidden'});
    assert.equal((await post('status')).schedule.alerts.length,0);
    assert.deepEqual(errors, []);
    console.log('PASS RU/EN schedule, mobile, alerts and acknowledgment');
    const removed = await request.get(url('extension/module.uninstall') + '&extension=ocn_backup&code=backup');
    assert.ok((await removed.json()).success);
    return;
  }
  console.log('PASS permissions and CSRF');
  if (process.env.ACCEPT_RUN==='hosting') {
    phase = 'web limits';
    const limits = await post('diagnostics');
    assert.equal(limits.memory,'64M');
    assert.equal(limits.seconds,30);
    assert.equal(limits.checks.enabled,false);
    assert.equal(limits.checks.locks,true);
    await page.context().addCookies([{name:'language',value:'ru-ru',url:'http://shop/'}]);
    await page.reload();
    await openTab('wizard');
    await page.waitForSelector('#bk-w-host:not([hidden])');
    assert.equal(await page.locator('#bk-w-memory').innerText(),'64M');
    assert.equal(await page.locator('#bk-w-time').innerText(),'30 с');
    await page.evaluate(()=>document.fonts.ready);
    await root.screenshot({path:'screens/stable-hosting.png',animations:'disabled'});
    await page.context().addCookies([{name:'language',value:'en-gb',url:'http://shop/'}]);
    await page.reload();
    console.log('PASS hosting diagnostics before changes');
  }
  const alpha = (await root.locator('#bk-tab-overview').count()) > 0;
  if(alpha){
    phase='alpha dashboard';
    const dash=await page.request.get(url('common/dashboard'));
    assert.ok((await dash.text()).includes('ocn-backup-widget'),'missing widget');
    assert.equal(await page.locator('#bk-tab-overview').getAttribute('aria-selected'),'true');
    const cfg=await post('rules',{op:'read'});
    assert.ok(cfg.settings && cfg.revision);
    await post('rules',{op:'preview',payload:'{}'},409);
    await post('destinations',{op:'status'});
    console.log('PASS widget, overview, rule and destination permissions');
  }
  phase = 'preview';
  for (const profile of ['update','database']) assert.equal((await post('preview',{profile})).runnable,true);
  const plan = await post('preview',{profile:'full'});
  console.log('tables',plan.tables.length,plan.consistency,plan.files);
  assert.equal(plan.consistency,'frozen');
  assert.ok(plan.files.count > 1000);
  assert.ok(plan.runnable && plan.tables.length>100);
  phase='start';
  const job = await post('start',{profile:'full',gzip:1});
  await post('start',{profile:'database'},409);
  phase='step';
  const step = {id:job.id,cursor:0};
  // Lose the first reply after the server commits the step, then discard
  // the entire browser context. A fresh session must recover from the vault.
  const transient = await browser.newPage({viewport:{width:1440,height:960}});
  const address = await login(transient,'admin');
  await transient.goto(address(route));
  let first;
  await transient.route(/backup\.api/, async interception => {
    const data = interception.request().postData() || '';
    if (!data.includes('name="action"\r\n\r\nstep')) return interception.continue();
    try {
      const reply = await interception.fetch({timeout:120000});
      first = await reply.json();
    } catch (err) {
      // Playwright's raw HTTP errors contain cookies and admin URLs.
      first = {state:'request_failed',reason:err.name};
    } finally {
      await interception.abort('connectionreset').catch(()=>{});
    }
  });
  await transient.click('#bk-resume');
  await transient.waitForSelector('#bk-error:not([hidden])',{timeout:135000});
  assert.match(await transient.locator('#bk-error').innerText(),/No response from the server/);
  await transient.waitForSelector('#bk-resume:not([hidden])');
  if (process.env.ACCEPT_RUN==='hosting') {
    await transient.locator('#content').screenshot({path:'screens/hosting-interruption.png',animations:'disabled'});
  }
  await transient.close();
  assert.equal(first.state,'verifying');
  assert.equal((await post('status')).job.id,job.id);
  console.log('PASS lost step response, closed context, same job in another session');
  assert.equal((await post('step',step)).cursor,first.cursor);
  phase='resume';
  await page.reload();
  const resume = page.locator('#bk-resume');
  await resume.waitFor();
  assert.equal(await page.locator('#bk-state').innerText(), 'Verifying');
  await resume.click();
  await page.waitForSelector('#bk-copies details',{state:'attached',timeout:120000});
  await openTab('copies');
  await page.waitForSelector('#bk-copies details');
  const copy = (await post('status')).copies[0];
  assert.equal(copy.id,job.id);
  assert.equal((await post('status')).copies.length,1);
  assert.equal(copy.tables,plan.tables.length);
  console.log('PASS resume + duplicate request',copy.bytes,'bytes');
  phase='download';
  assert.equal(copy.files,plan.files.count);
  const sql = await post('download',{id:copy.id});
  assert.equal(sql.length,copy.sql_bytes);
  const gzip = await post('download',{id:copy.id,format:'data.sql.gz'});
  assert.ok(require('node:zlib').gunzipSync(gzip).equals(sql));
  phase='restore';
  const trial = await post('restore',{id:copy.id,digest:copy.sha256});
  assert.equal(trial.restored,copy.id);
  assert.equal(trial.files,copy.files);
  console.log('PASS download, trial restore');
  phase='screens';
  fs.mkdirSync('screens',{recursive:true});
  const shot = async name => {
    await page.evaluate(()=>document.fonts.ready);
    const prefix = process.env.ACCEPT_RUN ? process.env.ACCEPT_RUN+'-' : '';
    await page.locator('#content').screenshot({path:'screens/'+prefix+name+'.png', animations:'disabled'});
  };
  await page.context().addCookies([{name:'language',value:'ru-ru',url:'http://shop/'}]);
  await page.reload();
  await page.waitForSelector('#bk-copies details',{state:'attached'});
  if (alpha) {
    phase='overview';
    await page.locator('#bk-summary .bk-hero').waitFor();
    await page.locator('#bk-summary .bk-signal.pass').waitFor({timeout:5000});
    if ((await post('status')).fleet?.length) {
      const statuses=(await post('status')).fleet.map(r=>r.state).sort();
      assert.deepEqual(statuses,['failed','passed','stale']);
      await page.locator('#bk-summary').getByText('North',{exact:true}).waitFor({timeout:5000});
      console.log('PASS fleet good, failed and stale');
    }
    await shot('overview');
    await openTab('services');
    await page.locator('#bk-destinations button').first().waitFor({timeout:5000});
    await shot('destinations');
    await openTab('schedule');
    await page.locator('#bk-rules summary').click();
    await page.locator('#bk-rules button').first().waitFor({timeout:8000});
    await page.locator('#bk-rules button').filter({hasText:'Добавить задание'}).click();
    await page.locator('#bk-rules').screenshot({path:'screens/'+process.env.ACCEPT_RUN+'-rules.png'});
    await page.locator('#bk-rules input[type=checkbox]').last().check();
    await page.locator('#bk-rules button').filter({hasText:'Сохранить задания'}).click();
    await page.getByText('Настройки сохранены.',{exact:true}).first().waitFor({timeout:8000});
    const cfg=await post('rules',{op:'read'});
    assert.equal(cfg.settings.rules.length,1);
    const payload=JSON.stringify(cfg.settings);
    const proof=await post('rules',{op:'preview',payload});
    const restored=await post('rules',{op:'import',revision:cfg.revision,payload,digest:proof.digest,tested:'1',ocn_risk_ack:'1'});
    assert.deepEqual(restored.settings,cfg.settings);
    console.log('PASS rule save, import preview and confirmed import');
    if(process.argv[2]==='beta-first'){
      phase='budget';
      await post('entity_plan',{kind:'product',record:28},403);
      await page.click('#bk-budget > summary');
      await page.waitForSelector('#bk-budget-preview:enabled');
      await page.selectOption('#bk-budget-profile','full');
      await page.fill('#bk-budget-limit','16');
      await page.click('#bk-budget-preview');
      await page.waitForSelector('#bk-budget-tested');
      assert.ok(await page.isDisabled('#bk-budget-save'));
      await page.locator('#bk-budget').screenshot({path:'screens/'+process.env.ACCEPT_RUN+'-budget.png'});
      await page.check('#bk-budget-tested');
      await page.click('#bk-budget-save');
      await page.waitForFunction(()=>document.querySelector('#bk-budget-result').textContent.includes('Лимит сохранён'));
      assert.equal((await post('budget',{mode:'read'})).limits.full,16777216);
      console.log('PASS limit preview, confirmation, persistence, maintenance denial');
      assert.deepEqual(errors, []);
      if(process.env.OCN_BETA_QUICK==='1')return;
    }
    await openTab('overview');
    await page.locator('#bk-emergency summary').click();
    await page.locator('#bk-emergency').screenshot({path:'screens/'+process.env.ACCEPT_RUN+'-kit.png'});
  }
  await openTab('create');
  await page.waitForFunction(()=>Number(document.querySelector('#bk-total').textContent)>100);
  assert.match(await page.locator('h1').innerText(), /Резервные копии/);
  await page.locator('[data-profile=full]').click();
  await page.locator('#bk-gzip').check();
  await page.waitForFunction(()=>!document.querySelector('#bk-start').disabled);
  assert.equal(await page.locator('#bk-risk').innerText(), 'Восстановление и откат могут привести к потере данных и остановке магазина. Сначала проверьте всю процедуру на тестовом магазине и сохраните независимую копию. Работайте с действующим магазином, только если понимаете последствия. Вы используете это ПО на свой страх и риск. Автор не несёт никакой ответственности.');
  await shot('ru');
  await openTab('copies');
  await page.waitForSelector('#bk-copies details');
  await shot('copies');
  if(await page.locator('#bk-tools').count()){
    phase='file browser';
    const payload={id:copy.id,digest:copy.sha256};
    await post('browse',{...payload,digest:'0'.repeat(64)},409);
    await post('single_file',{...payload,key:'../../config.php'},409);
    const first=await post('browse',{...payload,query:'web/index.php'});
    assert.ok(first.items.some(row=>row.path==='web/index.php'));
    const checkFile=async(p,row)=>{
      const r=await request.post(url(route+'.api'),{form:{action:'single_file',csrf,id:p.id,digest:p.sha256,key:row.key}});
      assert.equal(r.status(),200);
      assert.ok(r.headers()['content-disposition'].startsWith('attachment;'));
      assert.equal(require('node:crypto').createHash('sha256').update(await r.body()).digest('hex'),row.digest);
    };
    await checkFile(copy,first.items.find(row=>row.path==='web/index.php'));
    const status=await post('storage_test');
    assert.ok(status.write&&status.read&&status.delete&&status.free>0);
    await page.click('#bk-storage-test');
    await page.waitForFunction(()=>document.querySelector('#bk-tools .bx-result').textContent.includes('✓'));
    await page.click('#bk-browse');
    const filesBox=page.locator('#bk-file-browser');
    await filesBox.locator('.bx-file').first().waitFor();
    assert.equal(await filesBox.locator('.bx-file').count(),25);
    await filesBox.locator('.bx-row button').last().click();
    await filesBox.locator('.bx-row span').filter({hasText:'2 /'}).waitFor();
    await filesBox.locator('input').fill('image/catalog/');
    await filesBox.locator('.bx-filters button').click();
    await filesBox.locator('.bx-file').filter({hasText:'image/catalog/'}).first().waitFor();
    await page.locator('#bk-tools').screenshot({path:'screens/'+process.env.ACCEPT_RUN+'-explorer.png'});
    await page.click('#bk-browse');
    await page.click('#bk-tools .bx-entity > summary');
    await page.locator('#bk-tools .bx-entity select').selectOption('order');
    await page.click('#bk-tools .bx-entity details summary');
    assert.match(await page.locator('#bk-tools code').innerText(),/order 1$/);
    const planFile=page.locator('#bk-tools input[type=file]');
    const preview={source:'probe',target:'demo',type:'order',id:1,state:'blocked',blockers:['occupied:order'],tables:{oc_order:1,oc_order_product:2,oc_order_total:3},files:[]};
    await planFile.setInputFiles({name:'preview.json',mimeType:'application/json',buffer:Buffer.from(JSON.stringify(preview))});
    await page.locator('.bx-plan').filter({hasText:'occupied:order'}).waitFor();
    await page.locator('#bk-tools').screenshot({path:'screens/'+process.env.ACCEPT_RUN+'-entity.png'});
    await page.click('#bk-tools .bx-entity > summary');
    await page.click('#bk-migrate');
    await page.fill('#bk-xfer-url','https://new.example.test/');
    await page.locator('#bk-relocate button').last().click();
    await page.locator('#bk-relocate button').last().click();
    assert.match(await page.locator('#bk-relocate').innerText(),/transfer plan/);
    await page.locator('#bk-transfer').screenshot({path:'screens/'+process.env.ACCEPT_RUN+'-move.png'});
    await page.click('#bk-xfer-close');
    console.log('PASS storage, file download hash, search, pagination, digest refusal, entity command and move guide');
  }
  phase='transfer';
  const transfer = page.locator('[data-action=transfer]').first();
  if (!await transfer.isVisible()) await page.locator('#bk-copies details summary').first().click();
  await transfer.click();
  const saveRequest = async () => {
    const [download] = await Promise.all([page.waitForEvent('download'),page.click('#bk-xfer-save')]);
    const chunks = [];
    for await (const bytes of await download.createReadStream()) chunks.push(bytes);
    return JSON.parse(Buffer.concat(chunks).toString());
  };
  await page.fill('#bk-xfer-search','oc_product');
  await page.click('#bk-xfer-find');
  await page.locator('#bk-xfer-list label').filter({has:page.locator('span',{hasText:/^oc_product$/})}).first().locator('input').check({timeout:5000});
  const common = {id:copy.id,sha256:copy.sha256};
  assert.deepEqual(await saveRequest(),{...common,mode:'select',tables:['oc_product'],files:[]});
  await page.selectOption('#bk-xfer-mode','move');
  await page.fill('#bk-xfer-url','https://new.example.test/shop/');
  assert.deepEqual(await saveRequest(),{...common,mode:'move',url:'https://new.example.test/shop/'});
  await page.selectOption('#bk-xfer-mode','clone');
  assert.match(await page.locator('#bk-clone-check').innerText(),/Перед клонированием/);
  assert.match(await page.locator('#bk-clone-check').innerText(),/AI Simple.*RE1.*RE2/);
  await page.fill('#bk-xfer-url','https://new.example.test/');
  assert.ok(await page.isDisabled('#bk-xfer-save'));
  for(const invalid of ['https://127.0.0.1:49172/','http://127.0.0.1:80/','http://127.0.0.1:99999/','http://127.0.0.1:49172/shop/']){
    await page.fill('#bk-xfer-url',invalid);
    assert.ok(await page.isDisabled('#bk-xfer-save'));
  }
  await page.fill('#bk-xfer-url','http://127.0.0.1:49172/');
  assert.deepEqual(await saveRequest(),{...common,mode:'clone',url:'http://127.0.0.1:49172/'});
  await page.locator('#bk-transfer').screenshot({path:'screens/'+process.env.ACCEPT_RUN+'-wizard.png'});
  await page.click('#bk-xfer-close');
  console.log('PASS transfer selection, migration, isolated clone and JSON whitelist');
  await openTab('create');
  assert.ok(await page.locator('#bk-gzip').isChecked());
  if (process.env.ACCEPT_RUN) {
    await page.locator('html').evaluate(el=>el.setAttribute('data-bs-theme','dark'));
    await shot('ru-dark');
    await page.locator('html').evaluate(el=>el.setAttribute('data-bs-theme','light'));
  }
  await page.locator('[data-profile=custom]').click();
  await page.locator('#bk-filter').selectOption('orders');
  await page.locator('#bk-all').click();
  await page.waitForFunction(()=>Number(document.querySelector('#bk-total').textContent)>1);
  await page.locator('#bk-none').click();
  await page.waitForFunction(()=>document.querySelector('#bk-total').textContent==='0');
  await page.locator('#bk-filter').selectOption('catalog');
  await page.locator('#bk-search').fill('oc_product');
  await page.locator('#bk-tables input').first().check();
  await page.locator('#bk-groups input[value=images]').check();
  await page.locator('#bk-parent').selectOption(copy.id);
  await page.locator('#bk-analysis').selectOption('json');
  await page.waitForFunction(()=>document.querySelector('#bk-total').textContent==='1');
  await page.locator('#bk-related summary').click();
  assert.match(await page.locator('#bk-related').innerText(), /oc_product_description/);
  await shot('custom');
  await page.locator('#bk-start').click();
  await page.waitForFunction(()=>document.querySelector('#bk-amount').textContent==='2');
  const selected = (await post('status')).copies.find(c=>c.profile==='custom');
  assert.equal(selected.tables,1);
  assert.equal(selected.parent,copy.id);
  assert.ok(selected.extras.includes('analysis.json'));
  await page.waitForFunction(()=>!document.querySelector('#bk-refresh').disabled);
  await openTab('copies');
  phase='chain';
  const chainCheck=page.getByRole('button',{name:'Проверить цепочку',exact:true}).first();
  if(await page.locator('#bk-copies button').filter({hasText:'Проверить цепочку'}).count()){
    const first=page.locator('#bk-copies details').first();
    await chainCheck.click();
    await first.locator('[role=status]').waitFor();
    await page.waitForFunction(()=>document.querySelector('#bk-copies details [role=status]').textContent!=='…',{},{timeout:40000});
    assert.match(await first.locator('[role=status]').textContent(),/Цепочка проверена/);
    const chain=await post('chain',{id:selected.id});
    assert.deepEqual(chain.chain,[selected.id,copy.id]);
    console.log('PASS two generation chain');
  }
  if(await page.locator('#bk-tools').count()){
    const fields={id:selected.id,digest:selected.sha256};
    const result=await post('browse',{...fields,base:copy.id,base_digest:copy.sha256});
    assert.ok(result.counts.same>0 && result.differentScope && result.counts.excluded>0 && result.counts.removed===0);
    const row=(await post('browse',{...fields,query:'image/catalog/'})).items[0];
    const response=await request.post(url(route+'.api'),{form:{action:'single_file',csrf,...fields,key:row.key}});
    assert.equal(response.status(),200);
    assert.equal(require('node:crypto').createHash('sha256').update(await response.body()).digest('hex'),row.digest);
    await page.click('#bk-browse');
    const browserBox=page.locator('#bk-file-browser');
    const idle = () => browserBox.locator('button.btn-primary:enabled').first().waitFor();
    await idle();
    await browserBox.locator('select').first().selectOption(selected.id);
    await idle();
    await browserBox.locator('input').fill('');
    await browserBox.locator('select').last().selectOption(copy.id);
    await browserBox.locator('.bx-excluded').first().waitFor();
    await page.locator('#bk-tools').screenshot({path:'screens/'+process.env.ACCEPT_RUN+'-file-diff.png'});
    await page.click('#bk-browse');
    console.log('PASS inherited image digest, file comparison and scope warning');
  }
  await shot('chain');
  phase='calendar';
  const dayButton = page.locator('#bk-days button').first();
  const dayButtonDate=await dayButton.getAttribute('data-date');
  await dayButton.click();
  assert.equal(await dayButton.getAttribute('aria-pressed'),'true');
  assert.ok(await page.locator('#bk-filter-title').innerText());
  assert.equal(await page.locator('#bk-copies details:visible').count(),
    (await post('status')).copies.filter(c=>c.completed.slice(0,10)===dayButtonDate).length);
  await page.click('#bk-clear-date');
  const oldMonth = await page.locator('#bk-month').innerText();
  await page.click('#bk-prev-month');
  assert.notEqual(await page.locator('#bk-month').innerText(),oldMonth);
  await page.click('#bk-next-month');
  assert.equal(await page.locator('#bk-month').innerText(),oldMonth);
  assert.equal(await page.locator('#bk-copies details:visible').count(),2);
  const usage = (await post('status')).usage;
  assert.ok(usage.total>0 && usage.free>0 && usage.total>=usage.free);
  assert.ok(usage.bytes>copy.bytes+selected.bytes && usage.bytes-copy.bytes-selected.bytes<1024*1024);
  assert.equal(usage.rate,null);
  await page.locator('#bk-comparison summary').click();
  await page.selectOption('#bk-cmp-a',copy.id);
  await page.selectOption('#bk-cmp-b',selected.id);
  await page.click('#bk-compare');
  await page.waitForSelector('#bk-cmp-output table');
  assert.match(await page.locator('#bk-cmp-output').innerText(),/Вне выборки/);
  assert.ok(await page.locator('#bk-cmp-output tbody tr').count()>=copy.tables-1);
  await post('compare',{id:copy.id,base:selected.id,digest:copy.sha256,base_digest:'0'.repeat(64)},409);
  await shot('compare');
  console.log('PASS calendar, usage, comparison and digest rejection');
  await post('delete',{id:selected.id},403);
  await post('delete',{id:copy.id,tested:'1'},409);
  page.once('dialog',async dialog=>{
    assert.match(dialog.message(), /тестовом магазине/);
    await dialog.accept();
  });
  await page.locator('[data-action=delete]').click();
  await page.waitForFunction(()=>document.querySelector('#bk-amount').textContent==='1');
  if (alpha) {
    phase='trash';
    await page.locator('#bk-trash summary').click();
    await shot('trash');
    assert.equal((await post('status')).trash[0].id,selected.id);
    await post('undo',{id:selected.id,digest:'0'.repeat(64),tested:'1'},409);
    await post('undo',{id:selected.id,digest:selected.sha256,tested:'1'});
    assert.equal((await post('status')).copies.length,2);
    await post('delete',{id:selected.id,tested:'1'});
    await post('purge',{id:selected.id,digest:selected.sha256},403);
    await post('purge',{id:selected.id,digest:selected.sha256,tested:'1'});
    assert.equal((await post('status')).trash.length,0);
    const hold=await post('protect',{id:copy.id,digest:copy.sha256,days:'7',tested:'1'});
    assert.equal((await post('protect',{id:copy.id,digest:copy.sha256,days:'1',tested:'1'})).until,hold.until);
    await post('delete',{id:copy.id,tested:'1'},409);
    console.log('PASS verified undo, purge, lock and no shortening');
  }
  await page.context().addCookies([{name:'language',value:'en-gb',url:'http://shop/'}]);
  await page.reload();
  await openTab('copies');
  await page.waitForSelector('#bk-copies details');
  await openTab('log');
  if (process.env.ACCEPT_RUN) await shot('en');
  await page.locator('html').evaluate(el=>el.setAttribute('data-bs-theme','dark'));
  assert.match(await page.locator('h1').innerText(), /Backups/);
  assert.equal(await page.locator('#bk-risk').innerText(), 'Restoring or rolling back can cause data loss and downtime. Test the entire procedure on a test store first and keep an independent backup. Proceed on a live store only if you understand the consequences. You use this software at your own risk. The author accepts no liability whatsoever.');
  await shot('en-dark');
  await openTab('copies');
  await shot('calendar-dark');
  if(await page.locator('#bk-tools').count()){
    await page.click('#bk-browse');
    await page.locator('#bk-tools .bx-file').first().waitFor();
    await page.locator('#bk-tools').screenshot({path:'screens/'+process.env.ACCEPT_RUN+'-explorer-dark.png'});
    await page.setViewportSize({width:390,height:844});
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'explorer width');
    await page.locator('#bk-tools').screenshot({path:'screens/'+process.env.ACCEPT_RUN+'-explorer-mobile.png'});
    await page.click('#bk-browse');
    await page.setViewportSize({width:1440,height:1024});
  }
  if(alpha) {
    await openTab('overview');
    await shot('overview-dark');
    await page.setViewportSize({width:390,height:844});
    for(const tab of ['overview','services','schedule']){
      await openTab(tab);
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),tab);
      if(tab==='overview') await shot('overview-mobile');
    }
    await page.setViewportSize({width:1440,height:1024});
    await openTab('copies');
  }
  await transfer.click();
  await page.selectOption('#bk-xfer-mode','clone');
  assert.match(await page.locator('#bk-clone-check').innerText(),/Before cloning/);
  await page.locator('#bk-transfer').screenshot({path:'screens/'+process.env.ACCEPT_RUN+'-clone-dark.png'});
  await page.setViewportSize({width:390,height:844});
  assert.ok(await page.locator('#bk-transfer').evaluate(node=>node.scrollWidth<=node.clientWidth));
  await page.press('#bk-xfer-url','Escape');
  await page.locator('#bk-transfer').waitFor({state:'hidden'});
  await page.setViewportSize({width:390,height:844});
  await shot('calendar-mobile');
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth));
  await openTab('log');
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth));
  await openTab('create');
  await shot('mobile');
  assert.equal((await post('status')).copies.length,1);
  console.log('PASS custom UI, delete, RU/EN, mobile width');
  assert.deepEqual(errors, []);
  if(process.argv[2]==='beta-first')return;
  await uninstallBeta();
  async function uninstallBeta(){
  phase = 'uninstall';
  const uninstallUrl = url('extension/module.uninstall') + '&extension=ocn_backup&code=backup';
  if (process.env.ACCEPT_RUN?.startsWith('re2local-')) {
    assert.ok((await (await request.get(uninstallUrl)).json()).error);
    assert.equal((await post('status')).copies.length,1);
    console.log('PASS RE2 refused unconfirmed removal');
  }
  const removed = await request.post(uninstallUrl,{form:{ocn_risk_ack:'1',ocn_keep:'1'}});
  assert.ok((await removed.json()).success);
  await post('start', {}, 403);
  if(await root.locator('#bk-tab-overview').count()) assert.ok(!(await (await page.request.get(url('common/dashboard'))).text()).includes('ocn-backup-widget'));
  assert.deepEqual(errors, []);
  console.log('PASS uninstall, revoked create');
  }
}
(async()=>{
  const executablePath = '/ms-playwright/'+fs.readdirSync('/ms-playwright').find(s=>s.startsWith('chromium-'))+'/chrome-linux64/chrome';
  const browser = await chromium.launch({executablePath});
  try { await run(browser); } finally {await browser.close();}
})().catch(err=>{
  console.error('FAIL',phase,err.name,err.stack.match(/shop\.cjs:\d+/)?.[0]);
  process.exitCode=1;
});
