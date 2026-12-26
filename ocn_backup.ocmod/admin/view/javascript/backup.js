(() => {
  'use strict';
  const root = document.getElementById('ocn-backup');
  const el = key => document.getElementById('bk-' + key);
  const t = JSON.parse(root.dataset.labels);
  const api = root.dataset.api.replaceAll('&amp;', '&');
  const units = t.units.split(',');
  const selected = new Set();
  const canSchedule = el('schedule').dataset.edit === '1';
  let scheduleReady = false, scheduleDirty = false;
  let profile = 'database', plan, job, sequence = 0, busy = false, estimating = false, timer;

  function node(tag, text) {
    const element = document.createElement(tag);
    if (text !== undefined) element.textContent = text;
    return element;
  }

  // OpenCart 4.1.0.4 renders nav-notification but common.js binds header-notification.
  // Limit the fallback to this module's visible messages and the server-provided route.
  const inbox = el('inbox'), notice = el('notice');
  if (inbox && notice?.showModal) {
    const menu = document.getElementById('nav-notification');
    for (const row of inbox.querySelectorAll('[data-notice]')) {
      const link = row.querySelector('a');
      const header = Array.from(menu?.querySelectorAll('a[href]') || []).find(a => a.href === link.href);
      let reading = false;
      async function read(event) {
        event.preventDefault();
        event.stopPropagation();
        if (reading) return;
        reading = true;
        if (event.currentTarget === header) menu.querySelector('[data-bs-toggle="dropdown"]')?.click();
        el('notice-title').textContent = link.textContent;
        notice.querySelector('p').textContent = row.querySelector('span').textContent;
        notice.showModal();
        try {
          const response = await fetch(link.href, {credentials:'same-origin', mode:'same-origin'});
          if (!response.ok || !(await response.text()).includes('id="modal-notification"')) throw new Error();
          row.remove();
          if (!inbox.querySelector('[data-notice]')) inbox.hidden = true;
          header?.remove();
          const badge = menu?.querySelector('.badge');
          if (badge && Number(badge.textContent) > 0) {
            if (Number(badge.textContent) === 1) badge.remove();
            else badge.textContent = String(Number(badge.textContent) - 1);
          }
        } catch {
          reading = false;
          notice.querySelector('p').append(' ' + t.notice_pending);
        }
      }
      link.addEventListener('click', read);
      header?.addEventListener('click', read);
    }
  }

  function size(bytes) {
    const index = Math.min(units.length - 1, Math.floor(Math.log(Math.max(1, bytes)) / Math.log(1024)));
    return (bytes / (1024 ** index)).toLocaleString(t.units.startsWith('B') ? 'en' : 'ru', {maximumFractionDigits: 1}) + ' ' + units[index];
  }

  function date(value, zone = false) {
    return new Date(typeof value === 'number' ? value * 1000 : value)
      .toLocaleString(t.units.startsWith('B') ? 'en-GB' : 'ru', zone ? {timeZoneName:'short'} : {});
  }

  function error(message = '') {
    el('error').hidden = !message;
    el('error').textContent = message;
  }

  async function request(action, fields = {}) {
    const body = new FormData();
    body.append('csrf', root.dataset.csrf);
    body.append('action', action);
    for (const [key, value] of Object.entries(fields)) {
      if (Array.isArray(value)) value.forEach(item => body.append(key + '[]', item));
      else body.append(key, value);
    }
    const options = {method: 'POST', body};
    if (action.startsWith('cloud_')) Object.assign(options, {mode: 'same-origin', redirect: 'error', referrerPolicy: 'no-referrer'});
    const response = await fetch(api, options).catch(() => {
      throw new Error(['start', 'step'].includes(action) ? t.lost_response : t.fail);
    });
    const result = await response.json().catch(() => null);
    if (!result && ['start', 'step'].includes(action)) throw new Error(t.lost_response);
    if (!response.ok || !result || result.error && !result.state) throw new Error(result?.error || t.fail);
    return result;
  }

  function active() {
    return job && !['done', 'failed'].includes(job.state);
  }

  function controls() {
    el('start').disabled = busy || estimating || !!active() || !plan?.runnable || root.dataset.create !== '1';
    el('resume').hidden = busy || !active() || job?.updater || root.dataset.create !== '1';
    el('refresh').disabled = busy;
    el('schedule-fields').disabled = busy || !scheduleReady || !canSchedule;
    if (canSchedule) el('acknowledge').disabled = busy || !scheduleReady;
    root.querySelectorAll('[data-action], [data-profile], #bk-tables input, #bk-all, #bk-none, .bk-settings input, .bk-settings select').forEach(button => {
      button.disabled = busy;
    });
    el('analysis').disabled = busy || !el('data').checked;
    el('structure').disabled = el('data').disabled = busy || ['full','update'].includes(profile);
  }

  function fields() {
    const custom = profile === 'custom';
    const groups = custom ? [...el('groups').querySelectorAll('input:checked')].map(input => input.value) : [];
    const images = profile === 'full' || groups.includes('images');
    return {
      profile, groups, selection: custom ? [...selected] : [],
      parent: images ? el('parent').value : '',
      structure: Number(el('structure').checked), data: Number(el('data').checked),
      gzip: Number(el('gzip').checked), analysis: el('data').checked ? el('analysis').value : 'none'
    };
  }

  function visibleTables() {
    const group = el('filter').value;
    const query = el('search').value.toLowerCase();
    return (plan?.tables || []).filter(table => table.name.toLowerCase().includes(query)
      && (group === 'table_group' || group === table.group));
  }

  function tables() {
    const custom = profile === 'custom';
    el('custom').hidden = !custom;
    const fragment = document.createDocumentFragment();
    for (const table of visibleTables()) {
      const row = node('label');
      if (custom) {
        const check = node('input');
        check.type = 'checkbox';
        check.checked = selected.has(table.name);
        check.disabled = busy;
        check.onchange = () => {
          if (check.checked) selected.add(table.name);
          else selected.delete(table.name);
          preview(true);
        };
        row.append(check);
      }
      row.append(node('span', table.name), node('small', table.engine + ' · ' + size(table.bytes)));
      fragment.append(row);
    }
    el('tables').replaceChildren(fragment);
  }

  async function preview(keepRows = false) {
    const current = ++sequence;
    const options = fields();
    el('groups').hidden = profile !== 'custom';
    el('delta').hidden = profile !== 'full' && !options.groups.includes('images');
    el('data-warning').hidden = !!options.structure;
    el('breakdown').hidden = true;
    estimating = true;
    el('related').hidden = true;
    controls();
    el('info').textContent = t.loading;
    if (!keepRows) el('tables').replaceChildren();
    try {
      const result = await request('preview', options);
      if (current !== sequence) return;
      plan = result;
      const count = plan.tables.filter(row => row.selected).length;
      el('total').textContent = count;
      el('count').textContent = count + ' / ' + plan.tables.length;
      el('bytes').textContent = size(plan.bytes);
      el('free').textContent = size(plan.free);
      el('files').textContent = plan.files.count + ' · ' + size(plan.files.bytes);
      el('breakdown').hidden = !plan.groups.length;
      el('breakdown').replaceChildren(...plan.groups.map(key => {
        const item = plan.files.groups[key];
        const row = node('div');
        row.append(node('span', t[key]), node('span', (item?.count || 0) + ' · ' + size(item?.bytes || 0)));
        return row;
      }));
      if (plan.related?.length) {
        el('related').hidden = false;
        el('related').querySelector('b').textContent = plan.related.length;
        el('related').querySelector('small').textContent = plan.related.join(', ');
      }
      const blocked = plan.groups.length && !plan.guarded;
      if (blocked || !count || !(options.structure || options.data)) plan.runnable = false;
      el('info').textContent = !count ? t.select : blocked ? t.guard :
        !plan.runnable ? t.unavailable : t[plan.consistency] + ' ' + (plan.groups.length ? t.private : t.excluded);
      el('info').classList.toggle('bk-warn', !plan.runnable || plan.consistency === 'partial');
      if (!keepRows) tables();
    } catch (e) {
      if (current !== sequence) return;
      plan = null;
      el('info').textContent = t.fail;
      error(e.message);
    }
    estimating = false;
    controls();
  }

  function progress(value) {
    job = value;
    el('task').hidden = !job;
    if (job) {
      const reason = job.error === 'database' ? 'db_error' : job.error;
      el('state').textContent = t[job.state] + (reason ? ' · ' + (t[reason] || t.error) : '');
      el('progress').textContent = job.processed + ' / ' + job.total + ' · ' + size(job.bytes) + ' · ' + date(job.heartbeat);
      const progress = job.state === 'verifying'
        ? 90 + 10 * job.verified / Math.max(job.bytes, 1)
        : 90 * job.processed / Math.max(job.total, 1);
      root.querySelector('progress').value = job.state === 'done' ? 100 : progress;
    }
    controls();
  }

  function utc(timestamp) {
    if (!timestamp) return '—';
    return new Date(timestamp * 1000).toLocaleString(t.units.startsWith('B') ? 'en-GB' : 'ru', {
      dateStyle: 'short', timeStyle: 'short', timeZone: 'UTC'
    }) + ' UTC';
  }

  function scheduleConfirmation() {
    if (!canSchedule) return;
    el('tested').checked = false;
    el('rotation-risk').hidden = !el('enabled').checked;
    el('tested').required = el('enabled').checked;
  }

  function showSchedule(schedule) {
    scheduleReady = true;
    const status = el('schedule-status');
    status.textContent = schedule.enabled
      ? t[schedule.profile] + ' · ' + t.every_day + ' ' + schedule.time + ' UTC'
      : t.schedule_off;
    status.classList.toggle('bk-on', schedule.enabled);
    for (const key of ['next', 'last']) el(key).textContent = utc(schedule[key]);
    for (const key of ['kept', 'removed']) el(key).textContent = schedule[key];
    const trial = schedule.probe;
    const result = el('probe-result');
    result.dataset.state = trial?.state || 'none';
    result.textContent = trial ? [t['probe_' + trial.state], utc(trial.at),
      ...(trial.state === 'passed' ? [t.tables + ' ' + trial.tables, t.files + ' ' + trial.files] : [])
    ].join(' · ') : t.probe_none;
    if (!scheduleDirty) {
      el('enabled').checked = schedule.enabled;
      el('schedule-profile').value = schedule.profile;
      el('probe-days').value = schedule.probe_days || 0;
      for (const key of ['time', 'daily', 'weekly']) el(key).value = schedule[key];
      scheduleConfirmation();
    }
    const count = schedule.alerts.length;
    el('alert-count').hidden = el('alerts').hidden = !count;
    el('alert-count').textContent = t.alerts + ' · ' + count;
    el('alerts').querySelector('ul').replaceChildren(...schedule.alerts.map(alert => {
      const line = node('li');
      line.append(node('span', utc(alert.at)), node('span', t['alert_' + alert.code] || t.error));
      if (alert.count > 1) line.append(node('b', '× ' + alert.count));
      return line;
    }));
  }

  async function changeSchedule(action) {
    if (busy || !canSchedule || !scheduleReady) return;
    const saving = action === 'schedule';
    const payload = saving ? {
      enabled: Number(el('enabled').checked), time: el('time').value, profile: el('schedule-profile').value,
      daily: el('daily').value, weekly: el('weekly').value, probe_days: el('probe-days').value, tested: Number(el('tested').checked)
    } : {};
    const result = el('schedule-result');
    result.textContent = '';
    busy = true;
    controls();
    try {
      const schedule = await request(action, payload);
      if (saving) scheduleDirty = false;
      showSchedule(schedule);
      result.classList.remove('text-danger');
      result.textContent = saving ? t.saved_schedule : t.acknowledged;
    } catch (e) {
      result.classList.add('text-danger');
      result.textContent = e.message;
    } finally {
      busy = false;
      controls();
    }
  }

  const manager = el('cloud-manager');
  const service = el('cloud-service');
  const source = el('cloud-source');
  const cloudConfig = el('cloud-config');
  let cloudData, cloudCopies, cloudPending = false, cloudDirty = false, cloudTimer;

  function cloudMessage(text = '', failed = false) {
    el('cloud-result').textContent = text;
    el('cloud-result').classList.toggle('text-danger', failed);
  }

  function cloudJobLabel(item) {
    const known = ['paused', 'quota', 'revoked', 'busy', 'offline', 'key', 'path', 'untrusted'];
    const retry = item.state === 'queued' && ['paused', 'busy'].includes(item.error);
    const reason = retry ? t.cloud_retry : item.error && (known.includes(item.error)
      ? t['cloud_failure_' + item.error] : t.cloud_state_error);
    return [item.at && date(item.at, true), t['cloud_' + item.action], t['cloud_job_' + item.state], reason,
      item.pending > 0 && t.cloud_pending + ' ' + item.pending].filter(Boolean).join(' · ');
  }

  function cloudConfirm(provider, message) {
    return window.confirm(t['cloud_' + provider] + '\n\n' + message + '\n\n' + t.cloud_consent);
  }

  async function submitCloud(command, params = {}) {
    if (busy || cloudPending) return;
    const provider = service.value;
    const payload = {provider, ...params};
    if (command !== 'list') payload.tested = '1';
    if (command === 'configure') {
      const enabled = el('cloud-auto').checked;
      payload.enabled = enabled ? '1' : '0';
      payload.keep = enabled ? String(el('cloud-keep').valueAsNumber) : '0';
      if (Number(payload.keep) && !el('cloud-tested').checked) return;
      const warning = enabled ? t.cloud_enable_confirm : t.cloud_disable_confirm;
      if (!cloudConfirm(provider, warning + (Number(payload.keep) ? '\n' +
        t.cloud_rotation_confirm.replace('%s', payload.keep) : ''))) return;
    }
    if (['upload', 'resume'].includes(command) && !cloudConfirm(provider,
      t.cloud_upload_confirm + '\n' + t.id + ' · ' + payload.id)) return;
    cloudPending = true;
    clearTimeout(cloudTimer);
    manager.inert = true;
    cloudMessage(t.loading);
    try {
      const result = await request('cloud_' + command, payload);
      if (!result.ok) throw new Error(t.cloud_state_error);
      if (command === 'configure') cloudDirty = false;
      cloudMessage(command === 'configure' ? t.cloud_saved : t.cloud_accepted);
      await refresh();
    } catch (err) {
      cloudMessage(err.message, true);
    } finally {
      manager.inert = false;
      cloudPending = false;
    }
  }

  function downloadCloud(point) {
    const message = (point.local ? t.cloud_verify_confirm : t.cloud_import_confirm) + '\n' + t.id + ' · ' + point.id;
    if (!cloudConfirm(service.value, message)) return;
    const digest = point.trusted ? point.sha256 : window.prompt(t.cloud_manifest)?.trim().toLowerCase();
    if (!digest) return;
    if (!/^[0-9a-f]{64}$/.test(digest)) return cloudMessage(t.cloud_bad_manifest, true);
    submitCloud('download', {id: point.id, digest});
  }

  function cloudPoint(point, disabled) {
    const row = node('div');
    const details = node('details');
    const summary = node('summary');
    const kind = point.trusted ? (point.automatic ? t.scheduled : t.cloud_manual) : t.cloud_unknown;
    const caption = [point.at ? date(point.at) : point.id, t[point.profile], kind, point.bytes && size(point.bytes),
      point.local && t.cloud_local].filter(Boolean);
    summary.textContent = caption.join(' · ');
    details.append(summary, node('small', t.id + ' · ' + point.id));
    if (point.trusted) details.append(node('small', t.digest), node('code', point.sha256));
    else details.append(node('small', t.cloud_manifest));
    row.append(details);
    if (point.local) {
      const local = node('button', t.cloud_open_local);
      local.type = 'button';
      local.className = 'btn btn-outline-secondary btn-sm';
      local.onclick = () => {
        const index = cloudCopies.findIndex(copy => copy.id === point.id);
        const localCopy = el('copies').children[index]?.querySelector('details');
        if (!localCopy) return cloudMessage(t.cloud_missing_source, true);
        selectTab(el('tab-copies'));
        localCopy.open = true;
        localCopy.querySelector('summary').focus();
      };
      row.append(local);
    }
    if (el('cloud-points').dataset.restore === '1') {
      const button = node('button', point.local ? t.cloud_verify : t.cloud_import);
      button.type = 'button';
      button.className = 'btn btn-outline-primary btn-sm';
      button.disabled = disabled;
      button.onclick = () => downloadCloud(point);
      row.append(button);
    }
    return row;
  }

  function updateCloudConfig() {
    const data = cloudData.providers[service.value];
    const canRotate = cloudConfig.dataset.rotate === '1';
    const disabled = !canRotate && data.keep > 0;
    if (!cloudDirty) {
      el('cloud-auto').checked = data.enabled;
      el('cloud-keep').value = data.keep;
    }
    el('cloud-auto').disabled = disabled || (!data.connected && !data.enabled);
    el('cloud-keep').disabled = !canRotate || !el('cloud-auto').checked;
    el('cloud-permission').hidden = canRotate;
    el('cloud-schedule-off').hidden = !el('cloud-auto').checked || cloudConfig.dataset.scheduled === '1';
    const rotate = cloudDirty && el('cloud-auto').checked && Number(el('cloud-keep').value) > 0 && !disabled;
    el('cloud-risk').hidden = !rotate;
    el('cloud-risk').querySelector('p').textContent = t.cloud_rotation_confirm.replace('%s', el('cloud-keep').value);
    el('cloud-tested').required = rotate;
    if (!cloudDirty) el('cloud-tested').checked = false;
    el('cloud-save').disabled = el('cloud-auto').disabled || !cloudDirty;
  }

  function showCloudProvider() {
    const data = cloudData.providers[service.value];
    const task = data.job;
    el('cloud-worker').hidden = !!data.ready;
    el('cloud-worker').querySelector('small').textContent = t.cloud_heartbeat + ' · ' + (data.heartbeat ? date(data.heartbeat, true) : '—');
    const blocked = !data.connected || ['queued', 'running'].includes(task?.state);
    el('cloud-disconnected').hidden = data.connected;
    el('cloud-disconnected').textContent = data.reauthorize ? t.cloud_failure_revoked : data.pendingConnection ? t.cloud_wait_worker : t.cloud_disconnected;
    if (!['queued','running'].includes(task?.state) && el('cloud-result').textContent === t.cloud_accepted) cloudMessage();
    el('cloud-job').hidden = !task;
    el('cloud-job').querySelector('strong').textContent = task ? cloudJobLabel(task) : '';
    el('cloud-job').classList.toggle('text-danger', task?.state === 'error');
    el('cloud-list').disabled = blocked;
    if (source) {
      const selected = source.value;
      const copies = cloudCopies.filter(copy => !copy.parent && !data.points.some(point => point.id === copy.id));
      source.replaceChildren(...copies.map(copy => new Option(
        [date(copy.completed), t[copy.profile], size(copy.bytes), copy.id.slice(0, 8)].join(' · '), copy.id)));
      if (!copies.length) source.add(new Option(t.cloud_empty_local, ''));
      if (copies.some(copy => copy.id === selected)) source.value = selected;
      source.disabled = el('cloud-upload').disabled = blocked || !copies.length;
      el('cloud-resume').hidden = blocked || task?.state !== 'error' || !task.id || !['upload', 'resume'].includes(task.action);
    }
    if (cloudConfig) updateCloudConfig();
    const list = el('cloud-points');
    const expanded = new Set([...list.querySelectorAll('details[open]')].map(item => item.dataset.id));
    list.replaceChildren(...data.points.map(point => {
      const row = cloudPoint(point, blocked);
      const details = row.querySelector('details');
      details.dataset.id = point.id;
      details.open = expanded.has(point.id);
      return row;
    }));
    if (!data.points.length) list.append(node('small', t.cloud_empty));
    const events = (cloudData.log || []).filter(item => item.provider === service.value);
    el('cloud-events').hidden = !events.length;
    el('cloud-events').querySelector('ul').replaceChildren(...events.map(item => {
      const li = node('li', cloudJobLabel(item));
      if (item.id) li.append(node('small', t.id + ' · ' + item.id));
      if (item.state === 'error') li.classList.add('text-danger');
      return li;
    }));
  }

  function showCloudQueue(queue, copies, schedule, oauth) {
    if (!manager) return;
    clearTimeout(cloudTimer);
    manager.hidden = !queue;
    cloudData = queue;
    if (!queue) return;
    cloudCopies = copies;
    if (cloudConfig) cloudConfig.dataset.scheduled = schedule?.enabled ? '1' : '0';
    for (const [name, data] of Object.entries(queue.providers)) {
      data.pendingConnection = !data.connected && !!oauth?.[name]?.connected;
    }
    if (!service.dataset.initialized) {
      service.value = Object.keys(queue.providers).find(key => queue.providers[key].connected) || service.value;
      service.dataset.initialized = '1';
    }
    showCloudProvider();
    if (Object.values(queue.providers).some(data => data.pendingConnection || data.job?.pending > 0 || ['queued', 'running'].includes(data.job?.state))) {
      cloudTimer = setTimeout(async function poll() {
        if (busy || cloudPending || document.hidden || el('page-cloud').hidden || document.activeElement === source) {
          cloudTimer = setTimeout(poll, 4000);
          return;
        }
        try {
          await refresh();
        } catch (err) {
          cloudMessage(err.message, true);
        }
      }, 4000);
    }
  }

  if (manager) {
    service.onchange = () => {
      cloudDirty = false;
      cloudMessage();
      showCloudProvider();
    };
    el('cloud-list').onclick = () => submitCloud('list');
    if (source) {
      el('cloud-upload').onclick = () => {
        const copy = cloudCopies.find(item => item.id === source.value);
        if (copy) submitCloud('upload', {id: copy.id, digest: copy.sha256});
      };
      el('cloud-resume').onclick = () => {
        const id = cloudData.providers[service.value].job.id;
        const copy = cloudCopies.find(item => item.id === id);
        submitCloud('resume', {id, digest: copy?.sha256 || ''});
      };
    }
    if (cloudConfig) {
      cloudConfig.oninput = event => {
        if (event.target === el('cloud-tested')) return;
        cloudDirty = true;
        cloudMessage();
        el('cloud-tested').checked = false;
        updateCloudConfig();
      };
      cloudConfig.onsubmit = event => {
        event.preventDefault();
        if (!el('cloud-save').disabled) submitCloud('configure');
      };
    }
  }

  function showConnection(card, provider, enabled) {
    const box = card.querySelector('.bk-connect');
    if (!box) return;
    box.hidden = !enabled && !provider.connected;
    const details = box.querySelector('details');
    const setup = box.querySelector('[data-setup]');
    const exchange = box.querySelector('[data-exchange]');
    const link = exchange.querySelector('a');
    const alert = box.querySelector('[role=alert]');
    const configured = value => {
      setup.querySelector('[data-config]').hidden = value;
      setup.querySelector('[data-existing]').hidden = !value;
      setup.querySelectorAll('input').forEach(field => { field.disabled = value; });
    };
    function restart() {
      setup.reset();
      exchange.reset();
      link.removeAttribute('href');
      exchange.hidden = true;
      setup.hidden = false;
    }
    const reconnect = provider.configured && provider.connected;
    details.hidden = !enabled || !!provider.unavailable;
    details.querySelector('summary').textContent = reconnect ? t.cloud_reconnect : t.cloud_connect;
    details.querySelector('[data-reconnect]').hidden = !reconnect;
    if (details.hidden) {
      restart();
      alert.textContent = provider.unavailable ? t.cloud_unavailable : '';
    }
    box.querySelector('[data-connection]').textContent = provider.connected ? t.cloud_connected : '';
    configured(!!provider.configured);
    exchange.querySelector('[data-restart]').onclick = restart;
    box.onsubmit = async event => {
      event.preventDefault();
      const form = event.target;
      if (box.hidden || details.hidden || form.hidden || box.dataset.wait === '1') return;
      if (form === setup && reconnect && !cloudConfirm(card.dataset.provider, t.cloud_reconnect_confirm)) return;
      box.dataset.wait = '1';
      box.querySelectorAll('button').forEach(button => { button.disabled = true; });
      alert.textContent = '';
      const fields = {provider: card.dataset.provider};
      form.querySelectorAll('input:enabled').forEach(field => {
        fields[field.dataset.field] = field.value.trim();
        field.value = '';
      });
      try {
        if (form === setup) {
          if (reconnect) Object.assign(fields, {reconnect:'1', tested:'1'});
          const result = await request('cloud_authorize', fields);
          link.href = result.url;
          configured(true);
          setup.hidden = true;
          exchange.hidden = false;
          link.focus();
        } else {
          const result = await request('cloud_exchange', fields);
          if (!result.connected) throw new Error(t.cloud_unavailable);
          restart();
          details.open = false;
          if (service?.value === card.dataset.provider) cloudDirty = false;
          showConnection(card, {connected: true, configured: true}, true);
          await refresh();
        }
      } catch (err) {
        restart();
        alert.textContent = err.message;
      } finally {
        delete box.dataset.wait;
        box.querySelectorAll('button').forEach(button => { button.disabled = false; });
      }
    };
  }

  function showCloud(cloud) {
    const panel = el('cloud');
    panel.hidden = !cloud;
    if (!cloud) return;
    panel.dataset.mode = cloud.mode;
    if (el('cloud-setup-off')) el('cloud-setup-off').hidden = !!cloud.setup;
    el('cloud-mode').textContent = t['cloud_mode_' + cloud.mode];
    el('cloud-message').textContent = cloud.queue_error ? t.cloud_queue_error : t['cloud_note_' + cloud.mode];
    el('cloud-message').classList.toggle('text-danger', !!cloud.queue_error);
    el('cloud-key').textContent = cloud.key ? t.cloud_key_ready : t.cloud_key_missing;
    panel.querySelectorAll('[data-provider]').forEach(card => {
      const provider = cloud.providers[card.dataset.provider];
      const queued = cloud.queue?.providers?.[card.dataset.provider];
      if (!cloud.setup && queued) provider.connected = queued.connected;
      showConnection(card, provider, cloud.setup);
      const state = provider.state;
      card.dataset.state = state;
      const prefix = cloud.mode === 'mock' ? t.cloud_simulated + ' · ' : '';
      card.querySelector('.bk-provider-state').textContent = provider.connected && state === 'offline'
        ? t.cloud_no_transfer : prefix + (t['cloud_state_' + state] || t.error);
      card.querySelector('[data-count]').textContent = provider.at || provider.count ? provider.count : '—';
      card.querySelector('[data-at]').textContent = provider.at ? date(provider.at, true) : '—';
      card.querySelector('[data-bytes]').textContent = provider.bytes
        ? size(provider.offset) + ' / ' + size(provider.bytes) : '—';
      const bar = card.querySelector('progress');
      bar.hidden = !provider.bytes;
      bar.max = provider.bytes || 1;
      bar.value = provider.offset;
    });
  }

  async function refresh() {
    const state = await request('status');
    showCloud(state.cloud);
    showCloudQueue(state.cloud?.queue, state.copies, state.schedule, state.cloud?.providers);
    el('tab-cloud').hidden = !state.cloud;
    el('tab-schedule').hidden = el('schedule').hidden = !state.schedule;
    if (tabs.some(tab => tab.hidden && tab.tabIndex === 0)) selectTab(el('tab-create'));
    if (state.schedule) showSchedule(state.schedule);
    const parent = el('parent');
    const previous = parent.value;
    parent.replaceChildren(new Option(t.originals, ''));
    for (const copy of state.copies.filter(item => item.images)) {
      parent.add(new Option(t.delta + ' · ' + date(copy.completed) + ' · ' + copy.id.slice(0, 8), copy.id));
    }
    if ([...parent.options].some(option => option.value === previous)) parent.value = previous;
    el('amount').textContent = state.copies.length;
    el('copies').replaceChildren(...state.copies.map(copy => {
      const row = node('div');
      const summary = node('details');
      const title = node('summary');
      title.append(node('b', t[copy.profile] + (copy.automatic ? ' · ' + t.scheduled : '')), node('span', date(copy.completed)),
        node('span', t.tables + ' · ' + copy.tables), node('span', t.files + ' · ' + (copy.files || 0)), node('b', size(copy.bytes)));
      const contents = [copy.structure !== false && t.structure, copy.data !== false && t.data].filter(Boolean);
      summary.append(title, node('small', t.id + ' · ' + copy.id), node('small', t[copy.consistency]),
        node('small', 'SQL · ' + contents.join(', ') + ' · ' + size(copy.sql_bytes ?? copy.bytes)));
      if (copy.parent) summary.append(node('small', t.parent + ' · ' + copy.parent));
      if (copy.files && root.dataset.filesRestore !== '1') summary.append(node('small', t.folder));
      summary.append(node('small', t.digest), node('code', copy.sha256));
      const actions = node('div');
      actions.append(el('actions').content.cloneNode(true));
      if (state.copies.some(child => child.parent === copy.id)) {
        actions.querySelector('[data-action="delete"]')?.remove();
        summary.append(node('small', t.needed));
      }
      if (copy.structure === false || (copy.files && root.dataset.filesRestore !== '1')) {
        actions.querySelector('[data-action="restore"]')?.remove();
      }
      const download = actions.querySelector('[data-action="download"]');
      if (download) {
        download.dataset.format = 'data.sql';
        const formats = new Map([['data.sql.gz', 'SQL.GZ'], ['analysis.csv', 'CSV'], ['analysis.json', 'JSON']]);
        for (const format of copy.extras || []) {
          if (!formats.has(format)) continue;
          const button = download.cloneNode(false);
          button.textContent = formats.get(format);
          button.dataset.format = format;
          download.after(button);
        }
      }
      actions.querySelectorAll('button').forEach(button => {
        button.onclick = () => perform(button.dataset.action, copy.id, button.dataset.format);
      });
      row.append(summary, actions);
      return row;
    }));
    el('log').replaceChildren(...state.log.map(item => {
      const row = node('div');
      row.append(node('span', date(item.time, true)), node('b', t[item.action] || item.action),
        node('code', item.id), node('span', t[item.result] || item.result));
      return row;
    }));
    for (const key of ['copies', 'log']) {
      if (!el(key).childElementCount) el(key).append(node('p', t.empty));
    }
    progress(state.job);
  }

  async function perform(action, id, format) {
    if (busy) return;
    if (action === 'download') {
      const form = node('form');
      form.method = 'post';
      form.action = api;
      for (const [key, value] of Object.entries({action, id, format, csrf: root.dataset.csrf})) {
        const input = node('input');
        input.type = 'hidden';
        input.name = key;
        input.value = value;
        form.append(input);
      }
      root.append(form);
      form.submit();
      form.remove();
      return;
    }
    if (action === 'delete' && !confirm(t.confirm_delete + '\n' + id)) return;
    const digest = action === 'restore' ? prompt(el('rotation-risk').textContent + '\n\n' + t.confirm_restore + '\n' + id)?.trim() : '';
    if (action === 'restore' && !digest) return;
    busy = true;
    error();
    controls();
    try {
      if (action === 'start' || action === 'resume') {
        if (action === 'start') progress(await request('start', fields()));
        while (active()) {
          const {id, cursor} = job;
          const step = request('step', {id, cursor});
          timer = setInterval(() => {
            request('status').then(data => {
              if (timer && data.job?.id === id && data.job.cursor === cursor && job.cursor === cursor) progress(data.job);
            }).catch(() => {});
          }, 2000);
          progress(await step);
          clearInterval(timer);
          timer = null;
        }
      } else if (action !== 'status') {
        await request(action, {id, digest, tested: action === 'delete' ? '1' : '0'});
        if (action === 'restore') alert(t.restored);
      }
      await refresh();
      await preview();
    } catch (e) {
      clearInterval(timer);
      timer = null;
      error(e.message);
      if (action !== 'status') await refresh().catch(() => {});
    } finally {
      busy = false;
      controls();
    }
  }

  function initHistory(panel) {
    const revision = el('revision'), base = el('base');
    const filter = el('change-kind'), search = el('change-search');
    const list = el('changes'), diff = el('diff');
    let revisions = [], changes = [], pending = false, comparisonId = 0, diffId = 0;

    function message(text = '', failed = false) {
      el('history-message').textContent = text;
      el('history-message').classList.toggle('text-danger', failed);
    }

    function pair() {
      return {id: revision.value, base: base.value};
    }

    async function inspect(change, button) {
      const current = ++diffId;
      list.querySelector('[aria-pressed=true]')?.setAttribute('aria-pressed', 'false');
      button.setAttribute('aria-pressed', 'true');
      el('change').hidden = false;
      el('diff-hint').hidden = true;
      el('file-path').textContent = change.path;
      el('before').textContent = change.before || '—';
      el('after').textContent = change.after || '—';
      el('truncated').hidden = true;
      diff.textContent = t.history_loading;
      try {
        const result = await request('diff', {...pair(), path: change.path});
        if (current !== diffId) return;
        const fragment = document.createDocumentFragment();
        for (const line of result.lines) {
          const prefix = line.type === 'add' ? '+ ' : line.type === 'remove' ? '- ' : '  ';
          const span = node('span', prefix + line.text);
          span.dataset.type = line.type;
          fragment.append(span);
        }
        diff.replaceChildren(fragment);
        diff.scrollTop = diff.scrollLeft = 0;
        el('truncated').hidden = !result.truncated;
      } catch (e) {
        if (current === diffId) diff.textContent = e.message;
      }
    }

    function clearInspector() {
      ++diffId;
      el('change').hidden = true;
      el('diff-hint').hidden = false;
      diff.replaceChildren();
    }

    function showFiles() {
      clearInspector();
      const query = search.value.trim().toLowerCase();
      const matched = changes.filter(item => (filter.value === 'all' || item.kind === filter.value)
        && item.path.toLowerCase().includes(query));
      list.replaceChildren();
      list.scrollTop = 0;
      if (!matched.length) list.append(node('small', t.history_no_files));
      let next = 0;
      const more = node('button', t.history_more);
      more.type = 'button';
      more.onclick = () => {
        more.remove();
        const fragment = document.createDocumentFragment();
        for (const item of matched.slice(next, next + 100)) {
          const button = node('button');
          button.type = 'button';
          button.dataset.kind = item.kind;
          button.setAttribute('aria-pressed', 'false');
          button.append(node('span', t['history_' + item.kind]), node('bdi', item.path));
          button.onclick = () => inspect(item, button);
          fragment.append(button);
        }
        next += 100;
        if (next < matched.length) fragment.append(more);
        list.append(fragment);
      };
      more.onclick();
    }

    async function compare() {
      const current = ++comparisonId;
      clearInspector();
      message(t.history_loading);
      el('history-files').hidden = true;
      try {
        const result = await request('changes', pair());
        if (current !== comparisonId) return;
        changes = result.changes;
        search.value = '';
        filter.value = 'all';
        for (const option of filter.options) {
          const count = option.value === 'all' ? changes.length : changes.filter(c => c.kind === option.value).length;
          option.textContent = t['history_' + option.value] + ' · ' + count;
        }
        message(changes.length ? '' : t.history_unchanged);
        el('history-files').hidden = !changes.length;
        showFiles();
      } catch (e) {
        if (current === comparisonId) message(e.message, true);
      }
    }

    function option(item) {
      return new Option(date(item.at) + ' · ' + item.id.slice(0, 8), item.id);
    }

    function selectRevision() {
      const index = revision.selectedIndex;
      const item = revisions[index];
      base.replaceChildren(...revisions.slice(index + 1).map(option), new Option(t.history_zero, ''));
      const metrics = el('history-metrics');
      metrics.replaceChildren();
      function metric(label, value) {
        const block = node('div');
        block.append(node('dt', label), node('dd', value));
        metrics.append(block);
      }
      metric(t.files, item.files);
      metric(t.history_skipped, item.skipped);
      metric('SHA-256 · ' + t.history_storage, size(item.bytes) + ' · ' + item.timing + ' ' + t.history_ms);
      if (item.commit) {
        metric('Git · ' + item.commit.slice(0, 8), size(item.gitBytes) + ' · ' + item.gitMs + ' ' + t.history_ms);
      }
      return compare();
    }

    async function load(capture) {
      if (pending) return;
      pending = true;
      ++comparisonId;
      clearInspector();
      el('comparison').hidden = true;
      el('capture').disabled = el('history-refresh').disabled = el('git').disabled = true;
      message(capture ? t.history_capturing : t.history_loading);
      try {
        const useGit = !el('git-option').hidden && el('git').checked;
        const result = await (capture ? request('capture', {git: Number(useGit)}) : request('history'));
        el('git-option').hidden = !(result.gitEnabled && result.gitAvailable);
        el('git').checked = false;
        revisions = result.revisions;
        el('history-count').textContent = t.history_revisions + ' · ' + revisions.length;
        el('capture').disabled = false;
        if (!revisions.length) {
          message(t.history_empty);
          return;
        }
        revision.replaceChildren(...revisions.map(option));
        el('comparison').hidden = false;
        selectRevision();
      } catch (e) {
        message(e.message, true);
      } finally {
        el('history-refresh').disabled = el('git').disabled = false;
        pending = false;
      }
    }

    panel.ontoggle = () => { if (panel.open) load(false); };
    el('capture').onclick = () => load(true);
    el('history-refresh').onclick = () => load(false);
    base.onchange = compare;
    revision.onchange = selectRevision;
    search.oninput = filter.onchange = showFiles;
  }

  if (el('history-panel')) initHistory(el('history-panel'));
  root.querySelectorAll('[data-profile]').forEach(button => {
    button.onclick = () => {
      profile = button.dataset.profile;
      el('filter').value = 'table_group';
      if (['full','update'].includes(profile)) el('structure').checked = el('data').checked = true;
      root.querySelectorAll('[data-profile]').forEach(option => option.setAttribute('aria-pressed', option === button));
      el('search').value = '';
      el('details').open = profile === 'custom';
      preview();
    };
  });
  const tabs = [...root.querySelectorAll('[data-tab]')];
  function selectTab(selectedTab) {
    if (selectedTab.hidden) return;
    for (const tab of tabs) {
      const active = tab === selectedTab;
      const page = el('page-' + tab.dataset.tab);
      tab.tabIndex = active ? 0 : -1;
      tab.setAttribute('aria-selected', String(active));
      page.hidden = !active;
      const panel = page.querySelector(':scope > details');
      if (panel) panel.open = active;
    }
    selectedTab.focus();
  }
  for (const tab of tabs) {
    const heading = el('page-' + tab.dataset.tab).querySelector(':scope > details > summary');
    if (heading) {
      heading.tabIndex = -1;
      heading.addEventListener('click', event => event.preventDefault());
    }
    tab.onclick = () => selectTab(tab);
    tab.onkeydown = event => {
      const visible = tabs.filter(button => !button.hidden);
      const index = visible.indexOf(tab);
      const next = {Home:0, End:visible.length - 1, ArrowRight:index + 1, ArrowLeft:index - 1}[event.key];
      if (!Number.isInteger(next)) return;
      event.preventDefault();
      selectTab(visible[(next + visible.length) % visible.length]);
    };
  }
  root.querySelector('.bk-settings').onchange = event => {
    if (!el('structure').checked && !el('data').checked) {
      el(event.target === el('structure') ? 'data' : 'structure').checked = true;
    }
    if (!el('data').checked) el('analysis').value = 'none';
    preview(true);
  };
  el('filter').onchange = tables;
  el('all').onclick = () => { visibleTables().forEach(table => selected.add(table.name)); preview(); };
  el('none').onclick = () => { visibleTables().forEach(table => selected.delete(table.name)); preview(); };
  el('search').oninput = tables;
  el('start').onclick = () => perform('start');
  el('resume').onclick = () => perform('resume');
  el('refresh').onclick = () => perform('status');
  el('schedule-form').onsubmit = event => {
    event.preventDefault();
    changeSchedule('schedule');
  };
  if (canSchedule) {
    el('schedule-form').oninput = event => {
      scheduleDirty = true;
      el('schedule-result').textContent = '';
      if (event.target !== el('tested')) scheduleConfirmation();
    };
    el('acknowledge').onclick = () => changeSchedule('acknowledge');
  }
  const wizard = el('wizard');
  const steps = [
    ['platform','mysqli','vault','space','guard','locks'],
    ['create','download','restore','delete','schedule','history','trial'],
    ['registered','enabled','recent']
  ];
  let current = 0, checks;
  function wizardPage(step) {
    current = step;
    wizard.querySelectorAll('[data-step]').forEach((button,i) => button.setAttribute('aria-pressed',String(i === step)));
    el('w-prev').hidden = step === 0;
    el('w-next').hidden = step === 2;
    el('w-profiles').hidden = step !== 2;
    el('w-schedule').hidden = step !== 2 || el('tab-schedule').hidden;
    el('w-help').textContent = t['w_help_' + step];
    el('w-manual').hidden = step === 1;
    el('w-host').hidden = step !== 0 || !checks;
    if (checks && step === 0) {
      const {memory,seconds} = checks;
      el('w-memory').textContent = memory === '-1' ? t.w_unlimited : memory || t.w_unknown;
      el('w-time').textContent = seconds === 0 ? t.w_unlimited : seconds ? seconds + ' ' + t.w_seconds : t.w_unknown;
    }
    const list = el('w-list');
    list.replaceChildren();
    if (!checks) return;
    for (const key of steps[step]) {
      const row = node('div');
      const ok = checks.checks[key];
      const extra = key === 'platform' ? ' · PHP ' + checks.php : key === 'space' && checks.free ? ' · ' + size(checks.free) : '';
      const title = step === 1 && key !== 'trial' ? t[key === 'history' ? 'history_title' : key] : t['w_' + key];
      const label = node('div', title + extra);
      if (!ok) label.append(node('small',t['w_fix_' + key] || t.w_fix_right));
      const mark = node('span',ok ? t.w_ok : step === 1 && key !== 'trial' ? t.w_denied : t.w_check);
      mark.className = ok ? 'bk-pass' : 'bk-attention';
      row.append(label,mark);
      list.append(row);
    }
  }
  async function diagnose() {
    const button = el('w-refresh');
    if (button.disabled) return;
    button.disabled = true;
    const status = el('w-status');
    status.textContent = t.w_pending;
    try {
      checks = await request('diagnostics');
      const values = Object.values(checks.checks);
      status.textContent = t.w_passed + ' ' + values.filter(Boolean).length + ' / ' + values.length;
    } catch {
      checks = null;
      status.textContent = t.fail;
    } finally {
      button.disabled = false;
      wizardPage(current);
    }
  }
  wizard.addEventListener('toggle', () => { if (wizard.open) diagnose(); });
  wizard.querySelectorAll('[data-step]').forEach(button => button.onclick = () => wizardPage(Number(button.dataset.step)));
  el('w-refresh').onclick = diagnose;
  el('w-prev').onclick = () => wizardPage(Math.max(0,current - 1));
  el('w-next').onclick = () => wizardPage(Math.min(2,current + 1));
  el('w-schedule').onclick = () => {
    selectTab(el('tab-schedule'));
  };
  el('w-profiles').onclick = () => {
    selectTab(el('tab-create'));
    root.querySelector('[data-profile][aria-pressed="true"]').focus();
    root.querySelector('.bk-grid').scrollIntoView({block:'start'});
  };

  // Use Kit's panel and release format, adding Backup's CSRF and task checks.
  function setupVersion() {
    const panel = el('page-version').querySelector('[data-ocn-version]');
    if (!panel) return;
    const status = panel.querySelector('[data-ocn-version-status]');
    const check = panel.querySelector('[data-ocn-version-check]');
    if (!check) return;
    const list = panel.querySelector('[data-ocn-version-list]');
    const message = panel.querySelector('[data-ocn-version-message]');
    const labels = panel.dataset;
    const modify = panel.closest('section').dataset.modify === '1';
    const notify = (text, type = 'info') => {
      message.className = 'alert alert-' + type;
      message.textContent = text;
      message.hidden = !text;
    };
    async function release(fields) {
      const body = new FormData();
      body.set('csrf', root.dataset.csrf);
      for (const [key, value] of Object.entries(fields)) body.set(key, value);
      const response = await fetch(labels.url.replaceAll('&amp;', '&'), {
        method: 'POST', body, headers: {Accept:'application/json'}, mode: 'same-origin'
      }).catch(() => { throw new Error(labels.failure); });
      const result = await response.json().catch(() => null);
      if (!response.ok || !result || result.error) throw new Error(result?.error || labels.failure);
      return result;
    }
    check.onclick = async () => {
      check.disabled = true;
      list.hidden = true;
      status.textContent = labels.checking;
      try {
        const data = await release({action:'check'});
        if (!Array.isArray(data.releases)) throw new Error(labels.failure);
        const rows = list.tBodies[0];
        rows.replaceChildren();
        for (const item of data.releases) {
          const row = rows.insertRow();
          const link = node('a', item.version);
          if (item.url?.startsWith('https://github.com/')) {
            link.href = item.url;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
          }
          row.insertCell().append(link);
          row.insertCell().textContent = item.beta ? labels.beta : item.beta === false ? labels.stable : '—';
          const cell = row.insertCell();
          if (modify && item.can_update && !data.limited) {
            const button = node('button', labels.install);
            button.type = 'button';
            button.className = 'btn btn-sm ' + (item.downgrade ? 'btn-outline-danger' : 'btn-primary');
            button.dataset.version = item.version;
            button.onclick = () => install(item);
            cell.append(button);
          } else {
            cell.textContent = item.reason;
          }
        }
        status.textContent = data.summary;
        list.hidden = !rows.rows.length;
        notify(data.limited ? labels.limited : list.hidden ? labels.empty : '', data.limited ? 'warning' : 'info');
      } catch (err) {
        status.textContent = labels.unavailable;
        notify(err.message, 'danger');
      } finally {
        check.disabled = false;
      }
    };
    async function install(item) {
      if (busy || active()) return notify(t.version_busy, 'warning');
      const prompt = item.downgrade ? labels.confirmDowngrade : labels.confirm;
      if (!prompt || !labels.risk) return notify(labels.failure, 'danger');
      if (!window.confirm(prompt.replace('%s', item.version) + '\n\n' + labels.risk)) return;
      busy = true;
      controls();
      root.inert = true;
      notify(labels.installing);
      try {
        const data = await release({action:'apply', version:item.version, downgrade:item.downgrade ? '1' : '0',
          tested:'1', ocn_risk_ack:'1'});
        if (!data.success || data.version !== item.version) throw new Error(labels.failure);
        notify(data.success, 'success');
        setTimeout(() => location.reload(), 1200);
      } catch (err) {
        notify(err.message, 'danger');
        root.inert = false;
        busy = false;
        controls();
      }
    }
  }
  setupVersion();
  perform('status');
})();
