// All names are rendered as text. Download keys are checked against the manifest on the server.
'use strict';
window.ocnExplorer = function ({root,el,node,request,size,date,transferDialog,api,t}) {

  const ru = !t.units.startsWith('B');
  const tr = (r,e) => ru ? r : e;
  const meter = p => size(p.bytes_done)+' / '+size(p.bytes_total)+' · '+p.percent+'% · '+
    size(p.bytes_per_second)+tr('/с','/s')+' · '+(p.eta_seconds===null?tr('расчёт времени','estimating'):tr('осталось ','remaining ')+p.eta_seconds+tr(' с',' s'));
  const box = el('tools');
  if (!box) return {refresh(){},shortcut(){},move(){},meter};
  const add = (parent,tag,text,cls='') => {
    const item=node(tag,text);
    item.className=cls;
    parent.append(item);
    return item;
  };
  const button=(parent,text,fn,cls='outline-primary')=>{
    const b=add(parent,'button',text,'btn btn-sm btn-'+cls);
    b.type='button'; b.onclick=fn;
    return b;
  };
  const label=(parent,text,field)=>{
    const l=add(parent,'label');
    add(l,'span',text);
    l.append(field);
    field.className=field.tagName==='SELECT'?'form-select':'form-control';
    return field;
  };
  const header=add(box,'div',undefined,'bx-row');
  add(header,'h2',tr('Инструменты копии','Backup tools'));
  const controls=add(header,'div',undefined,'bx-row');
  const disk=add(box,'div',undefined,'bx-result');
  disk.setAttribute('role','status');
  if(root.dataset.create==='1'){
    const check=button(controls,tr('Проверить хранилище','Test storage'),async()=>{
      check.disabled=true;
      try {
        const d=await request('storage_test');
        disk.replaceChildren();
        for(const [key,name] of [['write',tr('Запись','Write')],['read',tr('Чтение','Read')],['delete',tr('Удаление','Delete')]]) {
          add(disk,'b',name+(d[key]?' ✓':' ✕'),d[key]?'text-success':'text-danger');
        }
        add(disk,'span',d.free===null?tr('Место неизвестно','Free space unknown'):
          tr('Свободно ','Free ')+size(d.free)+(d.total?' / '+size(d.total):''),d.free!==null && d.free<=16777216?'text-danger':'');
      }catch(e){disk.textContent=e.message;}
      finally{check.disabled=false;}
    });
    check.id='bk-storage-test';
  }
  const resume=add(box,'small');
  let points=[], serial=0, page=0;
  const finder=add(box,'div');
  const toggle=button(controls,tr('Файлы и сравнение','Files and comparison'),()=>open());
  toggle.id='bk-browse';
  toggle.setAttribute('aria-controls','bk-file-browser');
  finder.id='bk-file-browser';
  finder.hidden=true;
  toggle.setAttribute('aria-expanded','false');
  const filters=add(finder,'div',undefined,'bx-filters');
  const point=label(filters,tr('Снимок','Snapshot'),node('select'));
  const base=label(filters,tr('Сравнить с','Compare with'),node('select'));
  const search=label(filters,tr('Имя или путь','Name or path'),node('input'));
  search.type='search'; search.maxLength=100; search.placeholder='image/catalog/';
  const go=button(filters,tr('Найти','Search'),()=>browse(0),'primary');
  const filePanel=add(finder,'div',undefined,'bx-plan bx-file-plan');
  filePanel.id='bk-file-plan';
  filePanel.setAttribute('aria-live','polite');
  let fileBusy=false;
  if(box.dataset.file==='1'){
    button(controls,tr('Вернуться к операции с файлом','Resume file operation'),()=>{
      finder.hidden=false;toggle.setAttribute('aria-expanded','true');
      fileAction('file_resume');
    },'outline-secondary').id='bk-file-resume';
  }
  async function fileAction(action,fields={}){
    if(fileBusy)return;
    fileBusy=true;
    filePanel.dataset.state='checking';
    filePanel.textContent=tr('Проверяем копию и файл…','Checking snapshot and file…');
    try{
      const d=await request(action,fields);
      if(action==='file_resume' && get(d.id)){
        point.value=d.id;
        fillBase();base.value='';sync();
        search.value='';await browse(0);
      }
      filePanel.replaceChildren();
      const states={
        changed:tr('Файл отличается','File differs'),
        missing:tr('Файл отсутствует','File missing'),
        same:tr('Файлы совпадают','Files match'),
        pending:tr('Страховочная копия в очереди','Safety backup queued'),
        ready:tr('Копия проверена','Safety backup verified'),
        applied:tr('Файл восстановлен','File restored'),
        undone:tr('Восстановление отменено','Restore undone')
      };
      const heading=add(filePanel,'div',undefined,'bx-row');
      add(heading,'h3',states[d.state]);
      add(heading,'span','SHA-256','badge bg-secondary');
      add(filePanel,'b',d.path);
      add(filePanel,'small',tr('Снимок','Snapshot')+' · '+d.id.slice(0,12));
      const grid=add(filePanel,'div',undefined,'bx-file-grid');
      const done=d.state==='applied'||d.state==='undone';
      const sides=d.state==='undone'?[d.backup,d.before]:[d.before,d.backup];
      sides.forEach((entry,i)=>{
        const cell=add(grid,'div');
        const title=done?[tr('Было','Before'),tr('Стало','After')]:[tr('В магазине','Store'),tr('В копии','Snapshot')];
        add(cell,'strong',title[i]+' · '+(entry?size(entry.bytes):tr('Нет файла','Missing')));
        if(entry)add(cell,'div',entry.sha256,'bx-sha');
      });
      if(d.point)add(filePanel,'small',tr('Страховочная копия','Safety backup')+' · '+d.point);
      const nextAction={changed:'file_prepare',missing:'file_prepare',pending:'file_check',ready:'file_apply',applied:'file_undo'}[d.state];
      if(nextAction){
        const undo=nextAction==='file_undo',check=nextAction==='file_check';
        const text={
          file_prepare:tr('Создать страховочную копию','Queue safety backup'),
          file_check:tr('Проверить готовность','Check progress'),
          file_apply:d.before?tr('Заменить файл','Replace file'):tr('Вернуть файл','Restore file'),
          file_undo:tr('Откатить восстановление','Undo restore')
        };
        if(check)add(filePanel,'p',tr('Дождитесь завершения фонового задания и проверьте готовность. Файл пока не изменён.','Wait for the worker and check progress. The file is unchanged.'));
        else {
          const risk=undo?(d.before?tr('Откат вернёт прежний файл.','Undo restores the previous file.'):tr('Откат удалит возвращённый файл.','Undo deletes the restored file.')):
            d.before?tr('Текущий файл будет заменён. Его изменения будут потеряны.','Replacement discards current changes.'):tr('В магазин будет добавлен файл из копии.','This adds a file from the snapshot.');
          add(filePanel,'p',risk+' '+(undo?tr('Откат доступен 5 минут, пока файл не изменён.','Undo within 5 minutes if unchanged.'):tr('Проверьте путь и контрольные суммы.','Verify path and checksums.')),'text-warning-emphasis');
        }
        let agree;
        if(!check){
          const consent=add(filePanel,'label');
          agree=add(consent,'input',undefined,'form-check-input');
          agree.type='checkbox';
          consent.append(tr('Я проверил процедуру на тестовом магазине, сохранил независимую копию, остановил запись и понимаю последствия.','I tested on a test store, kept an independent backup, stopped writes and understand the risks.'));
        }
        const submit=button(filePanel,text[nextAction],()=>fileAction(nextAction,{token:d.token,...(check?{}:{tested:1,ocn_risk_ack:1})}),check?'primary':'danger');
        submit.id='bk-file-submit';
        if(agree){submit.disabled=true;agree.onchange=()=>submit.disabled=!agree.checked;}
      }
      filePanel.dataset.state=d.state;
    }catch{
      filePanel.dataset.state='error';
      filePanel.textContent=action==='file_resume'?tr('Нет доступной операции в этой сессии.','No operation in this session.'):
        tr('Не удалось подтвердить результат. Не повторяйте запись. Проверьте файл, права и целостность копии. Если работает фоновая задача, вернитесь к операции после её завершения.','Cannot confirm the result. Do not repeat the write. Check the file, permissions and snapshot. Resume after the worker finishes.');
    }finally{
      fileBusy=false;
      filePanel.scrollIntoView({block:'nearest'});
    }
  }
  const stats=add(finder,'div',undefined,'bx-result');
  stats.setAttribute('role','status');
  const list=add(finder,'div',undefined,'bx-list');
  const pager=add(finder,'div',undefined,'bx-row');
  const prev=button(pager,tr('Назад','Previous'),()=>browse(page-1));
  const counter=add(pager,'span');
  const next=button(pager,tr('Далее','Next'),()=>browse(page+1));
  const kinds={excluded:tr('Вне состава','Outside scope'),added:tr('Добавлено','Added'),removed:tr('Удалено','Removed'),changed:tr('Изменено','Changed'),same:tr('Без изменений','Unchanged')};
  const get=id=>points.find(p=>p.id===id);
  const describe=p=>t[p.profile]+' · '+date(p.completed)+' · '+p.id.slice(0,6);
  const fillBase=()=>{
    const old=base.value;
    base.replaceChildren(new Option(tr('Без сравнения','No comparison'),''),
      ...points.filter(p=>p.id!==point.value).map(p=>new Option(describe(p),p.id)));
    if(old!==point.value && get(old)) base.value=old;
  };
  function download(p,key) {
    const form=node('form');
    form.action=api;form.method='post';
    for(const [name,value] of Object.entries({action:'single_file',csrf:root.dataset.csrf,id:p.id,digest:p.sha256,key})){
      const input=add(form,'input');
      input.type='hidden';input.name=name;input.value=value;
    }
    root.append(form);form.submit();form.remove();
  }
  // Index reads share the vault lock. Coalesce superseded searches and
  // wait for the previous read instead of racing the lock in this tab.
  let reading=Promise.resolve();
  async function browse(n){
    const ticket=++serial, current=get(point.value), before=get(base.value);
    list.replaceChildren();pager.hidden=true;
    if(!current) return;
    go.disabled=true;stats.textContent=tr('Чтение индекса…','Reading index…');
    try{
      const result=reading.then(()=>ticket===serial?request('browse',{
        id:current.id,digest:current.sha256,page:n,query:search.value.trim(),
        base:before?.id||'',base_digest:before?.sha256||''
      }):null);
      reading=result.catch(()=>{});
      const data=await result;
      if(ticket!==serial)return;
      page=n;
      stats.replaceChildren();
      if(before){
        for(const [k,v] of Object.entries(data.counts)) add(stats,'b',kinds[k]+' '+v,'bx-'+k);
        if(data.differentScope) add(stats,'small',tr('Разный состав групп. Отсутствие в снимке не означает удаление в магазине.','Different scope. Missing files may have been excluded.'));
      }
      add(stats,'span',tr('Найдено ','Matches ')+data.matched);
      for(const row of data.items){
        const line=add(list,'div',undefined,'bx-file');
        const name=add(line,'div');
        if(before)add(name,'b',kinds[row.state]+' · ','bx-'+row.state);
        add(name,'span',row.path);
        const hash=add(name,'small','SHA-256 '+row.digest.slice(0,16)+'…');
        hash.title=row.digest;
        add(line,'span',size(row.bytes));
        const allowed=box.dataset.restore==='1'||!['configs','documents','logs'].includes(row.group);
        if(allowed) {
          const source=row.fromBase?before:current;
          const actions=add(line,'div',undefined,'bx-row');
          const b=button(actions,tr('Скачать','Download'),()=>download(source,row.key));
          if(row.restorable){
            const compare=button(actions,tr('Сравнить с магазином','Compare with store'),()=>fileAction('file_plan',{id:source.id,digest:source.sha256,key:row.key}));
            compare.classList.add('bx-compare-file');
          }
          b.setAttribute('aria-label',b.textContent+' '+row.path);
        }else add(line,'small',tr('Нужно право восстановления','Restore permission required'));
      }
      prev.disabled=page===0;next.disabled=(page+1)*25>=data.matched;
      counter.textContent=(page+1)+' / '+Math.ceil(data.matched/25);
      pager.hidden=data.matched<=25;
    }catch(e){if(ticket===serial)stats.textContent=e.message;}
    finally{if(ticket===serial)go.disabled=false;}
  }
  function open(id){
    if(id){search.value='';filePanel.replaceChildren();}
    finder.hidden=!id&&!finder.hidden;
    toggle.setAttribute('aria-expanded',String(!finder.hidden));
    if(finder.hidden){++serial;return;}
    if(id){point.value=id;fillBase();base.value='';sync();}
    browse(0);
    search.focus({preventScroll:true});
    box.scrollIntoView({block:'start'});
  }
  point.onchange=()=>{filePanel.replaceChildren();fillBase();browse(0);};
  base.onchange=()=>{filePanel.replaceChildren();browse(0);};
  search.onkeydown=e=>{if(e.key==='Enter'){e.preventDefault();browse(0);}};
  function shortcut(actions,p){
    button(actions,tr('Открыть файлы','Browse files'),()=>open(p.id));
  }
  const canMove=box.dataset.restore==='1'&&box.dataset.read==='1';
  const wizard=button(controls,tr('Переезд','Migrate'),()=>{
    const p=get(point.value);
    if(!p)return;
    transferDialog(p);
    el('xfer-mode').value='move';el('xfer-mode').dispatchEvent(new Event('change'));
  });
  wizard.id='bk-migrate';
  const full=p=>p&&p.profile==='full'&&p.consistency==='frozen'&&p.structure&&p.data;
  function sync(){
    wizard.hidden=!canMove;
    wizard.disabled=!full(get(point.value));
    wizard.title=wizard.disabled?tr('Выберите полный согласованный снимок в списке файлов','Select a consistent full snapshot in Files'):'';
  }
  point.addEventListener('change',sync);
  if(canMove){
    const help=add(box,'details',undefined,'bx-entity');
    add(help,'summary',tr('Восстановить запись или настройку','Restore a record or setting'));
    const guidance=add(help,'p',box.dataset.entity==='1'
      ?tr('Для свободного ID откройте план восстановления. Для существующего товара сравните поля с пробной базой.','Review the restore plan for a free ID. For an existing product compare fields with the trial database.')
      :tr('Сначала восстановите точку в отдельную базу SOURCE. На сервере задайте параметры подключения и каталог изображений. Сравните SOURCE с целевой базой TARGET.','Restore a snapshot to a separate SOURCE database. Configure connection and image paths on the server. Compare SOURCE against TARGET.'));
    const extra=['customer','manufacturer','information','setting'];
    const form=add(help,'div',undefined,'bx-row');
    const type=label(form,tr('Объект','Record'),node('select'));
    for(const [value,name] of [['product',tr('Товар','Product')],['category',tr('Категория','Category')],['order',tr('Заказ','Order')]]) type.add(new Option(name,value));
    if(box.dataset.entity==='1')for(const kind of extra)type.add(new Option(t['rh_'+kind],kind));
    const id=label(form,'ID',node('input'));
    id.type='number';id.min=1;id.max=2147483647;id.value='1';
    if(box.dataset.entity==='1'){
      {
      const bulk=add(help,'details',undefined,'bk-batch');
      bulk.id='bk-batch';
      add(bulk,'summary',tr('Группа удалённых товаров или категорий','Deleted products or categories'));
      add(bulk,'p',tr('Выберите от 2 до 10 свободных ID из пробной базы. Каждая запись сохраняется отдельно. При ошибке предыдущие записи останутся в магазине.','Choose 2–10 unused IDs from the trial database. Each record commits separately. Earlier changes remain after an error.'));
      const fields=add(bulk,'div',undefined,'bx-row');
      const group=label(fields,tr('Тип записей','Record type'),node('select'));
      group.add(new Option(tr('Товары','Products'),'product'));
      group.add(new Option(tr('Категории','Categories'),'category'));
      const query=label(fields,tr('Название или ID','Name or ID'),node('input'));
      query.type='search';query.maxLength=60;
      const search=button(fields,tr('Найти','Search'),find);
      const results=add(bulk,'div',undefined,'bk-results');
      const ids=label(bulk,tr('Выбранные ID через запятую','Selected IDs, comma-separated'),node('input'));
      ids.placeholder='12, 35';
      const output=add(bulk,'div'),controls=add(bulk,'div',null,'bx-row');
      output.setAttribute('aria-live','polite');
      const key='ocn-backup-batch:'+location.pathname;
      const list=()=>ids.value.split(',').map(x=>x.trim()).filter(Boolean);
      const states={ready:tr('Готово','Ready'),blocked:tr('Заблокировано','Blocked'),unknown:tr('Без подтверждения','Unconfirmed'),applied:tr('Восстановлено','Restored'),unchanged:tr('Без изменений','Unchanged'),stopped:tr('Остановлено','Stopped'),failed:tr('Ошибка','Failed')};
      const reset=()=>{
        controls.replaceChildren();output.replaceChildren();
        const chosen=list();
        for(const c of results.querySelectorAll('input'))c.checked=chosen.includes(c.value);
        button(controls,tr('Получить план','Preview')+' · '+chosen.length,()=>batch('plan',{}),'primary').disabled=chosen.length<2||chosen.length>10;
        try{
          const saved=JSON.parse(sessionStorage.getItem(key));
          if(saved)button(controls,tr('Проверить прерванную операцию','Check interrupted operation'),()=>{
            group.value=saved.kind;ids.value=saved.ids;results.replaceChildren();
            batch(saved.phase,{digest:saved.digest,point:saved.point});
          });
        }catch{}
      };
      ids.oninput=reset;
      group.onchange=()=>{ids.value='';query.value='';results.replaceChildren();reset();};
      query.onkeydown=e=>{if(e.key==='Enter'){e.preventDefault();search.click();}};
      async function find(){
        fields.inert=true;results.replaceChildren();reset();
        try{
          const data=await request('entity_batch',{kind:group.value,phase:'search',query:query.value});
          for(const item of data.rows){
            const l=add(results,'label'),c=add(l,'input');
            c.type='checkbox';c.value=String(item.id);c.checked=list().includes(c.value);
            add(l,'b','#'+item.id);add(l,'span',item.name);
            c.onchange=()=>{
              const set=new Set(list());
              if(c.checked&&set.size>=10){c.checked=false;return;}
              if(c.checked)set.add(c.value);else set.delete(c.value);
              ids.value=[...set].join(', ');reset();
            };
          }
          if(!data.rows.length||data.more)add(results,'small',data.more?tr('Уточните запрос. Показаны первые 40 записей.','Narrow the search. First 40 shown.'):t.empty);
        }catch(e){results.textContent=e.message;}finally{fields.inert=false;}
      }
      function progress(data){
        output.replaceChildren();
        const statesById=data.details||data.outcomes||{};
        states.waiting=tr('Запись не начата','Not started');
        const done=data.completed||Object.keys(statesById).filter(k=>statesById[k]==='applied');
        const items=list();
        const notes={
          conflict:tr('Запись заблокирована. Проверьте занятые ID, связи и SEO-адреса. Если осталась одна запись, восстановите её отдельно. Для нескольких составьте новый план.','Write blocked. Check IDs, dependencies and SEO URLs. Restore a single remaining record separately. Replan multiple remaining records.'),
          expired:tr('Срок плана истёк. Проверьте результат и составьте новый план.','Plan expired. Check results and prepare a new plan.'),
          uncertain:tr('Результат записи неизвестен. Сверьте историю и данные магазина до любых повторных действий.','Outcome unknown. Check history and store data before retrying.'),
          unchanged:tr('Изменения не подтверждены. Сверьте данные и составьте новый план.','No change confirmed. Check data and replan.')
        };
        if(notes[data.reason])add(output,'div',notes[data.reason],'alert alert-warning');
        add(output,'strong',tr('Восстановлено','Restored')+' · '+done.length+' / '+items.length);
        const bar=add(output,'progress');bar.max=items.length;bar.value=done.length;
        for(const k of items){
          const ok=done.map(String).includes(k);
          add(output,'div','#'+k+' · '+(ok?states.applied:states[statesById[k]]||states.unknown),ok?'text-success':'');
        }
      }
      async function batch(phase,ctx){
        const change=['prepare','step'].includes(phase);
        const selection=list().join(','),kind=group.value;
        if(change&&!confirm((phase==='prepare'?tr('Создать страховочную копию?','Create safety backup?'):tr('Записать группу? Возможна частичная запись и потеря данных.','Write this group? Partial writes and data loss are possible.'))+
          '\n'+group.selectedOptions[0].text+' · '+selection+'\n'+tr('Я проверил процедуру на тестовом магазине, сохранил независимую копию и понимаю последствия.','I tested on a test store, saved an independent backup and understand the risks.')))return;
        const remember=(phase,point,digest)=>{try{sessionStorage.setItem(key,JSON.stringify({phase,point,digest,ids:selection,kind}));}catch{}};
        fields.inert=results.inert=ids.disabled=true;
        controls.replaceChildren();output.textContent='…';
        try{
          if(phase==='step')remember('resume',ctx.point,ctx.digest);
          let data;
          for(let n=0;n<10;n++){
            data=await request('entity_batch',{phase,kind,ids:selection,...ctx,...(change?{tested:1,ocn_risk_ack:1}:{})});
            if(data.state!=='progress')break;
            progress(data);ctx.token=data.token;
          }
          output.replaceChildren();
          if(data.state==='stopped'&&data.completed){
            data=await request('entity_batch',{phase:'outcome',kind,ids:selection,point:ctx.point});
          }
          if(data.outcomes||data.completed)progress(data);
          for(const row of data.rows||[])add(output,'p','#'+row.id+' · '+states[row.state]+' · '+parts(row.counts));
          if(data.state==='ready')button(controls,tr('Создать страховочную копию','Create safety backup'),()=>batch('prepare',{digest:data.digest,token:data.token}));
          else if(['pending','running','verifying'].includes(data.state)){
            remember('review',data.id,ctx.digest);
            add(output,'p',tr('Ожидаем фоновую копию','Waiting for safety backup')+' · '+data.id);
            button(controls,tr('Проверить готовность','Check readiness'),()=>batch('review',{digest:ctx.digest,point:data.id}));
          }else if(data.state==='reviewed'){
            add(output,'p',tr('Страховочная копия','Safety copy')+' · '+data.point);
            button(controls,data.outcomes?tr('Продолжить','Resume'):tr('Восстановить группу','Restore group'),()=>batch('step',{...ctx,token:data.token}),'danger');
          }else{
            if(data.state==='applied'||(data.outcomes&&Object.values(data.outcomes).every(s=>s==='applied')))try{sessionStorage.removeItem(key);}catch{}
            if(states[data.state])add(output,'p',states[data.state]);
          }
        }catch(e){
          output.textContent=e.message;
          if(ctx.point)button(controls,tr('Сверить результат','Reconcile result'),()=>batch('resume',{point:ctx.point,digest:ctx.digest}));
        }finally{
          fields.inert=results.inert=ids.disabled=false;
          button(controls,tr('К выбору записей','Select records'),reset);
        }
      }
      function parts(c){return [tr('Атрибуты','Attributes'),tr('Опции','Options'),tr('Значения','Values'),tr('Изображения','Images')].map((k,i)=>k+' '+[c.attributes,c.options,c.values,c.images][i]).join(' · ');}
      reset();
      }
      const preview=button(form,tr('Проверить и показать план','Review restore plan'),()=>run('entity_plan'),'primary');
      preview.id='bk-record-plan';
      const compare=button(form,tr('Сравнить поля','Compare fields'),()=>run('entity_plan',null,null,'compare'));
      compare.id='bk-compare-product';
      const record=()=>type.value==='setting'?String(Number(id.value)+1):id.value;
      const notice=add(help,'p',undefined,'alert alert-info');
      notice.hidden=true;
      let setting;
      type.addEventListener('change',()=>{
        compare.hidden=type.value!=='product';
        const config=type.value==='setting';
        if(setting){setting.parentElement.remove();setting=null;}
        id.parentElement.firstChild.textContent=config?tr('ID магазина','Store ID'):'ID';
        id.min=config?0:1;
        id.max=config?2147483646:2147483647;
        if(config){
          id.value='0';
          setting=label(form,tr('Параметр','Key'),node('select'));
          form.insertBefore(setting.parentElement,preview);
          for(const [key,name] of [
            ['pagination',tr('На странице витрины','Store page size')],
            ['pagination_admin',tr('На странице админки','Admin page size')],
            ['product_count',tr('Количество товаров','Product count')],
            ['stock_display',tr('Показ остатка','Display stock')],
            ['stock_warning',tr('Предупреждение об остатке','Stock warning')],
            ['review_status',tr('Отзывы','Reviews')]
          ])setting.add(new Option(name,'config_'+key));
          setting.onchange=clear;
        }else if(id.value==='0')id.value='1';
        guidance.hidden=extra.includes(type.value);
        notice.hidden=!guidance.hidden;
        notice.textContent={
          customer:tr('Вернутся профиль и адреса. Вход и рассылка будут отключены. Пароли, токены, произвольные поля и платёжные данные не переносятся.','Profile and addresses only. Login and newsletter will be disabled. Passwords, tokens, custom fields and payment data are excluded.'),
          manufacturer:tr('Проверим изображение, магазины, товары, макеты и SEO-адреса. Товары не изменятся.','Checks image, stores, products, layouts and SEO URLs. Products stay unchanged.'),
          information:tr('Страница вернётся выключенной. Проверьте тексты и HTML на всех языках перед публикацией.','The restored page will be disabled. Check all translations and HTML before publishing.'),
          setting:tr('0 — основной магазин. Восстанавливается один разрешённый параметр. Ключи доступа и настройки подключений исключены.','0 is the default store. Restore one allowed setting. Credentials and connection settings are excluded.')
        }[type.value]||'';
        cli.hidden=extra.includes(type.value);
      });
      const panel=add(help,'div',undefined,'bx-plan');
      panel.id='bk-record-result';
      panel.setAttribute('aria-live','polite');
      const clear=()=>{panel.replaceChildren();delete panel.dataset.state;};
      for(const field of [type,id])field.addEventListener('input',clear);
      const review=button(form,tr('Проверить страховочную копию','Check safety backup'),()=>run('entity_check'),'outline-primary');
      review.id='bk-record-check';
      const key=()=> 'ocn-backup-point-'+type.value+'-'+id.value;
      async function outcome(reverse,point){
        let hint='';
        try{hint=sessionStorage.getItem(key())||'';}catch{ /* storage disabled */ }
        const value=point||prompt(tr('ID страховочной копии','Safety backup ID'),hint);
        if(!value)return;
        clear();
        try{
          const reply=await request('entity_result',{kind:type.value,record:record(),point:value,reverse:reverse?1:0});
          const text={
            applied:tr('Восстановление подтверждено','Restore confirmed'),
            undone:tr('Откат подтверждён','Undo confirmed'),
            unchanged:tr('База соответствует состоянию до операции. Проверьте изображения.','Database matches the previous state. Check images.')
          }[reply.state];
          if(!text)throw Error();
          panel.dataset.state=reply.state;
          add(panel,'b',text);
          add(panel,'small',value);
        }catch(e){
          panel.dataset.state='unknown';
          panel.textContent=tr('Исход не установлен. Не повторяйте запись. Проверьте БД, файлы и ID страховочной копии.','Outcome unknown. Do not retry. Inspect the database, files and safety backup ID.');
        }
      }
      const results=add(help,'details');
      add(results,'summary',tr('Проверить результат после обрыва связи','Check outcome after disconnection'));
      button(results,tr('Результат восстановления','Restore result'),()=>outcome(false),'outline-secondary');
      button(results,tr('Результат отката','Undo result'),()=>outcome(true),'outline-secondary');
      function renderFields(data){
        const picking=data.state==='compare';
        const names={
          model:tr('Модель','Model'),sku:'SKU',location:tr('Расположение','Location'),
          price:tr('Цена','Price'),quantity:tr('Остаток','Stock'),minimum:tr('Минимум','Minimum'),
          status:tr('Статус','Status'),sort_order:tr('Порядок','Sort order'),image:tr('Изображение','Image'),
          name:tr('Название','Name'),description:tr('Описание','Description'),tag:tr('Теги','Tags'),
          meta_title:'Meta Title',meta_description:'Meta Description',meta_keyword:'Meta Keywords'
        };
        const reasons={language:tr('Языки не совпадают','Language mismatch'),permission:tr('Нет права UPDATE','UPDATE required'),row:tr('Нет парной строки','Unmatched row'),
          image:tr('Проверьте файл или конфликт содержимого','Check file or content conflict'),
          missing:tr('Файл отсутствует в магазине','Missing store file')};
        const section=add(panel,'div',undefined,'bx-card-diff');
        const title=picking?tr('Отличия товара','Product differences'):tr('Выбранные поля','Selected fields');
        add(section,'h3',title+' #'+data.id+' · '+data.fields.length);
        if(!data.fields.length){
          add(section,'p',tr('В проверяемых полях отличий нет.','No differences in supported fields.'));
          return;
        }
        if(picking)add(section,'p',tr('Отметьте только то, что нужно заменить. Цена и остаток сохранятся, если их не выбирать.','Select only fields to replace. Leave price and stock unchecked to keep them.'));
        const headings=data.state==='applied'
          ?[tr('Поле','Field'),tr('Было','Before'),tr('Стало','After')]
          :[tr('Поле','Field'),tr('Сейчас','Current'),tr('В копии','Backup')];
        const header=add(section,'div',undefined,'bx-field-line bx-field-head');
        for(const h of headings)add(header,'strong',h);
        const selected=new Set();
        for(const field of data.fields){
          const row=add(section,'div',undefined,'bx-field-line');
          const label=add(row,'label');
          const [table,index]=field.code.split('.');
          const caption=names[field.column]+(table==='product_description'? ' · '+(field.language||index):
            table==='product_image'?tr(' · галерея #',' · gallery #')+index:'');
          if(picking){
            const check=add(label,'input',undefined,'form-check-input');
            check.type='checkbox';check.value=field.code;check.disabled=!!field.reason;
            check.onchange=()=>{
              if(check.checked)selected.add(field.code);else selected.delete(field.code);
              row.classList.toggle('is-picked',check.checked);
              next.disabled=!selected.size;
              next.textContent=nextLabel+' · '+selected.size;
            };
          }
          const name=add(label,'span',caption);
          if(field.reason)add(name,'small',reasons[field.reason],'text-danger');
          for(const [i,value] of [field.current,field.backup].entries()){
            const cell=add(row,'div');
            add(cell,'strong',headings[i+1],'bx-field-mobile');
            add(cell,'div',value===null?'—':value===''?tr('(пусто)','(empty)'):String(value),'bx-field-value');
          }
        }
        const nextLabel=tr('Проверить выбранные поля','Review selected fields');
        const next=picking?button(section,nextLabel,()=>run('entity_plan',null,null,[...selected].join(',')),'primary'):null;
        if(next){next.disabled=true;next.id='bk-fields-review';}
      }
      async function run(action,token,point,fields){
        const apply=action==='entity_prepare'||action==='entity_apply';
        if(!id.reportValidity()||!id.value)return;
        clear();
        if(setting){
          setting.disabled=true;
          if(action==='entity_plan')fields=setting.value;
        }
        review.disabled=compare.disabled=preview.disabled=type.disabled=id.disabled=true;
        panel.textContent=tr('Проверка…','Checking…');
        try{
          if(point){try{sessionStorage.setItem(key(),point);}catch{ /* optional hint */ }}
          const data=await request(action,{
            kind:type.value,record:record(),...(setting?{setting_key:setting.value}:{}),...(fields?{fields}:{}),...(apply?{token,tested:1,ocn_risk_ack:1}:{})
          });
          panel.replaceChildren();
          panel.dataset.state=data.state;
          if(['pending','running','verifying','failed'].includes(data.state)){
            const text={
              pending:tr('Копия в очереди. На сервере должен работать CLI worker.','Queued. The server must run the CLI worker.'),
              running:tr('Создаётся страховочная копия','Creating safety backup'),
              verifying:tr('Проверяется страховочная копия','Verifying safety backup'),
              failed:tr('Создание копии прервано. Получите новый план.','Backup failed. Request a new plan.')
            };
            add(panel,'b',text[data.state]);
            add(panel,'small',data.id+' · '+tr('Файлы','Files')+' '+(data.files_processed||0)+' / '+data.files_total+' · '+tr('Таблицы','Tables')+' '+data.processed+' / '+data.total);
            add(panel,'p',tr('Данные магазина не изменены. После завершения нажмите «Проверить страховочную копию» и подтвердите новый план.','No store changes. When complete, click Check safety backup and confirm the refreshed plan.'));
            return;
          }
          if(data.state==='compare'){renderFields(data);return;}
          const done=data.state==='applied', blocked=data.state==='blocked';
          add(panel,'b',done?(data.fields?tr('Поля восстановлены','Fields restored'):tr('Запись восстановлена','Record restored')):blocked?tr('Восстановление заблокировано','Restore blocked'):tr('Можно восстановить','Ready to restore'),blocked?'text-danger':'text-success');
          add(panel,'p',data.source+' → '+data.target+' · '+(data.type==='setting'?tr('Магазин','Store'):type.selectedOptions[0].text)+' #'+(data.store??data.id)+' · '+tr('Строк','Rows')+' '+Object.values(data.tables).reduce((a,b)=>a+b,0));
          if(data.components&&data.type==='product')add(panel,'p',parts(data.components));
          if(data.fields&&!blocked)renderFields(data);
          if(data.setting){
            const line=add(panel,'div',undefined,'bx-field-line bx-safety');
            add(line,'strong',data.setting.key);
            add(line,'span',(done?tr('Было','Before'):tr('Сейчас','Current'))+' · '+(data.setting.current??'—'));
            add(line,'strong',(done?tr('Стало','After'):tr('В копии','Backup'))+' · '+data.setting.backup);
          }
          const grid=add(panel,'div',undefined,'bx-row');
          for(const [name,n] of Object.entries(data.tables))if(n)add(grid,'span',name+' × '+n);
          for(const item of data.files)add(panel,'small',({reuse:tr('Уже есть','Already present'),create:tr('Добавить','Add'),blocked:tr('Заблокировано','Blocked')})[item.action]+' · '+item.path);
          if(data.checkpoint){
            const point=add(panel,'div',undefined,'bx-safety');
            add(point,'b',tr('Страховочная копия · защита 7 дней','Safety backup · protected for 7 days'));
            add(point,'small',data.checkpoint.id);
            if(done&&data.undo){
              add(point,'p',data.fields||data.setting?tr('Откат вернёт прежние значения в течение 5 минут при неизменной базе. Файлы сохранятся.','Undo restores prior values within 5 minutes if the database is unchanged. Files stay in place.'):tr('Откат удалит только добавленные строки. Файлы сохранятся. Доступно 5 минут при неизменной базе до следующей операции.','Undo removes only inserted rows. Files stay in place. Available for 5 minutes before the next operation if the database is unchanged.'));
              const confirm=add(point,'label');
              const agree=add(confirm,'input');agree.type='checkbox';agree.className='form-check-input';
              confirm.append(tr('Я проверил откат на тестовом магазине, сохранил независимую копию и понимаю риск потери данных.','I tested undo on a test store, kept an independent backup and understand the risk of data loss.'));
              const undo=button(point,tr('Откатить восстановление','Undo restore'),async()=>{
                if(!agree.checked||undo.disabled)return;
                if(setting)setting.disabled=true;
                undo.disabled=agree.disabled=type.disabled=id.disabled=compare.disabled=preview.disabled=true;
                try{
                  const reply=await request('entity_undo',{kind:data.type,record:data.id,...(data.setting?{setting_key:data.setting.key}:{}),token:data.undo,tested:1,ocn_risk_ack:1});
                  if(reply.state!=='undone')throw Error();
                  panel.replaceChildren();
                  add(panel,'b',tr('Восстановление отменено','Restore undone'),'text-success');
                  add(panel,'p',data.fields||data.setting?tr('Прежние значения полей восстановлены.','Previous field values restored.'):tr('Добавленные строки удалены. Изображения и страховочная копия сохранены.','Inserted rows removed. Images and the safety backup retained.'));
                  add(panel,'small',data.checkpoint.id);
                  panel.dataset.state='undone';
                }catch(e){
                  await outcome(true,data.checkpoint.id);
                }finally{if(setting)setting.disabled=false;type.disabled=id.disabled=compare.disabled=preview.disabled=false;}
              },'outline-danger');
              undo.id='bk-record-undo';undo.disabled=true;undo.classList.add('mt-3');
              agree.onchange=()=>undo.disabled=!agree.checked;
            }
          }
          if(blocked){
            add(panel,'p',data.type==='setting'?tr('Проверьте магазин и параметр. Одинаковые, отсутствующие в копии и недопустимые значения не записываются.','Check the store and key. Identical, missing or invalid backup values cannot be applied.'):data.fields?tr('Проверьте ID, наличие товара в обеих базах, выбранные поля и права UPDATE. Заново сравните карточки.','Check ID, both product records, selected fields and UPDATE permissions. Compare again.'):tr('Проверьте занятые ID, связи и изображения. Не удаляйте существующие записи для обхода проверки.','Check occupied IDs, references and images. Do not delete existing records to bypass checks.'));
            const more=add(panel,'details');
            add(more,'summary',tr('Причины блокировки','Blocking checks')+' · '+data.blockers.length);
            for(const issue of data.blockers)add(more,'small',issue);
          }else if(!done){
            add(panel,'p',extra.includes(data.type)?({
              customer:tr('В магазин вернутся персональные данные. Проверьте основание для их восстановления.','Personal data will be restored. Verify that you may restore it.'),
              setting:tr('Текущее значение будет заменено. Проверьте ID магазина.','This replaces the current value. Verify the store ID.'),
              information:tr('Проверьте соответствие языков и SEO-адресов.','Verify languages and SEO URLs.'),
              manufacturer:tr('Проверьте привязку к магазинам и путь к логотипу.','Check the linked stores and logo path.')
            }[data.type]+tr(' Нужна полная страховочная копия. План действует 5 минут.',' A full safety backup is required. Plan valid for 5 minutes.')):data.fields?tr('Выбранные значения будут заменены данными копии. Остальные поля сохранятся. План действует 5 минут.','Backup values will replace the selected fields. Other fields stay unchanged. Plan valid for 5 minutes.'):tr('Запись требует проверенной полной копии с защитой на 7 дней. Могут вернуться старые цены, остатки и персональные данные. Заказ не проведёт оплату и не изменит остатки. План действует 5 минут.','Writing requires a verified full backup protected for 7 days. Old prices, stock and private data may return. Restoring an order does not charge or adjust stock. Plan valid for 5 minutes.'),'text-warning-emphasis');
            const consent=add(panel,'label');
            const ack=add(consent,'input');ack.type='checkbox';ack.className='form-check-input me-2';
            consent.append(tr('Я проверил процедуру на тестовом магазине, сохранил независимую копию базы и файлов, остановил запись и понимаю последствия.','I tested on a test store, kept an independent database and file backup, stopped writes and understand the consequences.'));
            const submit=button(panel,data.checkpoint?(data.fields?tr('Восстановить поля','Restore fields'):tr('Восстановить запись','Restore record')):tr('Создать страховочную копию','Queue safety backup'),
              ()=>run(data.checkpoint?'entity_apply':'entity_prepare',data.token,data.checkpoint?.id),'danger');
            submit.id='bk-record-apply';submit.classList.add('mt-3','d-block');submit.disabled=true;
            ack.onchange=()=>submit.disabled=!ack.checked;
          }
        }catch(e){
          if(point)await outcome(false,point);
          else if(action==='entity_check')panel.textContent=tr('Проверка пока недоступна. Во время снимка магазин может кратковременно не отвечать. Повторите проверку через несколько секунд. Если сессия истекла, получите новый план.','Check unavailable. The store may briefly pause during backup. Check again in a few seconds. If the session expired, request a new plan.');
          else panel.textContent=e.message+' '+tr('Проверьте очередь или получите новый план.','Check the queue or request a new plan.');
        }
        finally{if(setting)setting.disabled=false;review.disabled=compare.disabled=preview.disabled=type.disabled=id.disabled=false;}
      }
    }else add(help,'small',tr('Для записи из админки включите обслуживание, остановите запись и настройте отдельную учётную запись на сервере.','To restore here, enable maintenance, stop writes and configure a separate database user on the server.'));
    const cli=add(help,'details');
    add(cli,'summary',tr('Команда CLI и просмотр JSON','CLI command and JSON preview'));
    const command=add(cli,'code');
    const update=()=>{command.textContent=id.validity.valid&&Number(id.value)>0?
      'php system/library/cli/entities.php plan SOURCE TARGET oc_ '+type.value+' '+Number(id.value):tr('Укажите целый ID','Enter an integer ID');};
    type.onchange=id.oninput=update;update();
    add(cli,'small',tr('Команда только показывает план. Замените имена баз и префикс. Проверьте связи, конфликты и файлы. Для записи через CLI нужны независимая копия, остановка записи и явное подтверждение.','Preview only. Replace the database names and prefix. Review links, conflicts and files. CLI apply requires an independent backup, offline target and explicit confirmation.'));
    const json=label(cli,tr('Предпросмотр результата plan · JSON с сервера','Preview plan output · JSON from server'),node('input'));
    json.type='file';json.accept='.json,application/json';
    const summary=add(cli,'div',undefined,'bx-plan');
    summary.setAttribute('aria-live','polite');
    const reset=()=>{json.value='';summary.replaceChildren();};
    type.addEventListener('change',reset);id.addEventListener('input',reset);
    json.onchange=async()=>{
      const file=json.files[0];
      if(!file)return;
      try{
        if(file.size>1048576)throw Error();
        const data=JSON.parse(await file.text());
        if(json.files[0]!==file)return;
        if(data.type!==type.value||data.id!==Number(id.value)||!['ready','blocked'].includes(data.state)||
          !Array.isArray(data.files)||!Array.isArray(data.blockers)||!data.target||!data.source||
          !data.tables||Array.isArray(data.tables)||Object.keys(data.tables).length>50||
          Object.values(data.tables).some(n=>!Number.isSafeInteger(n)||n<0||n>5000)) throw Error();
        summary.replaceChildren();
        const blocked=data.state==='blocked'||data.blockers.length>0;
        add(summary,'b',blocked?tr('Есть препятствия','Blocked'):tr('План подготовлен','Preview ready'),blocked?'text-danger':'text-success');
        add(summary,'p',data.source+' → '+data.target+' · '+tr('Строк','Rows')+' '+Object.values(data.tables).reduce((a,b)=>a+b,0)+' · '+t.files+' '+data.files.length);
        const grid=add(summary,'div',undefined,'bx-row');
        for(const [name,count] of Object.entries(data.tables))if(count)add(grid,'span',name+' × '+count);
        for(const issue of data.blockers.slice(0,25))add(summary,'div',String(issue),'text-danger');
        for(const f of data.files.slice(0,25))add(summary,'small',f.action+' · '+f.path);
        if(data.files.length>25||data.blockers.length>25)add(summary,'small',tr('Показаны первые 25. Сверьте полный план на сервере.','First 25 displayed. Review the full plan on the server.'));
        add(summary,'small',tr('Локальный просмотр без отправки на сервер. CLI проверит план заново перед записью.','Local preview only. CLI checks the plan again before writing.'));
      }catch(e){summary.textContent=tr('Проверьте формат, тип и ID. Максимум 1 МиБ.','Check format, type and ID. Maximum 1 MiB.');}
    };
  }
  function refresh(state){
    const p=state.restore_progress;
    resume.hidden=!p?.state;
    if(p?.state)resume.textContent=tr('Последняя операция CLI','Last CLI operation')+' · '+date(p.updated_at)+' · '+
      ({verified:tr('проверено','verified'),failed:tr('ошибка','failed'),copying:tr('копирование','copying')})[p.state]+' · '+meter(p);
    points=state.copies.filter(item=>item.files>0);
    toggle.hidden=box.dataset.read!=='1';
    toggle.disabled=!points.length;
    const saved=point.value;
    point.replaceChildren(...points.map(p=>new Option(describe(p),p.id)));
    if(get(saved))point.value=saved;
    fillBase();sync();
    if(!finder.hidden){
      if(points.length)browse(0);
      else {++serial;finder.hidden=true;toggle.setAttribute('aria-expanded','false');}
    }
  }
  let selected='',step=0;
  function move(p,mode,destination,valid){
    const host=el('relocate');
    if(!host)return;
    host.hidden=mode!=='move';
    for(const element of el('transfer').querySelectorAll(':scope > h3, :scope > h3 + small, :scope > h3 + small + code'))element.hidden=!host.hidden;
    if(host.hidden){selected='';return;}
    if(selected!==p.id+destination){step=0;selected=p.id+destination;}
    const steps=[
      [tr('Исходная копия','Source snapshot'),describe(p)+' · '+p.tables+' '+t.tables+' · '+p.files+' '+t.files,
        tr('Создайте независимый полный снимок. Сохраните квитанцию отдельно.','Keep an independent full snapshot and a separate receipt.')],
      [tr('Подготовка цели','Prepare the target'),destination,
        tr('Скачайте задание ниже. Перенесите зашифрованный экспорт и ключ разными каналами. Подготовьте пустую базу и каталог.','Download the task below. Deliver the encrypted export and key separately. Prepare an empty database and directory.')],
      [tr('Проверка плана','Review the plan'),'php system/backup.php transfer plan < ocn-transfer.json',
        tr('На новом сервере откройте экспорт и сверьте хеш. Сравните ожидаемые файлы и таблицы. При конфликте остановитесь.','Open the export and verify the digest on the new server. Review the files and tables. Stop on conflicts.')],
      [tr('Пробный запуск и возврат','Trial and fallback'),tr('Заказы · Остатки · Документы','Orders · Stock · Documents'),
        tr('Отключите платежи и письма. Проверьте витрину и вход. Перед переключением остановите запись и повторите перенос свежей точки. Сохраните прежний сервер для возврата. DNS меняется вручную.','Disable payments and email. Check storefront and login. Freeze writes and repeat with a fresh snapshot before cutover. Keep the source for fallback. DNS changes are manual.')]
    ];
    host.replaceChildren();
    const [name,summary,hint]=steps[step];
    add(host,'b',(step+1)+' / 4 · '+name);
    add(host,'code',summary);
    add(host,'p',hint);
    const nav=add(host,'div',undefined,'bx-row');
    const back=button(nav,tr('Назад','Back'),()=>{--step;move(p,mode,destination,valid);});
    back.disabled=!step;
    if(step<3)button(nav,tr('Далее','Next'),()=>{++step;move(p,mode,destination,valid);}).disabled=!valid;
  }
  return {refresh,shortcut,move,meter};
};
