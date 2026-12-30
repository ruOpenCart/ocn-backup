document.addEventListener('bk-ready', ({detail:{api,ru,refresh}}) => {
  const container = document.getElementById('bk-rules');
  if (!container) return;
  const tr = (r,e) => ru ? r : e;
  const el = (tag,text='',cls='') => {
    const n = document.createElement(tag);
    n.textContent = text;
    n.className = cls;
    return n;
  };
  const date = stamp => stamp ? new Date(stamp * 1000).toISOString().slice(0,16).replace('T',' ') + ' UTC' : tr('не назначено','not scheduled');
  const panel = el('details','','card p-3 mt-3');
  const body = el('div','','mt-3');
  const msg = el('div','','my-2');
  msg.setAttribute('role','status');
  panel.append(el('summary',tr('Дополнительные задания и перенос настроек','Extra jobs and settings transfer'),'fw-semibold'),body,msg);
  container.append(panel);
  let state, busy = false;
  const jobs = el('div');
  const call = async fn => {
    if (busy) return;
    busy = true;
    body.inert = true;
    msg.textContent = tr('Проверяем…','Checking…');
    try {
      await fn();
    } catch (err) {
      msg.textContent = tr('Операция отклонена. Проверьте параметры и доступ. При изменении настроек обновите страницу.',
        'Request rejected. Check your settings and permissions. Reload if settings have changed.');
    } finally {
      busy = false;
      body.inert = false;
    }
  };
  const button = (label,fn,css='outline-primary') => {
    const b = el('button',label,'btn btn-sm btn-'+css);
    b.type = 'button';
    b.addEventListener('click',fn);
    return b;
  };
  const check = (label,checked) => {
    const box = el('label','','d-flex align-items-start gap-2 my-2');
    const field = el('input','','form-check-input flex-shrink-0');
    field.type = 'checkbox';
    field.checked = checked;
    box.append(field,el('span',label));
    return {box,field};
  };
  const select = (title,items,value) => {
    const field = el('select','','form-select form-select-sm');
    field.setAttribute('aria-label', title);
    Object.entries(items).forEach(([key,text])=>field.add(new Option(text,key)));
    field.value = String(value);
    return field;
  };
  const periods = {day:tr('Ежедневно','Daily'),week:tr('Еженедельно','Weekly'),month:tr('Ежемесячно','Monthly')};
  const profiles = {database:tr('База','Database'),full:tr('Весь магазин','Full store')};
  const days = ru ? ['Пн','Вт','Ср','Чт','Пт','Сб','Вс'] : ['Mon','Tue','Wed','Thu','Fri','Sat','Sun'];
  const list = [];
  const changed = () => { consent.field.checked = false; msg.textContent = ''; };
  const consent = check(tr('Я проверил процедуру на тестовом магазине, сохранил независимую копию и понимаю, что ротация может удалить старые точки.',
    'I tested the process on a test store, kept an independent backup and understand retention may delete older points.'), false);
  function add(rule,next) {
    if (list.length >= 12) {
      msg.textContent = tr('Максимум 12 дополнительных заданий.','Up to 12 extra jobs.');
      return;
    }
    const row = el('div','','border-bottom py-2');
    const fields = el('div','','d-flex flex-wrap gap-2 align-items-center');
    const active = check(tr('Вкл.','On'),rule.enabled);
    const profile = select(tr('Профиль','Profile'),profiles,rule.profile);
    const period = select(tr('Период','Period'),periods,rule.period);
    const day = select(tr('День','Day'),{},1);
    const time = el('input','','form-control form-control-sm');
    time.type = 'time';
    time.value = rule.time;
    time.setAttribute('aria-label', tr('Время в UTC','Time in UTC'));
    const scheduled = el('small',tr('Следующий запуск — ','Next run — ')+date(next),'text-body-secondary');
    const changeDays = n => {
      day.replaceChildren();
      day.hidden = period.value === 'day';
      const count = {day:1,week:7,month:31}[period.value];
      for (let i=1; i<=count; i++) day.add(new Option(period.value==='week' ? days[i-1] : String(i),String(i)));
      day.value = String(n);
    };
    changeDays(rule.day);
    period.onchange = () => changeDays(1);
    row.oninput = () => {scheduled.textContent = tr('Расчёт после сохранения','Calculated on save'); changed();};
    for (const field of [profile,period,day,time]) field.style.width='auto';
    const record = () => ({enabled:active.field.checked,profile:profile.value,period:period.value,day:Number(day.value),time:time.value});
    list.push(record);
    fields.append(active.box,profile,period,day,time,el('small','UTC'),button(tr('Убрать','Remove'),()=>{
      list.splice(list.indexOf(record),1);
      row.remove();
      changed();
    },'outline-danger'));
    row.append(fields,scheduled);
    jobs.append(row);
  }
  function draw(result) {
    state = result;
    list.length = 0;
    jobs.replaceChildren();
    state.settings.rules.forEach((row,i) => add(row,state.next[i]));
    consent.field.checked = false;
    const report = check(tr('Сводка каждые 7 дней по настроенным каналам email и Telegram.',
      'Send a summary every 7 days via configured email and Telegram channels.'),state.report);
    report.field.onchange = changed;
    const note = el('p',tr('Дополнительные задания работают при включённом основном расписании. Общее хранение для каждого профиля. В коротком месяце используем последний день. При совпадении времени задания выполняются по очереди.',
      'Extra jobs require an enabled primary schedule. Retention is shared per profile. Days outside a month fall on its last day. Simultaneous jobs run in sequence.'));
    const addBtn = button(tr('Добавить задание','Add job'),()=>{
      add({profile:'database',period:'day',day:1,time:'06:00',enabled:true},null);
      changed();
    });
    const save = button(tr('Сохранить задания и отчёты','Save jobs and reports'),()=>{
      if (!confirmChange()) return;
      const payload = JSON.stringify({...state.settings,rules:list.map(read=>read())});
      apply({op:'save',payload,report:report.field.checked?'1':'0'});
    },'primary');
    const exportBtn = button(tr('Скачать настройки JSON','Download settings JSON'),()=>{
      const a = el('a');
      a.href = URL.createObjectURL(new Blob([JSON.stringify(state.settings,null,2)],{type:'application/json'}));
      a.download = 'ocn-backup-schedule.json';
      a.click();
      setTimeout(()=>URL.revokeObjectURL(a.href),1000);
    });
    const file = el('input','','form-control form-control-sm');
    file.type = 'file';
    file.accept = '.json,application/json';
    file.setAttribute('aria-label',tr('Настройки JSON','Settings JSON'));
    const preview = el('div','','mt-2');
    file.onchange = () => { preview.replaceChildren(); changed(); };
    const previewBtn = button(tr('Предпросмотр импорта','Preview import'),()=>call(async()=>{
      preview.replaceChildren();
      changed();
      const doc = file.files[0];
      if (!doc || doc.size>16384) throw new Error();
      const payload = await doc.text();
      const {settings,digest} = await api('rules',{op:'preview',payload});
      const main = settings.main;
      const summary = [profiles[main.profile],main.time+' UTC',tr('Дней','Days')+' '+main.daily,
        tr('Недель','Weeks')+' '+main.weekly,tr('Проба, дней','Trial, days')+' '+main.probe_days, tr('Длина цепочки','Chain length')+' '+(main.chain_span||1)];
      preview.append(el('p',summary.join(' · ')));
      settings.rules.forEach(r=>preview.append(el('p',[r.enabled?tr('Вкл.','On'):tr('Выкл.','Off'),profiles[r.profile],periods[r.period],
        r.period==='week'?days[r.day-1]:r.period==='month'?r.day:'',r.time+' UTC'].filter(Boolean).join(' · '))));
      preview.append(el('p',tr('Импорт заменит основное расписание, хранение, пробы и дополнительные задания. Общий выключатель и отправка отчётов останутся без изменений.',
        'Import replaces the primary schedule, retention, trials and extra jobs. The master switch and report delivery stay unchanged.')),
        button(tr('Применить импорт','Apply import'),()=>{
          if (confirmChange()) apply({op:'import',payload,digest});
        },'warning'));
      msg.textContent = tr('Проверьте состав импорта и подтвердите риски.','Review the import and acknowledge the risks.');
    }));
    const controls = el('div','','d-flex gap-2 flex-wrap my-3');
    controls.append(save,exportBtn);
    body.replaceChildren(note,jobs,addBtn,report.box,
      el('small',tr('Для отчётов добавьте report в OCN_NOTIFY_EVENTS и настройте обработчик уведомлений. ',
        'For delivery enable report in OCN_NOTIFY_EVENTS and configure the notification worker. ')+
        (state.report ? tr('Начало периода — ','Period starts — ')+date(state.report_at)+tr('. Каналов в последней очереди — ','. Channels queued last time — ')+state.report_count : '')),
      consent.box,controls,el('h4',tr('Перенос расписания','Schedule transfer')),
      el('p',tr('Экспортируются только сохранённые настройки расписания, без ключей, путей и внешних получателей.',
        'Only saved schedule settings are exported. Keys, paths and external recipients are excluded.')),file,previewBtn,preview);
    msg.textContent = '';
  }
  function confirmChange() {
    if (consent.field.checked) return true;
    consent.field.focus();
    msg.textContent = tr('Подтвердите проверку и понимание рисков.','Confirm testing and acknowledge the risks.');
    return false;
  }
  function apply(fields) {
    call(async()=>{
      const data = await api('rules',{...fields,tested:'1',ocn_risk_ack:'1',revision:state.revision});
      draw(data);
      await refresh();
      msg.textContent = tr('Настройки сохранены.','Settings saved.');
    });
  }
  panel.ontoggle = () => {
    if (panel.open && !state) call(async()=>draw(await api('rules',{op:'read'})));
  };
});
