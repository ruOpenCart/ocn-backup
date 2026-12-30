document.addEventListener('bk-ready', ({detail:{api,ru}}) => {
  const root = document.getElementById('bk-destinations');
  if (!root) return;
  const text = (r,e) => ru ? r : e;
  const labels = {
    verified:text('Проверено','Verified'), audit:text('Проверка хранилищ','Storage audit'),
    push:text('Отправка по SFTP','SFTP upload'), pull:text('Получение по SFTP','SFTP download'),
    queued:text('В очереди','Queued'), running:text('Выполняется','Running'), interrupted:text('Прервано','Interrupted'),
    ready:text('Готово','Ready'), changed:text('Адрес изменён. Подтвердите заново','Target changed. Confirm again'),
    offline:text('Нет данных','No data'), pending:text('Нет пробы','Not tested'), none:'—',
    failed:text('Ошибка','Failed'), passed:text('Восстановлено','Restored'),
    connected:text('Соединение проверено','Connected'), transferred:text('Отправлено','Transferred'),
    config:text('Проверьте профиль','Check profile'), unsupported:text('Нет поддержки PHP','PHP support missing'),
    key:text('Проверьте ключи или профиль','Check keys or profile'), database:text('База данных','Database'),
    busy:text('Занято','Busy'), verify:text('Проверка','Verification'), limit:text('Лимит','Limit'),
    remote:text('Сервер','Server'), disk:text('Место на диске','Disk space'), quota:text('Квота','Quota'),
    paused:text('Повтор через 5 минут','Retry in 5 minutes'), revoked:text('Нет доступа','Access denied')
  };
  const names = {s3:'S3',minio:'MinIO',webdav:'WebDAV',sftp:'SFTP'};
  function add(parent,tag,value,classes) {
    const element = document.createElement(tag);
    if (value !== undefined) element.textContent = value;
    if (classes) element.className = classes;
    parent.append(element);
    return element;
  }
  function button(parent,label,fn) {
    const btn = add(parent,'button',label,'btn btn-sm btn-outline-primary');
    btn.type = 'button';
    btn.onclick = fn;
    return btn;
  }
  const stamp = at => at ? new Date(at*1000).toISOString().slice(0,16).replace('T',' ')+' UTC' : '—';
  const title = add(root,'div',undefined,'d-flex flex-wrap align-items-center gap-2 mb-2');
  add(title,'h5',text('Внешние назначения','External destinations'),'me-auto mb-0');
  button(title,text('Обновить','Refresh'),()=>request('status'));
  add(root,'p',text('Новые полные копии и копии базы по расписанию отправляются в зашифрованном виде. Ручные копии не передаются. Проверка связи не заменяет пробное восстановление.',
    'New scheduled database and full backups are sent encrypted. Manual copies stay local. A connection check is not a restore test.'));
  const setup = add(root,'details',undefined,'mb-3');
  add(setup,'summary',text('Настройка на сервере','Server setup'));
  add(setup,'p',text('Создайте профили и ключи вне сайта. Сохраните независимую копию ключа. В каталоге модуля выполните первую команду один раз, вторую добавьте в cron каждые пять минут.',
    'Create profiles and keys outside the web root. Keep a separate key backup. In the extension directory run the first command once, then schedule the second every five minutes.'));
  for (const cmd of ['profiles','dispatch']) add(setup,'code','php system/backup.php vault '+cmd+' --tested','d-block text-break');
  const alert = add(root,'div');
  alert.setAttribute('role','status');
  const panel = add(root,'div');
  let busy = false;
  function show(data) {
    panel.replaceChildren();
    add(panel,'p',text('Последний вызов обработчика','Last worker run')+' · '+stamp(data.worker),'text-body-secondary');
    const policy=data.server;
    if(policy){
      const form=add(panel,'div',undefined,'bk-server');
      form.id='bk-server';
      const section=(heading,icon)=>{
        const box=add(form,'div',undefined,'bk-server-card');
        const h=add(box,'h3');
        add(h,'i',undefined,'fa-solid fa-'+icon+' me-2');
        h.append(heading);
        return box;
      };
      const field=(parent,caption,value,max)=>{
        const l=add(parent,'label',caption);
        const input=add(l,'input',undefined,'form-control');
        input.type='number';input.min=0;input.max=max;input.required=true;input.value=value;
        return input;
      };
      const local=section(text('Защита и нагрузка','Protection and load'),'shield-halved');
      const days=field(local,text('Защита новых копий, дней','Protect new backups, days'),policy.hold,365);
      const pause=field(local,text('Пауза обработчика, мс','Worker pause, ms'),policy.pause,2000);
      add(local,'small',text('Уже назначенную защиту сократить нельзя. Минимумы сервера имеют приоритет.','Existing holds cannot be shortened. Server minimums take priority.'));
      const checks=section(text('Проверка целостности','Integrity check'),'list-check');
      const hours=field(checks,text('Интервал, ч · 0 отключает','Interval, hours · 0 disables'),policy.hours,168);
      const namesList=add(checks,'div',undefined,'d-flex gap-2 flex-wrap');
      const providers=[];
      for(const [code,label] of Object.entries(names)){
        const l=add(namesList,'label');
        const c=add(l,'input');c.type='checkbox';c.value=code;c.checked=policy.providers.includes(code);c.disabled=!data.rows[code].ready;
        l.append(' '+label);providers.push(c);
      }
      add(checks,'small',text('Следующая проверка','Next audit')+' · '+stamp(policy.next));
      const move=section(text('Перенос по SFTP','SFTP transfer'),'right-left');
      const direction=add(move,'select',undefined,'form-select');
      for(const [k,n] of [['push',text('Отправить копию','Send backup')],['pull',text('Получить архив','Receive archive')]])direction.add(new Option(n,k));
      const id=add(move,'input',undefined,'form-control'),digest=add(move,'input',undefined,'form-control');
      for(const [el,caption,len] of [[id,text('ID копии','Backup ID'),32],[digest,'SHA-256',64]]){
        el.placeholder=caption;el.setAttribute('aria-label',caption);el.required=true;el.maxLength=len;el.pattern='[0-9a-f]{'+len+'}';el.autocomplete='off';
      }
      const confirm=(op,args)=>{
        if(window.confirm(text('Проверено на тестовом магазине. Я сохранил независимую копию, понимаю риск передачи данных и затраты трафика. Разрешаю указанную операцию.','Tested on a test store. I have an independent backup, understand transfer risks and traffic costs, and authorize this operation.')+'\n'+op+' '+(args.id||args.providers||'')))request(op,{...args,tested:'1',ocn_risk_ack:'1'});
      };
      button(move,text('Поставить в очередь','Queue transfer'),()=>{
        if(id.reportValidity()&&digest.reportValidity())confirm(direction.value,{id:id.value,digest:digest.value});
      }).disabled=!data.rows.sftp.ready||!!policy.pending;
      add(move,'small',data.rows.sftp.ready?text('Получение не меняет магазин.','Receiving does not modify the store.'):text('Подключите профиль SFTP через CLI.','Configure SFTP via CLI.'));
      const tools=add(panel,'div',undefined,'d-flex flex-wrap gap-2 align-items-center mb-3');
      button(tools,text('Сохранить параметры','Save settings'),()=>{
        if(![days,pause,hours].every(i=>i.reportValidity()))return;
        const selected=providers.filter(c=>c.checked&&!c.disabled).map(c=>c.value);
        if(+hours.value&&!selected.length){alert.textContent=text('Выберите доступное хранилище.','Choose an available destination.');return;}
        confirm('policy',{hold:days.value,pause:pause.value,hours:hours.value,providers:selected.join(',')});
      }).disabled=!!policy.pending;
      button(tools,text('Проверить сейчас','Audit now'),()=>confirm('audit',{providers:policy.providers.join(',')})).disabled=!policy.hours||!!policy.pending;
      const attempts=n=>text('Попыток','Attempts')+' · '+n;
      if(policy.pending){
        const box=add(panel,'div',undefined,'alert '+(policy.phase==='interrupted'?'alert-warning':'alert-info'));
        add(box,'strong',labels[policy.pending]+' · '+labels[policy.phase]);
        add(box,'div',stamp(policy.started||policy.queued)+' · '+attempts(policy.attempts));
        if(policy.phase==='interrupted')add(box,'div',text('Обработчик остановился без подтверждения. Сверьте назначение и файл. Следующий запуск service повторно проверит задание.','Worker stopped without confirmation. Check the destination and file. The next service run will recheck the task.'));
      }else if(policy.result){
        const r=policy.result;
        add(panel,'div',[labels[r.kind],labels[r.state],labels[r.reason],stamp(r.at),attempts(r.attempts||1)].filter(Boolean).join(' · '),'alert '+(r.state==='failed'?'alert-warning':'alert-success'));
      }
      add(panel,'code','php system/backup.php service DATABASE PREFIX --tested','d-block mb-3 text-break');
    }
    const grid = add(panel,'div',undefined,'row g-2 mb-3');
    const choices = [];
    for (const [name,label] of Object.entries(names)) {
      const row = data.rows[name];
      const card = add(add(grid,'div',undefined,'col-12 col-md-6'),'div',undefined,'border rounded p-3 h-100');
      const toggle = add(card,'label',undefined,'d-flex align-items-center gap-2 fw-bold');
      const input = add(toggle,'input',undefined,'form-check-input mt-0');
      input.type = 'checkbox';
      input.value = name;
      input.checked = row.enabled;
      input.disabled = !row.ready && !row.enabled;
      toggle.append(label);
      choices.push(input);
      const configured = name==='sftp' && row.profile==='ready';
      add(card,'div',configured ? text('Профиль настроен','Profile configured') : labels[row.profile] || '—',
        !configured && row.ready && row.profile==='ready' ? 'text-success' : 'text-body-secondary');
      if (row.object_lock) add(card,'small','Object Lock · '+row.object_lock.mode+' · '+row.object_lock.until,'d-block text-break');
      add(card,'div',text('В очереди','Queued')+' · '+row.pending);
      add(card,'div',[labels[row.state],labels[row.reason],row.at && stamp(row.at)].filter(Boolean).join(' · ') || '—',
        row.state==='failed' ? 'text-danger' : 'text-body-secondary');
      if (name==='sftp') {
        const detail = add(card,'div',undefined,'border rounded my-2 p-2 small');
        detail.dataset.sftp = row.state;
        const verified = row.ready && row.profile==='ready' && ['connected','transferred'].includes(row.state);
        add(detail,'strong',verified ? text('Ключ сервера проверен · SHA-256','Host key verified · SHA-256')
          : text('Проверка ключа сервера · SHA-256','Host key verification · SHA-256'),verified?'text-success':'');
        if (row.reason==='revoked') add(detail,'div',text('Сверьте отпечаток сервера по независимому каналу и проверьте ключ доступа.',
          'Verify the host fingerprint independently and check your access key.'),'text-danger');
        if (row.sftp) {
          const m = row.sftp;
          add(detail,'div',text('Проверено чтением','Read back')+' · '+m.parts+text(' частей',' parts'));
          add(detail,'div',text('Повторно использовано','Reused')+' · '+m.reused);
          add(detail,'div',text('Зашифровано','Encrypted')+' · '+(m.bytes/1048576).toLocaleString(ru?'ru-RU':'en-GB',{maximumFractionDigits:2})+text(' МиБ',' MiB'));
        } else add(detail,'div',text('Отпечаток задаётся на сервере магазина.','Configure the fingerprint on the store server.'));
      }
      if (name==='s3'||name==='minio') {
        const detail = add(card,'div',undefined,'border rounded my-2 p-2 small');
        add(detail,'strong',text('Шифрование до отправки','Encrypted before upload'));
        add(detail,'div',text('Объекты до 4 МиБ · проверка чтением','Objects up to 4 MiB · read-back verification'));
        const m = row.s3;
        if (m) {
          const mib = n => (n/1048576).toLocaleString(ru?'ru-RU':'en-GB',{maximumFractionDigits:2});
          add(detail,'div',text('Проверено частей','Parts verified')+' · '+m.parts+
            text('  /  повторно использовано','  /  reused')+' · '+m.reused,'fw-bold text-success');
          if (m.used !== null) {
            add(detail,'div',text('После отправки в каталоге','Prefix after upload')+' · '+mib(m.used)+
              (m.quota?' / '+mib(m.quota):'')+text(' МиБ',' MiB'));
            if (m.quota) {
              const bar = add(detail,'progress',undefined,'w-100');
              bar.max=m.quota;
              bar.value=m.used;
              bar.setAttribute('aria-label',text('Занято в каталоге','Prefix usage'));
            }
          }
        }
        if (row.pending && row.reason==='quota') add(detail,'div',text('Проверьте лимит каталога и квоту сервиса. Копия остаётся в очереди.',
          'Check the prefix limit and service quota. The backup stays queued.'),'text-danger');
      }
      add(card,'div',text('Проба','Trial')+' · '+(labels[row.probe] || '—')+(row.probe_at?' · '+stamp(row.probe_at):''),'small mb-2');
      button(card,row.check ? text('Проверка в очереди','Check queued') : text('Проверить связь','Check connection'),()=>{
        if (window.confirm(text('Я проверил настройки на тестовом магазине и разрешаю обращение к хранилищу ','I tested the settings on a test store and allow a connection to ')+label+'?')) request('check',{provider:name,tested:'1'});
      }).disabled = !row.ready || row.check;
    }
    const line = add(panel,'label',undefined,'d-flex flex-wrap align-items-center gap-2 mb-2');
    line.append(text('Лимит отправки, КиБ/с (0 — без дополнительного лимита)','Upload cap, KiB/s (0 — no additional cap)'));
    const rate = add(line,'input',undefined,'form-control form-control-sm w-auto');
    Object.assign(rate,{type:'number',min:'0',max:'1048576',step:'1',value:String(data.rate)});
    const save = button(panel,text('Сохранить назначения','Save destinations'),()=>{
      if (!rate.value || !rate.checkValidity() || (+rate.value && +rate.value < 16)) {
        alert.textContent = text('Введите 0 или от 16 до 1048576 КиБ/с.','Enter 0 or 16–1048576 KiB/s.');
        return;
      }
      const enabled = choices.filter(c=>c.checked).map(c=>c.value);
      const cancel = choices.some(c=>data.rows[c.value].pending && (!c.checked || data.rows[c.value].profile==='changed'));
      if (!window.confirm(text('Я понимаю, что копии могут содержать персональные данные. Я проверил отправку на тестовом магазине и разрешаю передачу в выбранные хранилища.','I understand that backups may contain personal data. I tested delivery on a test store and authorise transfers to the selected destinations.'))) return;
      if (cancel && !window.confirm(text('Остановить отправку в отключённые или изменённые хранилища? Ожидающие задания для них будут отменены. Сохраните независимую копию.','Cancel pending jobs for removed or changed destinations? Keep an independent backup.'))) return;
      request('save',{providers:enabled.join(','),rate:rate.value,tested:'1',cancel:cancel?'1':'0'});
    });
    save.className = 'btn btn-primary btn-sm';
  }
  async function request(op,options={}) {
    if (busy) return;
    busy = true;
    panel.inert = true;
    alert.className = 'small mb-2';
    alert.textContent = text('Загрузка…','Loading…');
    try {
      const result = await api('destinations',{op,...options});
      show(result);
      alert.textContent = op==='status' ? '' : ['save','policy'].includes(op) ? text('Сохранено','Saved') : text('Задание в очереди','Task queued');
    } catch {
      alert.className = 'text-danger mb-2';
      alert.textContent = text('Проверьте права, настройки и занятость обработчика.','Check permissions, configuration and worker status.');
    } finally {
      panel.inert = false;
      busy = false;
    }
  }
  request('status');
},{once:true});
