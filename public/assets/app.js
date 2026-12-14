'use strict';
const TOKEN = document.querySelector('meta[name=skw-token]').content;
const $ = (s, el = document) => el.querySelector(s);
const $$ = (s, el = document) => [...el.querySelectorAll(s)];
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
let S = {settings: null, draft: {}, job: null, poll: null, editIdx: -1};

async function api(action, body, query = '') {
  const r = await fetch(`api.php?action=${action}${query}`, {method: body ? 'POST' : 'GET', headers: {'X-SKW-Token': TOKEN, 'Content-Type': 'application/json'}, body: body ? JSON.stringify(body) : undefined});
  const d = await r.json().catch(() => ({error: `HTTP ${r.status}`}));
  if (!r.ok || d.error) throw new Error(d.error || `HTTP ${r.status}`);
  return d;
}
function toast(msg, err = false) {
  const t = $('#toast'); t.textContent = msg; t.className = err ? 'err' : ''; t.hidden = false;
  clearTimeout(t._h); t._h = setTimeout(() => t.hidden = true, err ? 7000 : 3000);
}
const run = fn => async (...a) => { try { await fn(...a); } catch (e) { toast(e.message, true); } };
const getPath = (o, p) => p.split('.').reduce((x, k) => x?.[k], o);
const setPath = (o, p, v) => { const k = p.split('.'); k.slice(0, -1).reduce((x, y) => x[y] ??= {}, o)[k.at(-1)] = v; };
const debounce = (fn, ms) => { let h; return (...a) => { clearTimeout(h); h = setTimeout(() => fn(...a), ms); }; };

// ---- settings binding
function fillSettings() {
  $$('[data-setting]').forEach(el => { const v = getPath(S.settings, el.dataset.setting); el.type === 'checkbox' ? el.checked = !!v : el.value = v ?? ''; });
  renderSmtps();
}
const saveSettings = debounce(run(async () => { S.settings = (await api('save_settings', S.settings)).settings; }), 400);
$$('[data-setting]').forEach(el => el.addEventListener('input', () => {
  setPath(S.settings, el.dataset.setting, el.type === 'checkbox' ? el.checked : (el.type === 'number' ? Number(el.value) : el.value));
  saveSettings();
}));

// ---- draft binding
const draft = () => { const d = {}; $$('[data-draft]').forEach(el => d[el.dataset.draft] = el.value); return d; };
const saveDraft = debounce(run(() => api('save_draft', draft())), 600);
const analyze = debounce(run(async () => {
  const st = (await api('analyze', {recipients: $('#recipients').value})).stats;
  const skipped = st.invalid + st.duplicate + st.suppressed + st.role;
  $('#rcpt-stats').textContent = `${st.queued} to send` + (skipped ? ` (skipped: ${st.invalid} invalid, ${st.duplicate} duplicate, ${st.suppressed} unsubscribed, ${st.role} role)` : '');
}), 500);
$$('[data-draft]').forEach(el => el.addEventListener('input', () => { saveDraft(); if (el.id === 'recipients') analyze(); }));
$('#file').addEventListener('change', e => {
  const f = e.target.files[0]; if (!f) return;
  const rd = new FileReader();
  rd.onload = () => { const ta = $('#recipients'); ta.value = (ta.value.trim() ? ta.value.trim() + '\n' : '') + rd.result; saveDraft(); analyze(); };
  rd.readAsText(f); e.target.value = '';
});

// ---- tabs
$$('nav button').forEach(b => b.addEventListener('click', () => {
  $$('nav button').forEach(x => x.classList.toggle('active', x === b));
  $$('.tab').forEach(t => t.classList.toggle('active', t.id === 'tab-' + b.dataset.tab));
  if (b.dataset.tab === 'history') loadJobs();
}));

