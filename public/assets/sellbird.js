/* Sellbird inside Pilot: reads Sellbird through Pilot (sellbird/api/...) and acts on it. */
(function () {
  const root = document.getElementById('sb'); if (!root) return;
  const U = JSON.parse(root.dataset.urls);
  const $ = (s, r) => (r || document).querySelector(s);
  const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const toast = (t, err) => (window.pilot && pilot.toast ? pilot.toast(t, err) : alert(t));
  const empty = (t) => `<p class="sb-empty">${esc(t)}</p>`;
  const when = (t) => { if (!t) return ''; const d = new Date(String(t).replace(' ', 'T') + (/[zZ]|[+-]\d\d:?\d\d$/.test(t) ? '' : 'Z')); return isNaN(d) ? esc(t) : d.toLocaleString([], { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }); };
  const name = (p) => [p.first_name, p.last_name].filter(Boolean).join(' ');

  const api = async (path, body) => {
    const res = await (body === undefined ? pilot.get(U.api + '/' + path) : pilot.post(U.api + '/' + path, body));
    let d = null; try { d = await res.json(); } catch (e) { d = null; }
    if (!res.ok) throw new Error((d && (d.error || d.message)) || 'Sellbird did not answer.');
    return d;
  };

  let running = $('#sb-state').textContent === 'Running';
  let people = [], sel = new Set();

  // ---- Tabs ----
  const loaders = {};
  const show = (tab) => {
    $$('.sb-tabs button').forEach((b) => b.classList.toggle('on', b.dataset.tab === tab));
    $$('.sb-pane').forEach((p) => p.classList.toggle('on', p.dataset.pane === tab));
    history.replaceState(null, '', '#' + tab);
    if (loaders[tab]) loaders[tab]();
  };
  $$('.sb-tabs button').forEach((b) => b.addEventListener('click', () => show(b.dataset.tab)));

  // ---- Status strip ----
  const status = async () => {
    try {
      const d = await (await pilot.get(U.status)).json();
      running = d.running;
      $('#sb-dot').className = 'fx-live' + (d.running ? '' : ' off');
      $('#sb-state').textContent = d.running ? 'Running' : (d.installed ? 'Stopped' : 'Not installed');
      $('#sb-start').hidden = d.running || !d.installed;
      const e = d.engine || {};
      $('#sb-engine').textContent = d.running ? (e.running ? 'Working' : 'Off') : '–';
      $('#sb-engine').className = e.running ? 'ok' : '';
      $('#sb-sending').textContent = d.running ? (e.sending_paused ? 'Paused' : 'On') : '–';
      $('#sb-sending').className = e.sending_paused ? 'warn' : (d.running ? 'ok' : '');
      const eb = $('#sb-engine-btn'); eb.hidden = !d.running; eb.textContent = e.running ? 'Stop outreach' : 'Start outreach'; eb.dataset.on = e.running ? '1' : '';
      const pb = $('#sb-pause'); pb.hidden = !d.running; pb.textContent = e.sending_paused ? 'Resume sending' : 'Pause sending'; pb.dataset.paused = e.sending_paused ? '1' : '';
    } catch (e) { /* keep last state */ }
  };

  $('#sb-start').addEventListener('click', async (ev) => {
    const b = ev.currentTarget; b.disabled = true; b.textContent = 'Starting…';
    try { const r = await pilot.post(U.start); const d = await r.json(); toast(d.message, !r.ok); if (r.ok) { await status(); refresh(); } }
    finally { b.disabled = false; b.textContent = 'Start Sellbird'; }
  });
  $('#sb-engine-btn').addEventListener('click', async (ev) => {
    const b = ev.currentTarget; const on = !!b.dataset.on; b.disabled = true;
    try { const d = await api('sellbird/' + (on ? 'stop' : 'start'), {}); if (d.success === false) toast(d.message || 'Sellbird said no.', true); else toast(on ? 'Outreach stopped.' : 'Outreach started. Sellbird works in rounds every few minutes.'); }
    catch (e) { toast(e.message, true); } finally { b.disabled = false; status(); }
  });
  $('#sb-pause').addEventListener('click', async (ev) => {
    const b = ev.currentTarget; const paused = !!b.dataset.paused; b.disabled = true;
    try { await api('sending/' + (paused ? 'resume' : 'pause'), {}); toast(paused ? 'Sending is on again.' : 'Sending paused. Nothing leaves until you resume.'); }
    catch (e) { toast(e.message, true); } finally { b.disabled = false; status(); }
  });

  // ---- Today ----
  const FUNNEL = [['to_write', 'To write'], ['contacted', 'Emailed'], ['replied', 'Replied'], ['interested', 'Interested'], ['ready_to_meet', 'Ready to meet'], ['closed_out', 'Closed']];
  loaders.today = async () => {
    if (!running) { $('#sb-today').innerHTML = empty('Sellbird is not running. Press Start Sellbird.'); return; }
    try {
      const [t, s, l] = await Promise.all([api('today'), api('stats').catch(() => ({})), api('sellbird/logs').catch(() => ({ lines: [] }))]);
      const tab = { outbox: 'outbox', conversations: 'replies', setup: 'setup', signals: null };
      $('#sb-today').innerHTML = (t.items || []).length ? t.items.map((i) => `<div class="sb-row tone-${esc(i.tone)}"><span class="sb-tone"></span><div class="grow"><b>${esc(i.title)}</b><small>${esc(i.detail)}</small></div>
        ${tab[i.tab] ? `<button class="btn sm" data-go="${tab[i.tab]}">${esc(i.action || 'Open')}</button>` : `<a class="btn sm" href="${esc(U.open)}?page=${esc(i.tab || '')}">${esc(i.action || 'Open in Sellbird')}</a>`}</div>`).join('')
        : empty('Nothing needs you right now.');
      const p = s.pipeline || {}; const max = Math.max(1, ...FUNNEL.map(([k]) => p[k] || 0));
      $('#sb-funnel').innerHTML = FUNNEL.map(([k, lbl]) => `<div class="sb-f"><span>${lbl}</span><div class="sb-fbar"><i style="width:${Math.round((p[k] || 0) / max * 100)}%"></i></div><b>${p[k] || 0}</b></div>`).join('');
      $('#sb-logs').textContent = (l.lines || []).slice(-14).join('\n') || 'Nothing logged yet. Press Start outreach when setup is done.';
    } catch (e) { $('#sb-today').innerHTML = empty(e.message); }
  };
  root.addEventListener('click', (e) => { const g = e.target.closest('[data-go]'); if (g) show(g.dataset.go); });

  // ---- Waiting for you (Outbox) ----
  loaders.outbox = async () => {
    const box = $('#sb-outbox');
    if (!running) { box.innerHTML = empty('Sellbird is not running.'); return; }
    try {
      const d = await api('outbox');
      const items = d.pending || [];
      $('#sb-n-outbox').textContent = d.pending_total || ''; $('#sb-waiting').textContent = d.pending_total || 0;
      box.innerHTML = items.length ? items.map((o) => { const c = o.context || {};
        const sig = Object.entries(c.signals || {}).slice(0, 4).map(([k, v]) => `<span class="sb-chip">${esc(k)}: ${esc(v)}</span>`).join('');
        return `<article class="card sb-mail" data-id="${esc(o.id)}">
          <header><div class="grow"><b>${esc(c.contact || o.to_email)}</b>${c.contact_title ? ` · <span class="muted">${esc(c.contact_title)}</span>` : ''}<small>${esc(c.company)} · ${esc(o.to_email)} ${c.email_status ? `<span class="sb-chip">${esc(c.email_status)}</span>` : ''} ${o.kind === 'reply' ? '<span class="sb-chip">reply</span>' : `<span class="sb-chip">email ${esc(o.step)}</span>`}</small></div>
            ${c.campaign ? `<span class="muted small">${esc(c.campaign)}</span>` : ''}</header>
          ${c.notes || sig ? `<div class="sb-why">${c.notes ? `<p>${esc(c.notes)}</p>` : ''}${sig}</div>` : ''}
          <input class="input sb-subj" value="${esc(o.subject)}" aria-label="Subject" ${o.kind === 'reply' ? 'readonly' : ''}>
          <textarea class="input sb-body" rows="7" aria-label="Email">${esc(o.body)}</textarea>
          <footer><button class="btn primary sm" data-act="approve">Approve</button><button class="btn sm" data-act="edit">Save edit</button><button class="btn sm danger" data-act="reject">Reject</button>${c.website ? `<a class="muted small" href="${esc(c.website)}" target="_blank" rel="noopener">${esc(c.website)}</a>` : ''}</footer>
        </article>`; }).join('') : empty('No emails waiting for you.');
    } catch (e) { box.innerHTML = empty(e.message); }
  };
  $('#sb-outbox').addEventListener('click', async (e) => {
    const b = e.target.closest('[data-act]'); if (!b) return;
    const card = b.closest('.sb-mail'); const id = card.dataset.id; const act = b.dataset.act;
    b.disabled = true;
    try {
      if (act === 'edit' || act === 'approve') {
        const subject = $('.sb-subj', card).value, body = $('.sb-body', card).value;
        if (card.dataset.dirty) await api(`outbox/${id}/edit`, { subject, body });
        if (act === 'edit') { toast('Saved. It still waits for your approval.'); card.dataset.dirty = ''; return; }
      }
      const d = await api(`outbox/${id}/${act}`, {});
      if (d.success === false) { toast(d.message || 'Sellbird said no.', true); return; }
      card.classList.add('gone'); setTimeout(() => { card.remove(); loaders.outbox(); }, 250);
      toast(act === 'approve' ? 'Approved. Sellbird sends it within your limits.' : 'Rejected.');
    } catch (err) { toast(err.message, true); } finally { b.disabled = false; }
  });
  $('#sb-outbox').addEventListener('input', (e) => { const c = e.target.closest('.sb-mail'); if (c) c.dataset.dirty = '1'; });
  $('#sb-approve-all').addEventListener('click', async () => {
    if (!confirm('Approve every email waiting? Sellbird then sends them within your daily limit.')) return;
    try { const d = await api('outbox/approve-all', {}); toast(`Approved ${d.approved || 0}.` + (d.held ? ` ${d.held} held back for you to read one by one.` : '')); loaders.outbox(); }
    catch (e) { toast(e.message, true); }
  });

  // ---- Replies ----
  loaders.replies = async () => {
    const box = $('#sb-replies');
    if (!running) { box.innerHTML = empty('Sellbird is not running.'); return; }
    try {
      const rows = await api('conversations');
      const open = rows.filter((r) => r.status !== 'closed').length; $('#sb-n-replies').textContent = open || '';
      box.innerHTML = rows.length ? rows.map((c) => `<article class="card sb-mail sb-convo" data-id="${esc(c.id)}">
        <header><div class="grow"><b>${esc(name(c) || c.prospect_email)}</b><small>${esc(c.company || '')} · ${esc(c.prospect_email || '')} · ${when(c.updated_at)}</small></div>
          ${c.intent ? `<span class="sb-chip">${esc(c.intent)}</span>` : ''}<span class="sb-chip st-${esc(c.status)}">${esc(c.status === 'needs_human' ? 'needs you' : c.status)}</span></header>
        <div class="sb-thread">${(c.thread || []).slice(-6).map((m) => `<div class="sb-msg ${m.sender === 'prospect' ? 'in' : 'out'}"><small>${m.sender === 'prospect' ? 'They wrote' : 'Sellbird'}</small><p>${esc(m.content)}</p></div>`).join('')}</div>
        ${c.draft ? `<div class="sb-why"><small>Answer waiting for you under "Waiting for you":</small><p>${esc(c.draft.body)}</p></div>` : ''}
        <footer>${c.status === 'closed' ? '<button class="btn sm" data-st="open">Reopen</button>' : `<button class="btn sm" data-st="open">${c.status === 'open' ? 'Keep with Sellbird' : 'Hand back to Sellbird'}</button><button class="btn sm" data-st="closed">Close</button>`}</footer>
      </article>`).join('') : empty('No replies yet.');
    } catch (e) { box.innerHTML = empty(e.message); }
  };
  $('#sb-replies').addEventListener('click', async (e) => {
    const b = e.target.closest('[data-st]'); if (!b) return;
    try { await api(`conversations/${b.closest('.sb-convo').dataset.id}/status`, { status: b.dataset.st }); toast(b.dataset.st === 'closed' ? 'Closed.' : 'Sellbird carries on with it.'); loaders.replies(); }
    catch (err) { toast(err.message, true); }
  });

  // ---- People found ----
  const drawPeople = () => {
    const q = $('#sb-people-q').value.trim().toLowerCase();
    const rows = people.filter((p) => !q || [name(p), p.company, p.email, p.title, p.phone].join(' ').toLowerCase().includes(q));
    $('#sb-people').innerHTML = rows.length ? rows.map((p) => `<tr><td><input type="checkbox" data-id="${esc(p.id)}" ${sel.has(p.id) ? 'checked' : ''}></td>
      <td><b>${esc(name(p) || '–')}</b><small>${esc(p.title || '')}</small></td><td>${esc(p.company || '')}</td>
      <td>${esc(p.email || '')}${p.email_status ? ` <span class="sb-chip">${esc(p.email_status)}</span>` : ''}</td><td>${esc(p.phone || '')}</td><td><span class="sb-chip">${esc(p.status || 'new')}</span></td></tr>`).join('')
      : `<tr><td colspan="6">${empty(people.length ? 'Nobody matches.' : 'Sellbird has found nobody yet. Finish Set up, then use Find businesses in Sellbird.')}</td></tr>`;
    $('#sb-import').textContent = sel.size ? `Bring ${sel.size} into Lead Bank` : 'Bring into Lead Bank';
  };
  loaders.people = async () => {
    if (!running) { $('#sb-people').innerHTML = `<tr><td colspan="6">${empty('Sellbird is not running.')}</td></tr>`; return; }
    try { people = await api('prospects'); drawPeople(); } catch (e) { $('#sb-people').innerHTML = `<tr><td colspan="6">${empty(e.message)}</td></tr>`; }
  };
  $('#sb-people-q').addEventListener('input', drawPeople);
  $('#sb-people').addEventListener('change', (e) => { const id = e.target.dataset.id; if (!id) return; e.target.checked ? sel.add(id) : sel.delete(id); drawPeople(); });
  $('#sb-all').addEventListener('change', (e) => { $$('#sb-people input[data-id]').forEach((c) => { c.checked = e.target.checked; e.target.checked ? sel.add(c.dataset.id) : sel.delete(c.dataset.id); }); drawPeople(); });
  $('#sb-import').addEventListener('click', async (ev) => {
    const b = ev.currentTarget; b.disabled = true;
    try {
      const r = await pilot.post(U.import, { ids: [...sel], only_new: $('#sb-only-new').checked }); const d = await r.json();
      if (!r.ok) { toast(d.error || 'Could not bring them in.', true); return; }
      if (!d.added) { toast(d.message || 'Nobody new to bring in.' + (d.in_bank ? ` ${d.in_bank} were already in the Lead Bank.` : '')); return; }
      sel.clear(); drawPeople();
      toast(`Added ${d.added} to "${d.list}" in the Lead Bank.`);
      if (d.url) setTimeout(() => { if (confirm(`Added ${d.added} people to the Lead Bank. Open the list now?`)) location.href = d.url; }, 300);
    } finally { b.disabled = false; }
  });

  // ---- Leads both ways ----
  loaders.leads = async () => {
    const box = $('#sb-leads');
    if (!running) { box.innerHTML = empty('Sellbird is not running.'); return; }
    try {
      const d = await api('leads');
      box.innerHTML = (d.leads || []).length ? d.leads.map((l) => `<div class="sb-row"><div class="grow"><b>${esc(l.name || name(l) || l.email || l.phone)}</b><small>${esc([l.company, l.email, l.phone, l.source].filter(Boolean).join(' · '))}</small>${l.message ? `<small class="sb-msgline">${esc(l.message)}</small>` : ''}</div><span class="sb-chip">${esc(l.status || '')}</span><small class="muted">${when(l.created_at)}</small></div>`).join('')
        : empty('No leads yet. Send a Lead Bank list or add one above.');
    } catch (e) { box.innerHTML = empty(e.message); }
  };
  $('#sb-push').addEventListener('click', async (ev) => {
    const b = ev.currentTarget; const list = $('#sb-push-list').value; if (!list) return;
    b.disabled = true; b.textContent = 'Sending…';
    try {
      const r = await pilot.post(U.push, { list_id: Number(list), only_email: $('#sb-push-email').checked }); const d = await r.json();
      if (!r.ok || (!d.sent && d.failed)) toast(d.error || d.message || 'Sellbird did not take them.', true);
      else toast(d.sent ? `Sent ${d.sent} leads to Sellbird.` + (d.failed ? ` ${d.failed} were refused: ${d.error}` : '') : 'Nobody in that list has an email.');
      loaders.leads();
    } finally { b.disabled = false; b.textContent = 'Send to Sellbird'; }
  });
  $('#sb-addlead').addEventListener('submit', async (e) => {
    e.preventDefault(); const f = e.currentTarget; const body = Object.fromEntries(new FormData(f)); body.source = 'referral'; body.form_name = 'Pilot';
    if (!body.email && !body.phone) { toast('Give an email or a phone number.', true); return; }
    try { const d = await api('leads', body); if (d.success === false) { toast(d.message || 'Sellbird said no.', true); return; } toast(d.status === 'new' ? 'Lead added. Sellbird drafts a first answer for your OK.' : 'Sellbird already knew this person; updated.'); f.reset(); loaders.leads(); }
    catch (err) { toast(err.message, true); }
  });

  // ---- Set up ----
  loaders.setup = async () => {
    const box = $('#sb-setup');
    if (!running) { box.innerHTML = empty('Start Sellbird first.'); return; }
    try {
      const d = await api('setup-status');
      $('#sb-setup-pct').textContent = `${d.completed} of ${d.total_required} done`;
      $('#sb-n-setup').textContent = d.completed < d.total_required ? (d.total_required - d.completed) : '';
      box.innerHTML = (d.checks || []).map((c) => `<div class="sb-row ${c.done ? 'done' : ''}"><span class="sb-tick">${c.done ? '✓' : ''}</span><div class="grow"><b>${esc(c.label)}${c.required ? '' : ' <span class="muted small">(optional)</span>'}</b>${c.done ? '' : `<small>${esc(c.help || '')}</small>`}</div></div>`).join('');
    } catch (e) { box.innerHTML = empty(e.message); }
  };

  const refresh = () => { const cur = ($('.sb-tabs button.on') || {}).dataset?.tab || 'today'; loaders[cur] && loaders[cur](); if (cur !== 'outbox' && running) api('outbox').then((d) => { $('#sb-n-outbox').textContent = d.pending_total || ''; $('#sb-waiting').textContent = d.pending_total || 0; }).catch(() => {}); if (running && cur !== 'setup') loaders.setup(); };
  const start = (location.hash || '').slice(1);
  status().then(() => { show(loaders[start] ? start : 'today'); if (running) { if (start !== 'setup') loaders.setup(); if (start !== 'outbox') api('outbox').then((d) => { $('#sb-n-outbox').textContent = d.pending_total || ''; $('#sb-waiting').textContent = d.pending_total || 0; }).catch(() => {}); } });
  setInterval(() => { if (!document.hidden) status(); }, 15000);
})();
