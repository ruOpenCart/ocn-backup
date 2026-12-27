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
        make('code','php system/backup.php transfer drill --tested < clone.json'));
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
      const latest=c[0], full=c.find(item=>item.profile==='full' && item.consistency==='frozen');
      const verified=[sched.probe,...Object.values(sched.probes||{}),s.last_restore].filter(p=>p?.state==='passed' && c.some(item=>item.id===p.id && (!p.sha256 || p.sha256===item.sha256))).sort((a,b)=>b.at-a.at)[0];
      const tested=c.find(item=>item.id===verified?.id);
      const cron=sched.cron_state || (sched.enabled?'waiting':'off');
      const issues=sched.alerts?.length || sched.probe?.state==='failed' || s.job?.state==='failed' || cron==='late' || !usage || usage.free<16777216;
      const hero=make('section',null,'bk-hero');
      const flag=issues?'bad':!full?'warn':verified && tested===full?'pass':'warn';
      const headline=issues?tr('Требуется проверка','Needs attention'):!latest?tr('Создайте первую копию','Create your first backup'):
        !full?tr('Нет полной копии магазина','No full store backup'):tested===full?tr('Полная копия прошла восстановление','Full backup passed trial restore'):tr('Проверьте восстановление полной копии','Test the full backup');
      const title=make('div');
      title.append(make('h2',headline),make('p',issues?tr('Проверьте журнал, место на диске и расписание.','Check the log, disk space and schedule.'):
        tr('Пробный импорт не подтверждает запуск витрины. Проверяйте её на отдельном стенде.','A trial import does not confirm storefront startup. Test it on an isolated host.')));
      const shortcuts=make('div',null,'bk-shortcuts');
      for(const key of ['create','copies','schedule','log']) {
        if (key==='schedule' && !s.schedule) continue;
        shortcuts.append(button(t['tab_'+key],()=>el('tab-'+key).click(),key==='create'?'primary':'outline-secondary'));
      }
      hero.append(make('i',null,'bk-signal '+flag+' fa-solid fa-'+(flag==='pass'?'shield-halved':flag==='bad'?'triangle-exclamation':'shield')),title,shortcuts);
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
      metric('clock-rotate-left',tr('Последняя копия','Latest backup'),latest?t[latest.profile]:'—',utc(latest?.completed));
      metric('circle-check',tr('Последнее восстановление','Last successful restore'),tested?t[tested.profile]:tr('Нет подтверждения','Unconfirmed'),utc(verified?.at));
      const bar=make('progress');
      bar.max=usage?.total||1;
      bar.value=usage?usage.total-usage.free:0;
      bar.setAttribute('aria-label',tr('Занято места','Disk usage'));
      metric('hard-drive',tr('Свободно на диске','Free disk space'),usage?size(usage.free):'—',usage?tr('Всего ','Total ')+size(usage.total):'—',bar);
      metric('calendar-days',tr('Следующий запуск','Next run'),sched.enabled?utc(sched.nearest||sched.next):'—',full?tr('Последняя полная · ','Latest full · ')+utc(full.completed):'—');
      metric('stopwatch',tr('Планировщик','Scheduler'),t['cron_'+cron]||'—',cron==='late'?tr('Проверьте системный cron. Остановленный процесс не отправит уведомление.','Check system cron. A stopped process cannot send alerts.'):utc(sched.heartbeat));
      host.replaceChildren(hero,grid);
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
