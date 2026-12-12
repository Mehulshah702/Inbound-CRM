/* Lead finder workspace: sheets and Google in, Drive and WhatsApp out. */
(function () {
  const root = document.getElementById('lf');
  if (!root) return;
  const $ = (s, r) => (r || document).querySelector(s);
  const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
  const U = JSON.parse(root.dataset.urls);
  const FIELDS = JSON.parse(root.dataset.fields);
  const DRIVE = JSON.parse(root.dataset.drive);
  const csrf = $('meta[name=csrf-token]').content;
  const toast = (t, e) => window.pilot.toast(t, e);
  const listUrl = (id, act) => U.base.replace('__ID__', id) + (act ? '/' + act : '');
  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const json = async (res) => { let d = {}; try { d = await res.json(); } catch (e) {} if (!res.ok) throw new Error(d.error || d.message || 'Something went wrong (' + res.status + ').'); return d; };
  const post = (url, data) => window.pilot.post(url, data).then(json);
  const open = (id) => { const d = document.getElementById(id); if (d && !d.open) d.showModal(); return d; };
  const close = (id) => { const d = document.getElementById(id); if (d && d.open) d.close(); };
  const busy = (btn, on, label) => { if (!btn) return; if (on) { btn.dataset.label = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<span class="lf-spin"></span> ' + esc(label || 'Working…'); } else { btn.disabled = false; if (btn.dataset.label) btn.innerHTML = btn.dataset.label; } };

  const state = { id: Number(root.dataset.current) || null, list: null, rows: [], stats: {}, filter: 'all', q: '', sel: new Set(), addTo: null, upload: null, timer: null };

  // ------------------------------------------------------------ get leads (sheet / Google)
  $$('[data-get]').forEach((g) => {
    $$('[data-tab]', g).forEach((b) => b.addEventListener('click', () => {
      $$('[data-tab]', g).forEach((x) => x.classList.toggle('on', x === b));
      $$('[data-pane]', g).forEach((p) => { p.hidden = p.dataset.pane !== b.dataset.tab; });
    }));
    const input = $('[data-file]', g);
    const drop = $('.lf-drop', g);
    input.addEventListener('change', () => input.files[0] && upload(input.files[0], drop));
    ['dragenter', 'dragover'].forEach((ev) => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.add('over'); }));
    ['dragleave', 'drop'].forEach((ev) => drop.addEventListener(ev, () => drop.classList.remove('over')));
    drop.addEventListener('drop', (e) => { e.preventDefault(); const f = e.dataTransfer.files[0]; if (f) upload(f, drop); });
    const form = $('[data-google]', g);
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const btn = $('button.primary', form);
      const fd = Object.fromEntries(new FormData(form));
      busy(btn, true, 'Searching Google…');
      try {
        const d = await post(U.google, { ...fd, count: Number(fd.count), list_id: state.addTo });
        toast(`Found ${d.added} leads` + (d.duplicates ? `, ${d.duplicates} duplicates left out` : '') + (d.no_phone ? `, ${d.no_phone} without a phone skipped` : ''));
        location.href = U.page + '?list=' + d.list_id;
      } catch (err) { toast(err.message, true); busy(btn, false); }
    });
  });

  $$('[data-lf-new]').forEach((b) => b.addEventListener('click', () => { state.addTo = null; open('dlg-get'); }));

  async function upload(file, drop) {
    const fd = new FormData(); fd.append('file', file);
    drop.classList.add('busy');
    try {
      const d = await fetch(U.upload, { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' }, body: fd }).then(json);
      state.upload = d;
      close('dlg-get');
      showMapping();
    } catch (err) { toast(err.message, true); }
    finally { drop.classList.remove('busy'); $$('[data-file]').forEach((i) => { i.value = ''; }); }
  }

  function showMapping() {
    const d = state.upload;
    const sel = $('#map-sheet');
    $('#map-sheet-row').hidden = d.sheets.length < 2;
    sel.innerHTML = d.sheets.map((s, i) => `<option value="${i}">${esc(s.name)} (${s.rows} rows)</option>`).join('');
    sel.onchange = () => renderMapping(d.sheets[sel.value]);
    $('#map-name').value = state.addTo ? '' : d.file.replace(/\.[^.]+$/, '');
    $('#map-name').closest('.row').querySelectorAll('label.f, #map-name').forEach((el) => { el.hidden = !!state.addTo; });
    renderMapping(d.sheets[0]);
    open('dlg-map');
  }

  function renderMapping(s) {
    $('#map-intro').textContent = `${state.upload.file}: ${s.rows} rows. Pilot guessed the columns below. Check them, especially Phone.`;
    const opts = (v) => `<option value="">Not in this file</option>` + s.header.map((h, i) => `<option value="${i}" ${String(v) === String(i) ? 'selected' : ''}>${esc(h || 'Column ' + (i + 1))}</option>`).join('');
    $('#map-fields').innerHTML = Object.entries(FIELDS).map(([k, label]) =>
      `<label class="lf-mapf ${k === 'phone' ? 'req' : ''}"><span>${esc(label)}${k === 'phone' ? ' *' : ''}</span><select data-field="${k}">${opts(s.mapping[k])}</select></label>`).join('');
    $('#map-sample').innerHTML = `<table class="table"><thead><tr>${s.header.map((h) => `<th>${esc(h)}</th>`).join('')}</tr></thead><tbody>` +
      s.sample.map((r) => `<tr>${s.header.map((_, i) => `<td>${esc(r[i])}</td>`).join('')}</tr>`).join('') + '</tbody></table>';
  }

  $('#map-go')?.addEventListener('click', async (e) => {
    const s = state.upload.sheets[$('#map-sheet').value || 0];
    const mapping = {};
    $$('#map-fields select').forEach((x) => { if (x.value !== '') mapping[x.dataset.field] = Number(x.value); });
    if (mapping.phone === undefined) { toast('Choose which column has the phone numbers.', true); return; }
    busy(e.currentTarget, true, 'Importing…');
    try {
      const d = await post(U.import, { token: state.upload.token, sheet: s.name, mapping, list_id: state.addTo, name: $('#map-name').value, keep_without_phone: $('#map-nophone').checked });
      toast(`Imported ${d.added} leads` + (d.duplicates ? `, ${d.duplicates} duplicates left out` : '') + (d.no_phone && !$('#map-nophone').checked ? `, ${d.no_phone} rows without a phone skipped` : ''));
      location.href = U.page + '?list=' + d.list_id;
    } catch (err) { toast(err.message, true); busy(e.currentTarget, false); }
  });

  if (!state.id) return;

  // ------------------------------------------------------------ the list
  async function load(quiet) {
    try {
      const d = await window.pilot.get(U.show.replace('__ID__', state.id)).then(json);
      state.list = d.list; state.rows = d.prospects; state.stats = d.stats;
      const ids = new Set(d.prospects.map((p) => p.id));
      state.sel.forEach((id) => { if (!ids.has(id)) state.sel.delete(id); });
      render();
      // Came from the lead map with "Save & start conversations": open the intro window once.
      if (!quiet && /[?&]start=1/.test(location.search) && !state.autoStarted) { state.autoStarted = true; history.replaceState(null, '', location.pathname + '?list=' + state.id); setTimeout(() => openOutreach(), 300); }
      clearTimeout(state.timer);
      if (d.list.outreach === 'sending') state.timer = setTimeout(() => load(true), 30000);
    } catch (err) { if (!quiet) toast(err.message, true); }
  }

  const STATUS = { new: ['To contact', ''], queued: ['Waiting to send', 'sky'], contacted: ['Contacted', 'mint'], existing: ['Already in your chats', 'amber'], skipped: ['Skipped', ''], failed: ['Failed', 'rose'] };

  function visible() {
    const q = state.q.toLowerCase();
    return state.rows.filter((p) => {
      if (state.filter === 'new' && !['new', 'queued'].includes(p.status)) return false;
      if (state.filter === 'contacted' && p.status !== 'contacted') return false;
      if (state.filter === 'replied' && !p.replied) return false;
      if (state.filter === 'other' && !['skipped', 'failed', 'existing'].includes(p.status)) return false;
      if (!q) return true;
      return [p.name, p.company, p.city, p.phone, p.category, p.notes].some((v) => v && String(v).toLowerCase().includes(q));
    });
  }

  function render() {
    const s = state.stats, l = state.list;
    const stat = (v, label, cls) => `<div class="lf-stat ${cls || ''}"><b class="num">${v}</b><span>${label}</span></div>`;
    $('#lf-stats').innerHTML = stat(s.total, 'Leads') + stat(s.new + s.queued, 'To contact') + stat(s.contacted, 'Contacted') + stat(s.replied, 'Replied', s.replied ? 'good' : '') +
      stat(s.wa_yes + ' / ' + (s.wa_yes + s.wa_no), 'On WhatsApp (checked)') + (s.existing ? stat(s.existing, 'Already in your chats') : '');

    const out = [];
    if (l.outreach === 'sending') {
      const off = root.dataset.aiOn !== '1';
      out.push(`<span class="chip ${off ? 'amber' : 'sky'}"><span class="dot live"></span> ${off ? 'Waiting: AI replies are off' : 'Sending'} · ${s.queued} waiting · ${s.today} today of ${l.per_day}</span>
        <button class="btn sm" data-run="pause">Pause</button><button class="btn sm" data-run="stop">Stop</button>`);
    } else if (l.outreach === 'paused') {
      out.push(`<span class="chip amber">Paused · ${s.queued} waiting</span><button class="btn sm primary" data-run="resume">Resume</button><button class="btn sm" data-run="stop">Stop</button>`);
    } else if (l.outreach === 'done' && s.contacted) {
      out.push(`<span class="chip mint">All first messages sent</span>`);
    }
    if (l.drive_url) out.push(`<a class="btn sm" href="${esc(l.drive_url)}" target="_blank" rel="noopener"><svg class="i" viewBox="0 0 24 24"><path d="M14 4h6v6M20 4l-9 9M18 14v6H4V6h6"/></svg> Open in Drive</a>`);
    $('#lf-out').innerHTML = out.join('');

    const rows = visible();
    const tb = $('#lf-table tbody');
    if (!rows.length) {
      tb.innerHTML = `<tr><td colspan="7"><div class="empty"><b>${state.rows.length ? 'Nothing matches' : 'No leads in this list yet'}</b>${state.rows.length ? 'Try another filter or search.' : 'Use “Add more leads to this list” in the ⋯ menu.'}</div></td></tr>`;
    } else {
      tb.innerHTML = rows.map((p) => {
        const [lab, cls] = STATUS[p.status] || [p.status, ''];
        const title = esc(p.company && p.name ? p.name : (p.name || p.company || 'Unnamed'));
        const sub = [p.company && p.name ? p.company : '', p.category].filter(Boolean).map(esc).join(' · ');
        const wa = p.wa === 'yes' ? '<span class="lf-wa yes" title="On WhatsApp">WA</span>' : p.wa === 'no' ? '<span class="lf-wa no" title="Not on WhatsApp">No WA</span>' : '';
        const fit = p.fit == null ? '<span class="muted">–</span>' : `<span class="lf-fit" title="${esc(p.fit_reason || '')}"><i style="--w:${p.fit}%" class="${p.fit >= 70 ? 'hi' : p.fit >= 40 ? 'mid' : 'lo'}"></i><b class="num">${p.fit}</b></span>`;
        return `<tr data-id="${p.id}" class="${state.sel.has(p.id) ? 'sel' : ''}">
          <td class="lf-ck"><input type="checkbox" ${state.sel.has(p.id) ? 'checked' : ''} aria-label="Select ${title}"></td>
          <td class="lf-lead"><b>${title}</b>${sub ? `<div class="small muted">${sub}</div>` : ''}${p.fit_reason ? `<div class="small lf-why">${esc(p.fit_reason)}</div>` : ''}
            ${p.source_url ? `<a class="small lf-src" href="${esc(p.source_url)}" target="_blank" rel="noopener noreferrer">${esc(hostOf(p.source_url))}</a>` : ''}</td>
          <td class="mono">${p.phone ? '+' + esc(p.phone) : '<span class="muted">No phone</span>'} ${wa}</td>
          <td>${esc(p.city || '')}</td>
          <td class="num">${fit}</td>
          <td><span class="chip ${cls}">${lab}</span>${p.replied ? ' <span class="chip mint">Replied</span>' : ''}
            ${p.sent ? `<div class="small muted">${esc(p.sent)}</div>` : ''}${p.error ? `<div class="small muted">${esc(p.error)}</div>` : ''}</td>
          <td class="r lf-row-act">${p.chat ? `<a class="btn sm icon" href="${esc(p.chat)}" title="Open the chat"><svg class="i" viewBox="0 0 24 24"><path d="M4 5h16v11H8l-4 4z"/></svg></a>` : ''}
            <button class="btn sm icon" data-edit="${p.id}" title="Edit"><svg class="i" viewBox="0 0 24 24"><path d="M4 20h4L19 9l-4-4L4 16zM14 6l4 4"/></svg></button></td>
        </tr>`;
      }).join('');
    }
    $$('#lf-filter button').forEach((b) => b.classList.toggle('on', b.dataset.f === state.filter));
    const all = $('#lf-all');
    all.checked = rows.length > 0 && rows.every((p) => state.sel.has(p.id));
    all.indeterminate = !all.checked && rows.some((p) => state.sel.has(p.id));
    $('#lf-sel').textContent = state.sel.size ? `${state.sel.size} selected` : '';
  }

  const hostOf = (u) => { try { return new URL(u).hostname.replace(/^www\./, ''); } catch (e) { return 'source'; } };
  const ids = () => Array.from(state.sel);
  const scope = () => (state.sel.size ? `${state.sel.size} selected leads` : 'all leads in this list');

  $('#lf-filter').addEventListener('click', (e) => { const b = e.target.closest('button'); if (b) { state.filter = b.dataset.f; render(); } });
  let qt; $('#lf-q').addEventListener('input', (e) => { clearTimeout(qt); qt = setTimeout(() => { state.q = e.target.value.trim(); render(); }, 120); });
  $('#lf-all').addEventListener('change', (e) => { visible().forEach((p) => (e.target.checked ? state.sel.add(p.id) : state.sel.delete(p.id))); render(); });
  $('#lf-table').addEventListener('change', (e) => {
    const cb = e.target.closest('tbody input[type=checkbox]'); if (!cb) return;
    const id = Number(cb.closest('tr').dataset.id); cb.checked ? state.sel.add(id) : state.sel.delete(id); render();
  });
  $('#lf-table').addEventListener('click', (e) => { const b = e.target.closest('[data-edit]'); if (b) edit(Number(b.dataset.edit)); });

  // ------------------------------------------------------------ toolbar
  root.addEventListener('click', async (e) => {
    const a = e.target.closest('[data-act]');
    const dl = e.target.closest('[data-dl]');
    const run = e.target.closest('[data-run]');
    if (dl) { e.preventDefault(); location.href = listUrl(state.id, 'export') + '?format=' + dl.dataset.dl + (state.sel.size ? '&ids=' + ids().join(',') : ''); dl.closest('details').open = false; return; }
    if (run) {
      if (run.dataset.run === 'stop' && !confirm('Stop sending? Leads still waiting go back to “To contact”. Conversations already started carry on.')) return;
      try { await post(listUrl(state.id, run.dataset.run)); toast({ pause: 'Paused', resume: 'Sending again', stop: 'Stopped' }[run.dataset.run]); load(); } catch (err) { toast(err.message, true); }
      return;
    }
    if (!a) return;
    e.preventDefault();
    a.closest('details') && (a.closest('details').open = false);
    const act = a.dataset.act;
    try {
      if (act === 'check') {
        busy(a, true, 'Checking…');
        const d = await post(listUrl(state.id, 'check'), { ids: ids() });
        toast(`${d.yes} on WhatsApp, ${d.no} not` + (d.left ? `. ${d.left} still to check: click again.` : ''));
      } else if (act === 'score') {
        busy(a, true, 'Scoring…');
        const d = await post(listUrl(state.id, 'score'), { ids: ids() });
        toast(`Scored ${d.scored} leads`);
      } else if (act === 'drive') {
        if (!DRIVE.connected && DRIVE.folder) {
          busy(a, true, 'Saving…');
          const d = await post(listUrl(state.id, 'drive'));
          toast('Saved as Excel in ' + d.path);
          return;
        }
        if (!DRIVE.connected) {
          toast(DRIVE.configured ? 'Connect Google Drive in Settings first.' : 'Google Drive is not set up yet: add the Google client ID and secret in Settings → Google Drive.', true);
          setTimeout(() => { location.href = U.settings + '#google'; }, 1600); return;
        }
        busy(a, true, 'Saving…');
        const d = await post(listUrl(state.id, 'drive'));
        toast('Saved to Google Drive as a Google Sheet');
        window.open(d.url, '_blank', 'noopener');
      } else if (act === 'outreach') { return openOutreach(); }
      else if (act === 'more') { state.addTo = state.id; open('dlg-get'); return; }
      else if (act === 'add') { return edit(null); }
      else if (act === 'dellist') {
        if (!confirm(`Delete the list “${state.list.name}” and its ${state.rows.length} leads? Chats and pipeline leads already started stay.`)) return;
        await post(listUrl(state.id, 'delete')); location.href = U.page; return;
      } else if (['skip', 'restore', 'delete'].includes(act)) {
        if (!state.sel.size) { toast('Select leads first (tick the boxes).', true); return; }
        if (act === 'delete' && !confirm(`Delete ${state.sel.size} leads from this list? Contacted leads are kept.`)) return;
        const d = await post(listUrl(state.id, 'bulk'), { action: act, ids: ids() });
        toast(`${d.count} updated`); state.sel.clear();
      }
      load();
    } catch (err) { toast(err.message, true); }
    finally { busy(a, false); }
  });

  // ------------------------------------------------------------ rename
  const nameEl = $('#lf-name');
  nameEl.addEventListener('click', () => { nameEl.contentEditable = 'true'; nameEl.focus(); document.getSelection().selectAllChildren(nameEl); });
  nameEl.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); nameEl.blur(); } if (e.key === 'Escape') { nameEl.textContent = state.list.name; nameEl.blur(); } });
  nameEl.addEventListener('blur', async () => {
    nameEl.contentEditable = 'false';
    const v = nameEl.textContent.trim();
    if (!v || v === state.list.name) { nameEl.textContent = state.list.name; return; }
    try { await post(listUrl(state.id, 'rename'), { name: v }); state.list.name = v; const li = $(`#lf-listnav [data-list="${state.id}"] b`); if (li) li.textContent = v; } catch (err) { toast(err.message, true); nameEl.textContent = state.list.name; }
  });

  // ------------------------------------------------------------ edit / add one
  let editing = null;
  function edit(id) {
    const p = id ? state.rows.find((x) => x.id === id) : null;
    editing = p;
    const f = $('#edit-form');
    f.reset();
    $('#edit-title').textContent = p ? (p.name || p.company || 'Lead') : 'Add a lead';
    ['name', 'company', 'phone', 'city', 'email', 'notes', 'message'].forEach((k) => { f.elements[k].value = p ? (k === 'phone' && p.phone ? '+' + p.phone : (p[k] || '')) : ''; });
    $('#edit-msg-wrap').hidden = !p || p.status === 'contacted';
    f.elements.email.closest('div').hidden = !p;
    const extra = p && p.extra ? Object.entries(p.extra).map(([k, v]) => `${esc(k)}: ${esc(v)}`).join(' · ') : '';
    $('#edit-meta').innerHTML = p ? [p.address && 'Address: ' + esc(p.address), p.website && `<a href="${esc(p.website)}" target="_blank" rel="noopener noreferrer">${esc(p.website)}</a>`, p.status === 'contacted' && p.message && 'Sent: “' + esc(p.message) + '”', extra].filter(Boolean).join('<br>') : '';
    open('dlg-edit');
  }
  $('#edit-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const data = Object.fromEntries(new FormData(e.target));
    try {
      if (editing) { if (editing.status === 'contacted') delete data.message; await post(U.prospect.replace('__ID__', editing.id), data); }
      else { delete data.email; delete data.message; await post(listUrl(state.id, 'add'), data); }
      close('dlg-edit'); toast('Saved'); load();
    } catch (err) { toast(err.message, true); }
  });

  // ------------------------------------------------------------ start conversations
  let mode = 'ai';
  const setMode = (m) => { mode = m; $$('#out-mode button').forEach((b) => b.classList.toggle('on', b.dataset.m === m)); $('#out-tpl').required = m === 'template'; };
  $('#out-mode').addEventListener('click', (e) => { const b = e.target.closest('button'); if (b) setMode(b.dataset.m); });

  function settings() {
    return { channel_id: Number($('#out-ch').value) || null, agent_id: Number($('#out-ag').value) || null, message_mode: mode,
      template: $('#out-tpl').value.trim() || null, goal: $('#out-goal').value.trim() || null, per_day: Number($('#out-day').value) || 30, skip_existing: $('#out-skip').checked, ids: ids() };
  }

  function openOutreach() {
    const l = state.list, s = state.stats;
    const toGo = state.sel.size ? state.rows.filter((p) => state.sel.has(p.id) && ['new', 'queued', 'failed'].includes(p.status) && p.phone).length : s.new + s.queued;
    $('#out-who').innerHTML = `<b>${toGo}</b> leads (${esc(scope())}) will get a first message from your AI employee. Replies come into Chats, and each lead goes into the Sales pipeline, where the AI carries on the conversation.`;
    if (l.channel_id) $('#out-ch').value = l.channel_id;
    if (l.agent_id) $('#out-ag').value = l.agent_id;
    $('#out-goal').value = l.goal || '';
    $('#out-tpl').value = l.template || '';
    $('#out-day').value = l.per_day || 30;
    $('#out-skip').checked = l.skip_existing !== false;
    setMode(l.message_mode || 'ai');
    $('#out-samples').innerHTML = '<p class="small muted">See exactly what the first three leads will get. You can edit each one.</p>';
    if (root.dataset.canSearch !== '1' && mode === 'ai') { /* AI writing still works without web search */ }
    open('dlg-out');
  }

  $('#out-prev').addEventListener('click', async (e) => {
    busy(e.currentTarget, true, 'Writing…');
    try {
      const d = await post(listUrl(state.id, 'preview'), settings());
      $('#out-samples').innerHTML = d.samples.map((s) => `<div class="lf-sample-msg"><div class="small muted">To ${esc(s.to)} · +${esc(s.phone)}</div><textarea data-msg="${s.id}" rows="3">${esc(s.text)}</textarea></div>`).join('');
    } catch (err) { toast(err.message, true); }
    finally { busy(e.currentTarget, false); }
  });

  $('#out-go').addEventListener('click', async (e) => {
    const s = settings();
    if (!s.channel_id) { toast('Connect a WhatsApp number first (WhatsApp page).', true); return; }
    if (s.message_mode === 'template' && !s.template) { toast('Write the message, or let the AI write each one.', true); return; }
    if ($('#out-ch').selectedOptions[0]?.dataset.off && !confirm('That WhatsApp number is not connected right now. Messages wait until it is. Start anyway?')) return;
    const messages = {};
    $$('#out-samples [data-msg]').forEach((t) => { messages[t.dataset.msg] = t.value; });
    busy(e.currentTarget, true, 'Starting…');
    try {
      const d = await post(listUrl(state.id, 'start'), { ...s, messages });
      close('dlg-out');
      let msg = `${d.queued} leads queued. One first message about every ${d.gap_minutes} minutes.`;
      if (d.ai_off) msg = `${d.queued} leads queued. Nothing goes out until you switch AI replies on (top bar).`;
      else if (d.outside_hours) msg = `${d.queued} leads queued. Sending starts in work hours (${d.hours}).`;
      else if (d.sent_now) msg += ' The first one is on its way.';
      toast(msg);
      load();
    } catch (err) { toast(err.message, true); }
    finally { busy(e.currentTarget, false); }
  });

  // The AI switch in the top bar changes what the sending chip says.
  document.addEventListener('click', (e) => { if (e.target.closest('#ai-sw [role=switch]')) setTimeout(() => { root.dataset.aiOn = $('#ai-sw [role=switch]')?.getAttribute('aria-checked') === 'true' ? '1' : '0'; render(); }, 600); });

  load();
})();

// Menus (Actions, Download): close when you click elsewhere or press Escape, and only one open at a time.
document.addEventListener('click', (e) => {
  document.querySelectorAll('.lf-dl[open]').forEach((d) => { if (!d.contains(e.target)) d.open = false; });
});
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') document.querySelectorAll('.lf-dl[open]').forEach((d) => { d.open = false; }); });