// ---- SMTP servers
function renderSmtps() {
  $('#smtp-table tbody').innerHTML = S.settings.smtps.map((x, i) => `<tr>
    <td><input type="checkbox" data-on="${i}" ${x.enabled ? 'checked' : ''}></td><td>${esc(x.label)}</td><td>${esc(x.host)}</td><td>${x.port}</td>
    <td>${esc({tls: 'STARTTLS', ssl: 'SSL', none: 'None'}[x.encryption])}</td><td>${esc(x.username)}</td><td>${x.per_second || '-'}</td><td>${x.daily_limit || '-'}</td>
    <td>${x.warmup ? `${x.warmup_start}/day +${x.warmup_increase}%` : '-'}</td>
    <td class="row"><button data-test="${i}" class="ghost">Test</button><button data-edit="${i}">Edit</button><button data-del="${i}" class="danger">Delete</button></td></tr>`).join('')
    || '<tr><td colspan="10" class="hint">No SMTP servers yet. Click "Add SMTP".</td></tr>';
}
$('#smtp-table').addEventListener('click', run(async e => {
  const t = e.target.dataset;
  if (t.edit) openSmtp(+t.edit);
  if (t.del && confirm('Delete this SMTP?')) { S.settings.smtps.splice(+t.del, 1); saveSettings(); renderSmtps(); }
  if (t.test) { toast('Testing...'); const r = await api('test_smtp', {server: S.settings.smtps[+t.test]}); toast(r.ok ? 'Connection OK' : r.error, !r.ok); }
}));
$('#smtp-table').addEventListener('change', e => { if (e.target.dataset.on) { S.settings.smtps[+e.target.dataset.on].enabled = e.target.checked; saveSettings(); } });
function smtpFromForm() {
  const f = $('#smtp-form'), o = {};
  for (const el of f.elements) if (el.name) o[el.name] = el.type === 'checkbox' ? el.checked : (el.type === 'number' ? Number(el.value) : el.value.trim());
  return o;
}
function openSmtp(i) {
  S.editIdx = i;
  const x = i >= 0 ? S.settings.smtps[i] : {port: 587, encryption: 'tls', per_second: 0, daily_limit: 0, warmup: false, warmup_start: 50, warmup_increase: 30};
  for (const el of $('#smtp-form').elements) if (el.name) el.type === 'checkbox' ? el.checked = !!x[el.name] : el.value = x[el.name] ?? '';
  $('#smtp-test-out').textContent = '';
  $('#smtp-dialog').showModal();
}
$('#btn-add-smtp').onclick = () => openSmtp(-1);
$('#smtp-form [name=encryption]').onchange = e => { $('#smtp-form [name=port]').value = {tls: 587, ssl: 465, none: 25}[e.target.value]; };
$('#btn-smtp-test').onclick = run(async () => {
  $('#smtp-test-out').textContent = 'Testing...';
  const r = await api('test_smtp', {server: smtpFromForm()});
  $('#smtp-test-out').textContent = r.ok ? 'Connection and login OK' : r.error;
});
$('#smtp-dialog').addEventListener('close', () => {
  if ($('#smtp-dialog').returnValue !== 'save') return;
  const o = smtpFromForm();
  if (S.editIdx >= 0) S.settings.smtps[S.editIdx] = {...S.settings.smtps[S.editIdx], ...o};
  else S.settings.smtps.push({...o, enabled: true});
  saveSettings(); renderSmtps();
});
$('#btn-import-smtp').onclick = () => { $('#import-text').value = ''; $('#import-dialog').showModal(); };
$('#import-dialog').addEventListener('close', () => {
  if ($('#import-dialog').returnValue !== 'ok') return;
  let n = 0;
  for (const line of $('#import-text').value.split('\n')) {
    const [host, port, username = '', password = '', enc] = line.split('|').map(s => s.trim());
    if (!host) continue;
    const p = Number(port) || 587;
    S.settings.smtps.push({host, port: p, username, password, encryption: enc || (p === 465 ? 'ssl' : p === 25 ? 'none' : 'tls'), enabled: true, per_second: 0, daily_limit: 0});
    n++;
  }
  saveSettings(); renderSmtps(); toast(`Imported ${n} SMTP servers`);
});

