(() => {
  'use strict';
  document.addEventListener('bk-ready', ({detail:{ru,t,api,refresh,size,error}}) => {
    const el = id => document.getElementById('bk-'+id);
    const tr = (a,b) => ru ? a : b;
    const make = (tag,text,css='') => {
      const n=document.createElement(tag);
      if (text!=null) n.textContent=text;
      if (css) n.className=css;
      return n;
    };
    const utc = stamp => stamp ? new Date(typeof stamp==='number'?stamp*1000:stamp).toISOString().slice(0,16).replace('T',' ')+' UTC' : '—';
    const button=(text,click,css='outline-primary')=>{
      const btn=make('button',text,'btn btn-sm btn-'+css);
      btn.type='button';
      btn.onclick=click;
      return btn;
    };
    const emergency=el('emergency');
    if (emergency) {
      emergency.append(make('summary',tr('Спасательный комплект и пробный запуск','Rescue kit and startup test')));
      const intro=tr('Подготовьте чистый ZIP установленной версии и пустой каталог 0700 за пределами сайта. Задайте OCN_WEBROOT, OCN_RESCUE_DIR и OCN_RESCUE_ZIP. Выполняйте команды из каталога модуля на Linux. Храните снимки, ключи и независимые контрольные суммы отдельно.',
        'Use a clean ZIP of the installed version and an empty 0700 directory outside the website. Set OCN_WEBROOT, OCN_RESCUE_DIR and OCN_RESCUE_ZIP. Run these commands from the module directory on Linux. Store backups, keys and trusted checksums separately.');
      emergency.append(make('p',intro),make('code','php system/backup.php transfer pack SHA256_ZIP --tested'),
        make('p',tr('Сверьте комплект из доверенной установки. Вместо SHA256_MANIFEST укажите сохранённую сумму манифеста.', 'Check the kit from a trusted installation. Replace SHA256_MANIFEST with the saved manifest digest.')),
        make('code','php system/backup.php transfer check-kit SHA256_MANIFEST'),
        make('p',tr('Для проверки витрины скачайте задание клона в мастере. Используйте отдельный стенд без сети, с чистым эталоном и пустой тестовой базой. Команда удаляет тестовые цели. Сначала проверьте пути и сохраните независимую копию.',
          'Download a clone job from the wizard. Use an offline host, a clean reference installation and an empty test database. The test removes its targets. Verify the paths and keep an independent backup first.')),
        make('code','php system/backup.php transfer drill --tested < clone.json'),
        make('p',tr('Для cron на изолированном стенде укажите интервал OCN_DRILL_HOURS от 1 до 720 часов. По умолчанию 168. Обновляйте задание после смены точки.',
          'On the isolated cron host, set OCN_DRILL_HOURS from 1 to 720 hours. Default 168. Replace the job when the backup changes.')),
        make('code','php system/backup.php transfer scheduled-drill --tested < clone.json'),
        make('p',tr('Для сводки передайте отчёт CLI по доверенному каналу в закрытый каталог monitor внутри хранилища. Используйте отдельное имя для каждого магазина. Через сутки отчёт устареет.',
          'For the store overview, send each CLI report through a trusted channel to the private monitor directory in the vault. Use one filename per store. Reports expire after 24 hours.')),
        make('code','php system/backup.php monitor DATABASE PREFIX > shop-1.json'));
    }
    function chart(title,stats,field,format) {
      const card=make('section');
      card.append(make('h3',title));
      const measured=stats.filter(row=>Number.isFinite(row[field]));
      if (!measured.length) {
        card.append(make('span',tr('Пока нет замеров','No measurements yet'),'bk-subtle'));
        return card;
      }
      const peak=Math.max(1,...measured.map(row=>row[field]));
      const graph=make('div',null,'bk-bars');
      for (const row of stats) {
        const col=make('span');
        const value=Number.isFinite(row[field])?format(row[field]):'—';
        col.title=utc(row.at)+' · '+value;
        col.setAttribute('aria-label',col.title);
        col.setAttribute('role','img');
        col.tabIndex=0;
        col.style.height=Number.isFinite(row[field])?Math.max(3,row[field]*100/peak)+'%':'0';
        graph.append(col);
      }
      card.append(graph,make('strong',format(measured.at(-1)[field])),make('small',utc(measured.at(-1).at)));
      return card;
    }
    document.addEventListener('bk-summary',({detail:s})=>{
      const host=el('summary'), c=s.copies, sched=s.schedule||{}, usage=s.usage;
      const now=s.server_now;
      const age=point=>now-Math.floor(Date.parse(point?.completed)/1000);
      const elapsed=seconds=>{
        if (!Number.isFinite(seconds)||seconds<0) return tr('Проверьте дату','Check date');
        const min=Math.floor(seconds/60), h=Math.floor(min/60), d=Math.floor(h/24);
        if (d) return d+tr(' дн. ','d ')+h%24+tr(' ч','h');
        if (h) return h+tr(' ч ','h ')+min%60+tr(' мин','m');
        return (min||'< 1')+tr(' мин',' min');
      };
      const points=new Map(c.map(p=>[p.id,p]));
      const complete=point=>point.profile==='full' && point.consistency==='frozen' && point.structure && point.data && point.files>0;
      const latest=c[0], full=c.find(complete);
      const attempts=[sched.probe,...Object.values(sched.probes||{})].filter(Boolean);
      const passed=[...attempts,...Object.values(sched.last_passed||{}),s.last_restore]
        .filter(p=>p?.state==='passed' && p.at>0).sort((a,b)=>b.at-a.at);
      const success=passed[0];
      const matches=p=>p && p.at<=now && p.sha256 && points.get(p.id)?.sha256===p.sha256;
      const fullTrial=full && passed.find(p=>p.id===full.id && matches(p));
      const steps=el('path'), health=s.health||{};
      const step=(title,detail,ok,go)=>{
        const card=make('div',null,'bk-step');
        card.append(make('span',ok?'✓':String(steps.childElementCount+1),ok?'is-ok':''),
          make('strong',title),make('small',detail),button([tr('Диагностика','Diagnostics'),tr('Настроить','Configure'),tr('Создать копию','Create backup'),tr('К списку копий','View backups')][steps.childElementCount],go));
        steps.append(card);
      };
      steps.replaceChildren();
      const tab=k=>el('tab-'+k)?.click();
      const problems=[];
      if(!health.writable)problems.push(tr('Проверьте права на запись','Check write permissions'));
      if(!health.space)problems.push(tr('Освободите место','Free disk space'));
      if(!health.guard)problems.push(tr('Подключите guard.php','Enable guard.php'));
      if(health.config===false)problems.push(tr('Проверьте лимиты сервера','Check server limits'));
      const optional=['curl','sodium','zip'].filter(k=>!health[k]);
      const stale=s.job?.background && !['done','failed'].includes(s.job.state) && now-Date.parse(s.job.heartbeat)/1000>300;
      step(tr('Хранилище','Storage'),problems.join(' · ')||tr('Локальное хранилище доступно','Local storage available'),!problems.length,()=>{
        el('wizard').open=true;el('w-refresh').click();el('wizard').scrollIntoView({block:'center'});
      });
      step(tr('Расписание','Schedule'),sched.enabled?sched.time+' UTC':tr('Настройте время и срок хранения','Set time and retention'),!!sched.enabled,()=>tab('schedule'));
      step(tr('Весь магазин','Full store'),full?utc(full.completed):tr('Создайте полную копию','Create a full backup'),!!full,()=>{
        tab('create');document.querySelector('#ocn-backup [data-profile="full"]')?.click();
      });
      step(tr('Репетиция','Trial restore'),fullTrial?utc(fullTrial.at):tr('Восстановите в пустую базу и каталог','Restore to an empty database and folder'),!!fullTrial,()=>tab('copies'));
      el('policy').textContent=[tr('Защита новых копий, дней','New backup protection, days')+' · '+(health.hold_days??'—'),
        tr('Пауза обработчика, мс','Worker pause, ms')+' · '+(health.pause_ms??'—'),
        optional.length?tr('Дополнительные расширения PHP','Optional PHP extensions')+' · '+optional.join(', '):'',
        stale?tr('Нет прогресса более 5 минут. Проверьте worker.','No progress for 5 minutes. Check worker.'):''].filter(Boolean).join('   /   ');
      const links=el('storage-links');links.replaceChildren();
      if(el('tab-services'))links.append(button(tr('Настроить внешние хранилища','Configure remote storage'),()=>tab('services')));
      if(!s.schedule)steps.children[1].lastChild.hidden=true;
      const timeline=el('timeline'),events=el('events');
      timeline.querySelector('summary').textContent=tr('Хронология магазина','Store timeline');
      const filter=el('event-filter');
      if(!filter.options.length)for(const label of [tr('Все события','All events'),tr('Точки восстановления','Restore points'),tr('Журнал','Activity log')])filter.add(new Option(label));
      filter.onchange=()=>{
        const rows=[];
        if(filter.selectedIndex!==2)c.forEach((p,i)=>rows.push({time:p.completed,title:t[p.profile]+' · '+p.id.slice(0,8)+(p.parent?' ← '+p.parent.slice(0,8):''),i}));
        if(filter.selectedIndex!==1)(s.log||[]).forEach(e=>rows.push({time:e.time,title:(t[e.action]||e.action)+' · '+(t[e.result]||e.result)}));
        events.replaceChildren();
        if(!rows.length)events.append(make('p',t.empty));
        for(const r of rows.sort((a,b)=>Date.parse(b.time)-Date.parse(a.time)).slice(0,100)){
          const line=make('div',null,'bk-event');
          if(r.i!=null)line.classList.add('bk-point');
          line.append(make('time',utc(r.time)),make('span',r.title));
          if(r.i!=null&&c[r.i+1]&&el('comparison'))line.append(button(tr('Сравнить с предыдущей','Compare with previous'),()=>{
            tab('copies');el('comparison').open=true;
            el('cmp-a').value=c[r.i+1].id;el('cmp-b').value=c[r.i].id;
            el('cmp-b').dispatchEvent(new Event('change'));el('compare').click();
            el('comparison').scrollIntoView({block:'center'});
          }));
          events.append(line);
        }
      };
      filter.onchange();
      const cron=sched.cron_state || (sched.enabled?'waiting':'off');
      const risks=new Map();
      const risk=(id,message)=>risks.set(id,message);
      if(s.audit){
        const stamp=utc(s.audit.at), summary=Object.entries(s.audit.status).map(([k,v])=>k+' · '+v).join(' / ');
        el('policy').append(make('small',stamp+' · '+summary));
        if(s.audit.failed)risk('remote-audit',tr('Проверьте внешние копии','Check remote backups')+' · '+stamp+' · '+summary);
      }
      if (!latest) risk('empty',tr('Копий нет. Создайте полную копию магазина.','No backups. Create a full store backup.'));
      else if (!full) risk('partial',tr('Нет полного снимка с базой и файлами. Выберите «Весь магазин».','No complete backup of the database and files. Select Full store.'));
      if (latest && (!Number.isFinite(age(latest)) || age(latest)<0 || success?.at>now))
        risk('clock',tr('Проверьте время на сервере и даты снимков.','Check server time and backup dates.'));
      if (full) {
        if (age(full)>=86400) risk('stale',tr('Полной копии уже сутки или больше. Создайте новую.','The full backup is at least 24 hours old. Create a new one.'));
        if (!fullTrial) risk('untested',tr('Последняя полная копия ещё не прошла пробное восстановление.','The latest full backup has no confirmed trial restore.'));
        const seen=new Set();
        for (let p=full;p.parent;p=points.get(p.parent)) {
          if (seen.has(p.id)||!points.has(p.parent)) {
            risk('chain',tr('Цепочка неполна. Проверьте исходные копии.','Incomplete chain. Check the base backups.'));
            break;
          }
          seen.add(p.id);
        }
      }
      if (success && !matches(success)) risk('missing',tr('Проверенный снимок недоступен или его контрольная сумма изменилась.','The tested backup is unavailable or its digest changed.'));
      for (const p of attempts) {
        if (p.state==='failed') risk('failed-'+p.profile,(t[p.profile]||t.rh_trial)+' · '+utc(p.at)+' · '+(t['probe_error_'+p.reason]||t.alert_probe));
        if (p.state==='running') risk('running',tr('Репетиция ещё не завершена.','Rehearsal is still running.'));
      }
      if (s.job?.state==='failed') risk('job',t.alert_failed);
      if (cron==='late') risk('late',tr('Планировщик опаздывает. Проверьте системный cron.','Scheduler overdue. Check system cron.'));
      for (const a of sched.alerts||[]) {
        if (a.code==='probe' && attempts.some(p=>p.state==='failed')) continue;
        if (!risks.has(a.code)) risk(a.code,t['alert_'+a.code]||tr('Проверьте уведомления расписания.','Review schedule alerts.'));
      }
      if (!usage || usage.free<16777216) risk('disk',tr('Проверьте доступ и свободное место в хранилище.','Check storage access and free space.'));
      else if (usage.days!=null && usage.days<=7) risk('space',tr('По прогнозу диск заполнится в течение недели.','The disk may fill up within a week.'));
      const center=make('div',null,'bk-readiness');
      center.id='bk-readiness';
      const flag=risks.size?'bad':'pass';
      center.dataset.state=flag;
      const hero=make('section',null,'bk-hero');
      const title=make('div');
      title.append(make('h2',tr('Центр готовности','Recovery readiness')),
        make('p',(risks.size?tr('Требуется проверка','Needs attention'):tr('Полная копия прошла восстановление','Full backup passed trial restore'))+' · '+utc(now)));
      const shortcuts=make('div',null,'bk-shortcuts');
      shortcuts.append(button(tr('Обновить','Refresh'),async event=>{
        const btn=event.currentTarget;
        btn.disabled=true;
        try { await refresh(); } catch(e) { error(e.message); } finally { btn.disabled=false; }
      }));
      for(const key of ['create','copies','schedule','log']) {
        if (!el('tab-'+key) || (key==='schedule' && !s.schedule)) continue;
        shortcuts.append(button(t['tab_'+key],()=>el('tab-'+key).click(),key==='create'?'primary':'outline-secondary'));
      }
      hero.append(make('i',null,'bk-signal '+flag+' fa-solid fa-'+(flag==='pass'?'shield-halved':'triangle-exclamation')),title,shortcuts);
      const cards=make('div',null,'bk-metrics');
      const card=(label,value,...lines)=>{
        const box=make('section');
        box.append(make('h3',label),make('strong',value));
        for (const line of lines) if (line) box.append(make('small',line));
        cards.append(box);
      };
      const describe=p=>p && (t[p.profile]||p.profile)+' · '+p.id.slice(0,8);
      card(tr('Возраст последней копии','Latest backup age'),latest?elapsed(age(latest)):'—',describe(latest),utc(latest?.completed));
      card(tr('Возраст полной копии','Full backup age'),full?elapsed(age(full)):'—',
        full && (fullTrial?tr('Восстановлена','Restored'):tr('Нет подтверждения','Unconfirmed'))+' · '+full.id.slice(0,8),utc(full?.completed));
      const test=points.get(success?.id);
      const duration=success?.duration_ms;
      card(tr('Последняя успешная репетиция','Last successful trial'),success?elapsed(now-success.at):'—',
        success && (t[success.profile||test?.profile]||t.rh_trial)+' · '+success.id.slice(0,8)+' · '+utc(success.at),
        success && [success.tables && success.tables+tr(' табл.',' tables'),success.files && success.files+tr(' файл.',' files'),
          Number.isFinite(duration) && (duration/1000).toLocaleString(ru?'ru-RU':'en-GB',{maximumFractionDigits:2})+' '+t.probe_sec].filter(Boolean).join(' · '),
        success && (t['probe_site_'+success.storefront]||tr('Запуск витрины не подтверждён','Storefront startup unconfirmed')));
      center.append(hero,cards);
      if (risks.size) {
        const panel=make('section',null,'bk-risk');
        const list=make('ul');
        for (const [code,message] of risks) {
          const line=make('li',message);
          line.dataset.risk=code;
          list.append(line);
        }
        panel.append(make('h3',tr('Причины риска','Risk factors')+' · '+risks.size),list);
        center.append(panel);
      }
      const grid=make('div',null,'bk-metrics');
      function metric(icon,heading,value,sub,extra) {
        const card=make('section');
        const label=make('h3',heading);
        label.prepend(make('i',null,'fa-solid fa-'+icon));
        card.append(label,make('strong',value),make('small',sub));
        if (extra) card.append(extra);
        grid.append(card);
      }
      metric('box-archive',tr('Локальные копии','Local backups'),String(c.length),usage?size(usage.bytes):'—');
      const bar=make('progress');
      bar.max=usage?.total||1;
      bar.value=usage?usage.total-usage.free:0;
      bar.setAttribute('aria-label',tr('Занято места','Disk usage'));
      metric('hard-drive',tr('Свободно на диске','Free disk space'),usage?size(usage.free):'—',usage?tr('Всего ','Total ')+size(usage.total):'—',bar);
      metric('calendar-days',tr('Следующий запуск','Next run'),sched.enabled?utc(sched.nearest||sched.next):'—',full?tr('Последняя полная · ','Latest full · ')+utc(full.completed):'—');
      metric('stopwatch',tr('Планировщик','Scheduler'),t['cron_'+cron]||'—',cron==='late'?tr('Проверьте системный cron. Остановленный процесс не отправит уведомление.','Check system cron. A stopped process cannot send alerts.'):utc(sched.heartbeat));
      const low=usage && (usage.free<16777216 || usage.days!==null && usage.days<=7);
      const forecast=!usage ? tr('Нет данных','Unavailable') : usage.free===0 ? tr('Диск заполнен','Disk full')
        : usage.rate===null ? t.space_wait : usage.days===null ? t.space_flat : '≈ '+usage.days.toLocaleString()+' '+t.space_days;
      const advice=low ? tr('Увеличьте место или перенесите копии. Сохраните защищённые точки, их базы и последнюю проверенную копию.',
        'Expand storage or move backups. Keep protected points, their bases and the last verified backup.')
        : tr('Оценка по росту объёма локальных копий за период до 30 дней. Ротация не меняется.',
          'Based on local backup growth over up to 30 days. Retention is unchanged.');
      metric('hourglass-half',tr('До заполнения диска','Time to disk full'),forecast,advice);
      if(low) grid.lastChild.classList.add('text-danger');
      const independent=c.filter(point=>complete(point) && !point.parent);
      metric('shield-halved',tr('Независимые полные копии','Standalone full backups'),String(independent.length),
        independent.length?utc(independent[0].completed):tr('Создайте полную копию без привязки','Create a full backup without a base'));
      metric('link',tr('Зависимые копии','Dependent backups'),String(c.filter(point=>point.parent).length),
        tr('Проверяйте цепочку перед восстановлением','Check the chain before restoring'));
      host.replaceChildren(center,grid);
      const fleet=make('section');
      const names={passed:tr('Запуск проверен','Startup passed'),failed:tr('Ошибка','Failed'),
        running:tr('Запуск начат','Startup started'),unknown:tr('Запуск не проверен','Startup unverified'),
        stale:tr('Отчёт устарел','Stale report'),invalid:tr('Ошибка отчёта','Invalid report')};
      if (s.fleet?.length) {
        fleet.append(make('h2',tr('Магазины · локальные отчёты','Stores · local reports')));
        const cards=make('div',null,'bk-metrics');
        for(const entry of s.fleet){
          const card=make('section');
          card.append(make('h3',entry.name),make('strong',names[entry.state]||names.invalid,entry.state==='passed'?'text-success':['failed','invalid'].includes(entry.state)?'text-danger':''),
            make('small',tr('Отчёт · ','Reported · ')+utc(entry.at)),
            make('small',tr('Полная копия · ','Full backup · ')+utc(entry.backup)),
            make('small',tr('Проверка запуска · ','Startup test · ')+utc(entry.tested)),
            make('small',tr('Свободно · ','Free · ')+(entry.free==null?'—':size(entry.free))));
          cards.append(card);
        }
        fleet.append(cards);
        host.append(fleet);
      }
      const charts=el('charts'), stats=(sched.stats||[]).slice(-14);
      const seconds=n=>new Intl.NumberFormat(ru?'ru-RU':'en-GB',{maximumFractionDigits:2}).format(n/1000)+tr(' с',' s');
      const plots=make('div',null,'bk-metrics');
      plots.append(chart(tr('Размер копии','Backup size'),stats,'bytes',size),chart(tr('Создание','Capture'),stats,'backup_ms',seconds),chart(tr('Восстановление','Restore'),stats,'restore_ms',seconds));
      charts.replaceChildren(make('h2',tr('Автоматические копии','Scheduled backups')),plots);
      if (stats.length) {
        const details=make('details');
        details.append(make('summary',tr('Все замеры','All measurements')));
        for (const row of [...stats].reverse()) details.append(make('p',[utc(row.at),t[row.profile],Number.isFinite(row.bytes)?size(row.bytes):'—',...['backup_ms','restore_ms'].map(key=>Number.isFinite(row[key])?seconds(row[key]):'—'),t[row.state]||row.state].join(' · ')));
        charts.append(details);
      }
      if (!el('trash')) return;
      const trash=s.trash||[];
      el('bin-count').textContent=' · '+trash.length+' · '+size(trash.reduce((a,b)=>a+b.bytes,0));
      const items=el('bin-items');
      items.replaceChildren(make('p',tr('Возврат снова делает копию доступной. Корзина занимает место до окончательного удаления. Ротация удаляет старые автоматические точки без корзины.','Returning a backup makes it available again. Trash uses disk space until purged. Scheduled rotation bypasses trash.')));
      for(const item of trash) {
        const row=make('div',null,'bk-trash-row');
        row.append(make('span',t[item.profile]+' · '+utc(item.completed)+' · '+size(item.bytes)+' · '+item.id.slice(0,8)));
        for (const action of ['undo','purge']) row.append(button(t[action],async()=>{
          if(action==='purge' && !confirm(t.confirm_delete+'\n'+item.id))return;
          try {
            await api(action,{id:item.id,digest:item.sha256,tested:'1'});
            await refresh();
          } catch(e){error(e.message);}
        },action==='purge'?'outline-danger':'outline-primary'));
        items.append(row);
      }
    });
  });
})();
