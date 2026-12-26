const { request }=require('playwright');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const base='http://shop/admin/index.php?route=';
let stage='login';
(async()=>{
  const client=await request.newContext({timeout:120000});
  try {
    const login=await (await client.get(base+'common/login')).text();
    const token=login.match(/login_token=([a-zA-Z0-9]+)/)[1];
    const auth=(await (await client.post(base+'common/login.login&login_token='+token,
      {form:{username:'admin',password:process.env.TEST_PASSWORD}})).json()).redirect.match(/user_token=([a-zA-Z0-9]+)/)[1];
    const url=path=>base+path+'&user_token='+auth;
    const get=async path=>await (await client.get(url(path))).json();
    async function find(name) {
      const list=await (await client.get(url('marketplace/installer.list'))).text();
      return list.split('<tr').find(row=>row.includes(name)).match(/extension-install-(\d+)/)[1];
    }
    async function install(code,name,zip) {
      stage='upload '+name;
      const upload=await client.post(url('marketplace/installer.upload'),{multipart:{
        file:{name:code+'.ocmod.zip',mimeType:'application/zip',buffer:fs.readFileSync(zip)}
      }});
      assert.ok((await upload.json()).success);
      const id=await find(name);
      stage='install '+name;
      const first='marketplace/installer.install&extension_install_id='+id+'&page=1';
      let next=url(first), step;
      for(let i=0;next&&i<20;i++){
        step=await (await client.get(next)).json();
        assert.ok(!step.error);
        next=step.next?.replaceAll('&amp;','&');
      }
      assert.ok(step.success);
      return first;
    }
    if(process.argv[2]==='install'){
      await install('ocn_backup','OCN Backup','/package.zip');
      stage='module';
      assert.ok((await get('extension/module.install&extension=ocn_backup&code=backup')).success);
      const first=await install('historydemo','History fixture','/demo.zip');
      stage='duplicate';
      assert.ok((await get(first)).error);
      console.log('PASS OpenCart package installation and duplicate rejection');
    } else {
      stage='uninstall';
      const id=await find('History fixture');
      assert.ok((await get('marketplace/installer.uninstall&extension_install_id='+id)).success);
      assert.ok((await get('extension/module.uninstall&extension=ocn_backup&code=backup')).success);
      console.log('PASS OpenCart package removal and Backup uninstall');
    }
  } finally {await client.dispose();}
})().catch(e=>{console.error('FAIL',stage,e.name,e.stack.match(/auto_history\.cjs:\d+/)?.[0]);process.exitCode=1;});