// ---- message preview / test
$('#btn-preview').onclick = run(async () => {
  const {mime} = await api('preview', draft());
  const html = $('#html').value;
  $('#preview-frame').srcdoc = /<[a-z][\s\S]*>/i.test(html) ? html : `<pre>${esc(html)}</pre>`;
  $('#preview-headers').textContent = mime.split(/\r?\n\r?\n/)[0];
  $('#preview-dialog').showModal();
});
$('#btn-test-send').onclick = run(async () => {
  const to = $('#test-to').value.trim(); if (!to) throw new Error('Enter an email address for the test');
  toast('Sending test...');
  const r = await api('test_send', {...draft(), to});
  toast(r.ok ? `Test sent to ${to}` : r.error, !r.ok);
});

// ---- sending
$('#btn-send').onclick = run(async () => {
  if (!S.settings.smtps.some(x => x.enabled)) throw new Error('Add an SMTP server first (SMTP Servers tab).');
  const d = draft();
  if (d.start_at) { d.start_ts = Math.floor(new Date(d.start_at).getTime() / 1000); if (d.start_ts < Date.now() / 1000) throw new Error('Start time is in the past'); }
  const r = await api('start', d);
  toast(`Sending to ${r.stats.queued} recipients`);
  watch(r.job);
});
const control = op => run(async () => { await api('control', {job: S.job, op}); poll(); });
$('#btn-pause').onclick = control('pause');
$('#btn-resume').onclick = control('resume');
$('#btn-stop').onclick = () => confirm('Stop sending? You can continue later from History.') && control('stop')();

function watch(job) {
  S.job = job; $('#progress-card').hidden = false;
  clearInterval(S.poll); S.poll = setInterval(poll, 1000); poll();
}
const poll = run(async () => {
  if (!S.job) return;
  const st = (await api('status', null, `&job=${encodeURIComponent(S.job)}`)).status;
  renderStatus(st);
  if (!['starting', 'running', 'paused', 'waiting', 'stopping'].includes(st.state)) clearInterval(S.poll);
});
const fmtTime = t => t ? new Date(t * 1000).toLocaleTimeString() : '';
function renderStatus(st) {
  const total = st.total || 0, done = total - (st.remaining ?? total);
  const active = ['starting', 'running', 'paused', 'waiting', 'stopping'].includes(st.state);
  $('#p-title').textContent = st.name || S.job;
  $('#p-state').textContent = st.state; $('#p-state').className = 'badge ' + st.state;
  $('#p-note').textContent = st.note || '';
  $('#p-bar').style.width = (total ? 100 * done / total : 0) + '%';
  $('#p-stats').innerHTML = [['Sent', st.sent, 's-sent'], ['Failed', st.failed, 's-failed'], ['Bounced', st.bounced, 's-bounced'], ['Remaining', st.remaining], ['Speed', `${st.speed ?? 0}/s`], ['Elapsed', `${st.elapsed ?? 0}s`]]
    .map(([k, v, c]) => `<div><b class="${c || ''}">${v ?? 0}</b>${k}</div>`).join('');
  $('#p-smtps tbody').innerHTML = (st.smtps || []).map(x => `<tr><td>${esc(x.label)}</td><td>${x.sent}</td><td>${x.failed}</td><td>${x.deferred}</td>
    <td>${x.used_today} / ${x.cap_today ?? '∞'}</td><td>${x.paused_until ? `<span class="s-deferred">Paused until ${fmtTime(x.paused_until)}</span> <span class="hint">${esc(x.reason)}</span>` : 'OK'}</td></tr>`).join('');
  $('#p-log tbody').innerHTML = (st.recent || []).map(r => `<tr><td>${esc(r.ts?.slice(11, 19))}</td><td>${esc(r.email)}</td><td class="s-${r.status}">${r.status}</td><td>${esc(r.smtp)}</td><td class="hint">${esc(r.error || '')}</td></tr>`).join('');
  $('#btn-send').disabled = active;
  $('#btn-pause').disabled = !active || st.state === 'paused' || st.state === 'stopping';
  $('#btn-resume').disabled = !(st.state === 'paused' || ['stopped', 'interrupted', 'error'].includes(st.state) && st.remaining > 0);
  $('#btn-stop').disabled = !active || st.state === 'stopping';
}

