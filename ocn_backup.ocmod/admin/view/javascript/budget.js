document.addEventListener('bk-ready', ({detail:{api,ru,size}}) => {
  const host = document.querySelector('#bk-schedule[data-edit="1"] .bk-schedule-body');
  if (!host) return;
  const tr = (r,e) => ru ? r : e;
  const el = (tag,id,text='',cls='') => {
    const node = document.createElement(tag);
    if (id) node.id = 'bk-budget' + (id === 'panel' ? '' : '-' + id);
    node.textContent = text;
    node.className = cls;
    return node;
  };
  const panel = el('details','panel','','card p-3 mt-3');
  const body = el('div','','','mt-2');
  const result = el('div','result','','my-2 text-break');
  result.setAttribute('role','status');
  const profile = el('select','profile','','form-select my-2');
  profile.add(new Option(tr('База','Database'),'database'));
  profile.add(new Option(tr('Весь магазин','Full store'),'full'));
  const limit = el('input','limit','','form-control my-2');
  Object.assign(limit,{type:'number',min:'0',max:'999999999',step:'1',required:true});
  const preview = el('button','preview',tr('Показать кандидатов на удаление','Preview deletion candidates'),'btn btn-outline-primary');
  const save = el('button','save',tr('Сохранить лимит','Save limit'),'btn btn-primary');
  preview.type = save.type = 'button';
  const confirm = el('div');
  const tested = el('input','tested','','form-check-input flex-shrink-0');
  tested.type = 'checkbox';
  const risk = el('label','','','d-flex gap-2 my-2');
  risk.append(tested,el('span','',tr(
    'Я понимаю, что ротация может безвозвратно удалить автоматические копии даже за сохранённые календарные даты. Я проверил это на тестовом магазине и сделал независимую копию базы и файлов.',
    'I understand rotation may permanently delete automatic backups even for retained calendar dates. I tested this on a test store and made an independent backup of the database and files.')));
  confirm.append(risk,save);
  const label = (field,text) => {
    const node = el('label','',text);
    node.htmlFor = field.id;
    return node;
  };
  const server = el('p');
  body.append(el('p','',tr(
    'Считаем все активные копии. Удалять можно только автоматические копии выбранного профиля. Ноль отключает лимит, календарная ротация продолжится.',
    'All active backups count. Only automatic backups of the selected profile can be deleted. Zero disables the limit. Calendar rotation continues.')),
    label(profile,tr('Профиль ротации','Rotation profile')),profile,
    label(limit,tr('Лимит, МиБ','Limit, MiB')),limit,server,preview,result,confirm);
  panel.append(el('summary','',tr('Лимит хранилища и ротация','Storage limit and rotation'),'fw-semibold'),body);
  host.append(panel);
  let state,token,busy=false;
  const clear = () => {
    token = '';
    tested.checked = false;
    confirm.hidden = save.disabled = true;
    result.replaceChildren();
  };
  const select = () => {
    clear();
    limit.value = (state.limits[profile.value] || 0) / 1048576;
    limit.disabled = !!state.override;
    server.textContent = state.override ? tr('Действует серверный лимит ','Server limit in effect ') + size(state.override) : '';
  };
  async function run(mode) {
    if (busy || (mode === 'save' && (!token || !tested.checked))) return;
    if (mode !== 'read' && !limit.reportValidity()) return;
    const fields = {mode,profile:profile.value,limit_mib:limit.value};
    if (mode === 'save') Object.assign(fields,{token,tested:'1',ocn_risk_ack:'1'});
    busy = body.inert = true;
    clear();
    result.textContent = tr('Проверяем…','Checking…');
    try {
      const response = await api('budget',fields);
      if (mode === 'read') {
        state = response;
        select();
      } else if (response.saved) {
        state.limits[profile.value] = response.limit;
        result.textContent = tr('Лимит сохранён. Копии не удалены.','Limit saved. No backups deleted.');
      } else {
        result.textContent = tr('Сейчас ','Current ') + size(response.total) + tr(', после ротации ', ', after rotation ') + size(response.bytes);
        if (!response.met) result.append(el('p','',tr('Лимит недостижим. Сработает только календарная ротация.','Limit unreachable. Only calendar rotation applies.'),'text-warning'));
        result.append(el('p','',tr('Кандидатов на удаление — ','Deletion candidates — ') + response.removed.length));
        const list = el('ol');
        response.candidates.forEach(({id,at,bytes}) => {
          const date = new Date(at * 1000).toISOString().slice(0,16).replace('T',' ');
          list.append(el('li','',date + ' UTC · ' + size(bytes) + ' · ' + id));
        });
        result.append(list,el('p','',tr(
          'Расчёт по текущим копиям. После следующего задания список будет рассчитан заново. Сохранение ничего не удаляет.',
          'Based on current backups. The next job will recalculate the list. Saving deletes nothing.')));
        token = response.token;
        confirm.hidden = !!state.override;
      }
    } catch {
      result.textContent = tr('Не удалось проверить план. Обновите страницу и повторите предпросмотр.',
        'Could not verify the plan. Reload and preview again.');
    } finally {
      busy = body.inert = false;
      preview.disabled = !state;
    }
  }
  profile.onchange = () => { if (state) select(); };
  limit.oninput = clear;
  tested.onchange = () => { save.disabled = !tested.checked; };
  preview.onclick = () => run('preview');
  save.onclick = () => run('save');
  panel.ontoggle = () => { if (panel.open) run('read'); };
  clear();
});
