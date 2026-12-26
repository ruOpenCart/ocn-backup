const assert = require('node:assert/strict');
const {request} = require('playwright');
const base='http://shop/admin/index.php?route=';
const route='extension/ocn_backup/module/backup';
async function check(client) {
  const login = await (await client.get(base+'common/login')).text();
  const key=login.match(/login_token=([a-zA-Z0-9]+)/)[1];
  const auth=await (await client.post(base+'common/login.login&login_token='+key,
    {form:{username:'admin',password:process.env.TEST_PASSWORD}})).json();
  const token='&user_token='+auth.redirect.match(/user_token=([a-zA-Z0-9]+)/)[1];
  const install=await client.get(base+'extension/module.install'+token+'&extension=ocn_backup&code=backup');
  assert.ok((await install.json()).success);
  const csrf=(await (await client.get(base+route+token)).text()).match(/data-csrf="([^"]+)"/)[1];
  const post=async (action,fields={})=>client.post(base+route+'.api'+token,{form:{csrf,action,...fields}});
  const before=(await (await post('status')).json()).copies;
  const diagnostics = await (await post('diagnostics')).json();
  assert.equal(diagnostics.memory,'64M');
  assert.equal(diagnostics.seconds,30);
  assert.equal(diagnostics.checks.locks,false);
  assert.equal(diagnostics.checks.enabled,false);
  console.log('PASS manual web-only mode 64M / 30s, disabled schedule, missing grant detected');
  assert.equal(before.length,1);
  let result=await post('start',{profile:'full'});
  if(result.ok()){
    const job=await result.json();
    result=await post('step',{id:job.id,cursor:0});
  }
  assert.equal(result.status(),409);
  const state=await (await post('status')).json();
  assert.deepEqual(state.copies,before);
  let job=await (await post('start',{profile:'database'})).json();
  for(let i=0;i<10 && job.state!=='done';i++) {
    job=await (await post('step',{id:job.id,cursor:job.cursor})).json();
  }
  assert.equal(job.state,'done');
  console.log('PASS missing LOCK TABLES: full refused, prior copy unchanged, database-only succeeds');
}
(async()=>{
  const client=await request.newContext();
  try {await check(client);} finally {await client.dispose();}
})().catch(err=>{
  console.error('FAIL restricted grant case', err.name, err.stack.match(/hosting\.cjs:\d+/)?.[0]);
  process.exitCode=1;
});