// ---- history
const loadJobs = run(async () => {
  const {jobs} = await api('state');
  $('#jobs tbody').innerHTML = jobs.map(j => `<tr><td>${new Date(j.created_at * 1000).toLocaleString()}</td><td>${esc(j.name)}${j.dry_run ? ' <span class="hint">(test)</span>' : ''}</td><td>${j.total}</td>
    <td>${j.status.sent ?? 0}</td><td>${(j.status.failed ?? 0) + (j.status.bounced ?? 0)}</td><td><span class="badge ${j.status.state}">${j.status.state}</span></td>
    <td class="row"><button data-open="${j.id}">Open</button><button data-del-job="${j.id}" class="danger">Delete</button></td></tr>`).join('') || '<tr><td colspan="7" class="hint">No sends yet.</td></tr>';
});
$('#jobs').addEventListener('click', run(async e => {
  const t = e.target.dataset;
  if (t.open) { $('nav button[data-tab=send]').click(); watch(t.open); }
  if (t.delJob && confirm('Delete this job and its logs?')) { await api('delete_job', {job: t.delJob}); loadJobs(); }
}));

// ---- settings tab
$('#btn-save-supp').onclick = run(async () => {
  const r = await api('suppression', {text: $('#suppression').value});
  $('#suppression').value = r.text; $('#supp-count').textContent = r.text.split('\n').filter(Boolean).length; toast('Saved');
});
$('#btn-dkim').onclick = run(async () => {
  const r = await api('dkim_generate', {domain: $('#dkim-domain').value, selector: $('#dkim-selector').value});
  S.settings = r.settings; fillSettings();
  $('#dkim-out').hidden = false;
  $('#dkim-out').textContent = `Add this TXT record to your domain's DNS:\n\nName:  ${r.name}\nValue: ${r.value}`;
});
$('#btn-dns').onclick = run(async () => {
  $('#dns-out').innerHTML = '<li>Checking...</li>';
  const r = await api('dns_check', {domain: $('#dns-domain').value, selector: S.settings.dkim.selector, ip: $('#dns-ip').value});
  $('#dns-out').innerHTML = r.results.map(x => `<li class="${x.ok ? 'ok' : 'bad'}">${x.ok ? '✔' : '✘'} <b>${esc(x.label)}</b> ${esc(x.detail)}</li>`).join('');
});

// ---- boot
run(async () => {
  const st = await api('state');
  S.settings = st.settings; S.draft = st.draft || {};
  const tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
  if (tz && S.settings.timezone !== tz) { S.settings.timezone = tz; S.settings = (await api('save_settings', S.settings)).settings; }
  fillSettings();
  $$('[data-draft]').forEach(el => el.value = S.draft[el.dataset.draft] ?? '');
  if ($('#recipients').value) analyze();
  $('#dns-domain').value = S.settings.dkim.domain || (S.settings.sender.email.split('@')[1] ?? '');
  $('#data-dir').textContent = `Your data is stored in ${st.data_dir}`;
  $('#supp-count').textContent = st.suppressed;
  $('#suppression').value = (await api('suppression', {})).text;
  const active = st.jobs.find(j => ['starting', 'running', 'paused', 'waiting', 'stopping', 'interrupted'].includes(j.status.state));
  if (active) watch(active.id);
})();
