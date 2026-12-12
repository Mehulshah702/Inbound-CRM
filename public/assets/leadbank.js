/* Lead Bank: every saved lead, filters, details, bulk actions and Excel import. Vanilla JS. */
(function () {
  const root = document.getElementById('lb'); if (!root) return;
  const $ = (s, r) => (r || document).querySelector(s);
  const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
  const U = JSON.parse(root.dataset.urls);
  const FIELDS = JSON.parse(root.dataset.fields);
  const csrf = $('meta[name=csrf-token]').content;
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const toast = (t, e) => pilot.toast(t, e);
  const post = async (url, body) => { const r = await pilot.post(url, body); const j = await r.json().catch(() => ({})); if (!r.ok) throw new Error(j.error || j.message || 'Something went wrong.'); return j; };
  const id = (tpl, v) => tpl.replace('__ID__', v);
  const plural = (n, w) => `${n} ${w}${n === 1 ? '' : 's'}`;

  const form = $('#lb-filters');
  const FKEYS = ['q', 'list', 'status', 'stage', 'city', 'category', 'source', 'phone', 'wa', 'added', 'fit', 'sort', 'per'];
  const state = { f: {}, page: 1, rows: [], sel: new Set(), all: false, total: 0, pages: 1, lists: [] };

  // ---- Filters live in the address, so a filtered view can be bookmarked or shared ----
  const fromUrl = () => {
    const q = new URLSearchParams(location.search); const f = {};
    FKEYS.forEach((k) => { if (q.get(k)) f[k] = q.get(k); });
    state.page = Number(q.get('page')) || 1; return f;
  };
  const toUrl = () => {
    const q = new URLSearchParams(); Object.entries(state.f).forEach(([k, v]) => { if (v) q.set(k, v); }); if (state.page > 1) q.set('page', state.page);
    history.replaceState(null, '', U.page + (q.toString() ? '?' + q : ''));
  };
  const fillForm = () => {
    $$('[name]', form).forEach((el) => { el.value = state.f[el.name] ?? (el.name === 'sort' ? 'new' : el.name === 'per' ? '50' : ''); });
    const extra = ['source', 'phone', 'wa', 'added', 'fit'].some((k) => state.f[k]) || (state.f.sort && state.f.sort !== 'new');
    if (extra) { $('#lb-more').hidden = false; $('#lb-more-btn').setAttribute('aria-expanded', 'true'); }
  };
  const readForm = () => {
    const f = { list: state.f.list || '' };
    $$('[name]', form).forEach((el) => { if (el.value && !(el.name === 'sort' && el.value === 'new') && !(el.name === 'per' && el.value === '50')) f[el.name] = el.value; });
    return f;
  };
  const filtersOn = () => Object.keys(state.f).some((k) => k !== 'list' && k !== 'per' && state.f[k]);

  // ---- Load a page ----
  let loadSeq = 0;
  const load = async (keepSel) => {
    const my = ++loadSeq;
    if (!keepSel) { state.sel.clear(); state.all = false; }
    toUrl();
    const q = new URLSearchParams({ ...state.f, page: state.page });
    $('#lb-rows').classList.add('loading');
    try {
      const d = await (await pilot.get(U.data + '?' + q)).json();
      if (my !== loadSeq) return;
      Object.assign(state, { rows: d.rows, total: d.total, pages: d.pages, page: d.page });
      draw(); counts(d.counts);
    } catch (_) { toast('Could not load the leads.', true); }
    $('#lb-rows').classList.remove('loading');
  };

  const counts = (c) => {
    Object.entries(c).forEach(([k, v]) => { const el = $(`[data-c="${k}"]`); if (el) { if (window.pilotFx) pilotFx.countUp(el, v); else el.textContent = v.toLocaleString('en-IN'); } });
    if (!state.f.list || state.f.list === 'all') { $('[data-n=all]').textContent = c.all; }
    $('[data-n=week]').textContent = c.week || '';
    $$('.lb-sum button').forEach((b) => b.classList.toggle('on', b.dataset.q === 'status=' + (state.f.status || '')));
  };

  const ago = (iso) => {
    if (!iso) return ''; const d = new Date(iso), s = (Date.now() - d) / 1000;
    if (s < 3600) return Math.max(1, Math.round(s / 60)) + 'm ago'; if (s < 86400) return Math.round(s / 3600) + 'h ago';
    if (s < 86400 * 7) return Math.round(s / 86400) + 'd ago'; return d.toLocaleDateString('en-IN', { day: 'numeric', month: 'short' });
  };
  const row = (r) => `<tr data-id="${r.id}" class="${state.sel.has(r.id) || state.all ? 'sel' : ''}">
      <td class="lb-ck"><input type="checkbox" ${state.sel.has(r.id) || state.all ? 'checked' : ''} aria-label="Choose ${esc(r.company || r.name)}"></td>
      <td class="lb-who"><b>${esc(r.company || r.name || (r.phone ? '+' + r.phone : 'Unnamed'))}</b>${r.company && r.name ? `<small>${esc(r.name)}</small>` : ''}</td>
      <td class="lb-ph">${r.phone ? `<span class="lb-phn">+${esc(r.phone)}${r.wa === 'yes' ? ' <i class="lb-wa" title="On WhatsApp"></i>' : ''}</span>` : '<span class="muted">—</span>'}${r.phone ? `<button type="button" class="lb-gobtn" data-start="${r.id}" title="Start a WhatsApp conversation: the AI writes and sends the first message" aria-label="Start talking to ${esc(r.company || r.name || 'this lead')}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 3L10 14M21 3l-7 18-4-7-7-4 18-7z"/></svg><span>Start</span></button>` : ''}</td>
      <td>${esc(r.city || '')}</td>
      <td class="lb-cat">${esc(r.category || '')}</td>
      <td><span class="lb-st" data-tone="${esc(r.tone)}" title="${esc(r.label)}">${esc(r.label)}</span>${r.agent ? `<small class="lb-agent">${esc(r.agent)}</small>` : ''}</td>
      <td class="lb-lst"><button type="button" class="lb-link" data-golist="${r.list_id}">${esc(r.list)}</button></td>
      <td class="r muted small" title="${esc(new Date(r.added).toLocaleString())}">${ago(r.added)}</td></tr>`;

  const draw = () => {
    const tb = $('#lb-rows');
    if (!state.rows.length) {
      tb.innerHTML = `<tr><td colspan="8"><div class="empty">${filtersOn()
        ? '<b>No leads match these filters.</b>Clear a filter or search for something else.'
        : '<b>No leads saved yet.</b>Import an Excel sheet, add a lead by hand, or find new ones on the lead map and save them here.'}</div></td></tr>`;
    } else { tb.innerHTML = state.rows.map(row).join(''); $$('tr', tb).forEach((t, i) => { if (i < 14) { t.classList.add('fx-in'); t.style.animationDelay = i * 22 + 'ms'; } }); }
    $('#lb-total').textContent = state.total ? `${state.total.toLocaleString('en-IN')} lead${state.total === 1 ? '' : 's'}` : '';
    $('#lb-pageinfo').textContent = state.pages > 1 ? `Page ${state.page} of ${state.pages}` : '';
    $('#lb-prev').disabled = state.page <= 1; $('#lb-next').disabled = state.page >= state.pages;
    $('#lb-prev').hidden = $('#lb-next').hidden = state.pages <= 1;
    $('#lb-export').href = U.export + '?' + new URLSearchParams(state.f);
    $('#lb-clear').hidden = !filtersOn();
    listBar(); selBar();
  };

  // ---- Lists ----
  const listName = (v) => state.lists.find((l) => String(l.id) === String(v))?.name;
  const drawLists = () => {
    $('#lb-listitems').innerHTML = state.lists.map((l) => `<div class="lb-li" role="button" tabindex="0" data-list="${l.id}">
        <span class="lb-li-t"><b>${esc(l.name)}</b><small>${l.source === 'sheet' ? 'Excel' : l.source === 'manual' ? 'By hand' : 'Search'}${l.outreach === 'sending' ? ' · messaging' : ''}</small></span>
        <span class="lb-li-n">${l.count}</span></div>`).join('') || '<p class="muted small lb-pad">No lists yet.</p>';
    markList();
    const opts = state.lists.map((l) => `<option value="${l.id}">${esc(l.name)} (${l.count})</option>`).join('');
    ['#lb-imp-list', '#lb-pick-sel'].forEach((s) => { $(s).innerHTML = opts || '<option value="">No lists yet</option>'; });
    $('#lb-add-list').innerHTML = '<option value="">"Added by hand" (new list)</option>' + opts;
  };
  const markList = () => { const cur = state.f.list || 'all'; $$('.lb-li').forEach((b) => b.classList.toggle('on', b.dataset.list === cur)); };
  const loadLists = async () => { try { state.lists = await (await pilot.get(U.lists)).json(); drawLists(); } catch (_) { /* keep the server-drawn ones */ } };
  const listBar = () => {
    const l = state.lists.find((x) => String(x.id) === String(state.f.list));
    $('#lb-listbar').hidden = !l; if (!l) return;
    $('#lb-listname').textContent = l.name; $('#lb-listwait').textContent = l.waiting || '';
    $('#lb-list-talk').href = U.finder + '?list=' + l.id;
  };
  $('#lb-listnav').addEventListener('click', (e) => {
    const b = e.target.closest('.lb-li'); if (!b) return;
    state.f = { ...state.f, list: b.dataset.list === 'all' ? '' : b.dataset.list }; if (!state.f.list) delete state.f.list;
    state.page = 1; markList(); load();
  });
  $('#lb-listnav').addEventListener('keydown', (e) => { if ((e.key === 'Enter' || e.key === ' ') && e.target.closest('.lb-li')) { e.preventDefault(); e.target.click(); } });
  $('#lb-newlist').addEventListener('click', async () => {
    const name = prompt('Name of the new list'); if (!name || !name.trim()) return;
    try { const j = await post(U.list, { name: name.trim() }); state.lists = j.lists; drawLists(); toast('List created.'); } catch (err) { toast(err.message, true); }
  });
  $('#lb-list-rename').addEventListener('click', async () => {
    const cur = listName(state.f.list); const name = prompt('New name for the list', cur || ''); if (!name || !name.trim() || name === cur) return;
    try { await post(id(U.rename, state.f.list), { name: name.trim() }); await loadLists(); listBar(); toast('Renamed.'); } catch (err) { toast(err.message, true); }
  });
  $('#lb-list-del').addEventListener('click', async () => {
    const l = state.lists.find((x) => String(x.id) === String(state.f.list)); if (!l) return;
    if (!confirm(`Delete the list "${l.name}" and its ${l.count} saved leads? Leads already in the pipeline stay there.`)) return;
    try { await post(id(U.remove, l.id), {}); delete state.f.list; state.page = 1; await loadLists(); load(); toast('List deleted.'); } catch (err) { toast(err.message, true); }
  });

  // ---- Filter events ----
  let typeT = null;
  form.addEventListener('input', (e) => {
    if (e.target.name === 'q') { clearTimeout(typeT); typeT = setTimeout(() => { state.f = readForm(); state.page = 1; load(); }, 300); return; }
  });
  form.addEventListener('change', (e) => { if (e.target.name === 'q') return; state.f = readForm(); state.page = 1; load(); });
  $('#lb-more-btn').addEventListener('click', () => { const m = $('#lb-more'); m.hidden = !m.hidden; $('#lb-more-btn').setAttribute('aria-expanded', String(!m.hidden)); });
  $('#lb-clear').addEventListener('click', () => { state.f = state.f.list ? { list: state.f.list } : {}; state.page = 1; fillForm(); load(); });
  $$('.lb-sum button').forEach((b) => b.addEventListener('click', () => {
    const v = b.dataset.q.split('=')[1]; state.f = { ...state.f, status: v }; if (!v) delete state.f.status; state.page = 1; fillForm(); load();
  }));
  $('#lb-prev').addEventListener('click', () => { if (state.page > 1) { state.page--; load(true); } });
  $('#lb-next').addEventListener('click', () => { if (state.page < state.pages) { state.page++; load(true); } });

  // ---- Choosing rows ----
  const selCount = () => (state.all ? state.total : state.sel.size);
  const selBar = () => {
    const n = selCount(); $('#lb-bulk').hidden = !n;
    $('#lb-selinfo').textContent = `${n.toLocaleString('en-IN')} chosen`;
    const pageIds = state.rows.map((r) => r.id); const allOnPage = pageIds.length && pageIds.every((i) => state.sel.has(i));
    $('#lb-ckall').checked = state.all || allOnPage; $('#lb-ckall').indeterminate = !state.all && !allOnPage && pageIds.some((i) => state.sel.has(i));
    const sa = $('#lb-selall');
    sa.hidden = !(allOnPage && state.total > pageIds.length) && !state.all;
    sa.textContent = state.all ? 'Choose only this page' : `Choose all ${state.total.toLocaleString('en-IN')} that match`;
  };
  $('#lb-rows').addEventListener('click', (e) => {
    const go = e.target.closest('[data-golist]');
    if (go) { state.f = { list: go.dataset.golist }; state.page = 1; fillForm(); markList(); load(); return; }
    const sb = e.target.closest('[data-start]');
    if (sb) { startTalk(Number(sb.dataset.start), sb); return; }
    const tr = e.target.closest('tr[data-id]'); if (!tr) return;
    const rid = Number(tr.dataset.id);
    if (e.target.closest('.lb-ck')) {
      const cb = $('input', tr); if (e.target !== cb) cb.checked = !cb.checked;
      if (state.all) { state.all = false; state.rows.forEach((r) => state.sel.add(r.id)); }
      cb.checked ? state.sel.add(rid) : state.sel.delete(rid); tr.classList.toggle('sel', cb.checked); selBar(); return;
    }
    if (e.target.closest('a,button')) return;
    openLead(rid);
  });
  $('#lb-ckall').addEventListener('change', (e) => {
    state.all = false; state.rows.forEach((r) => (e.target.checked ? state.sel.add(r.id) : state.sel.delete(r.id))); draw();
  });
  $('#lb-selall').addEventListener('click', () => { state.all = !state.all; if (!state.all) { state.sel.clear(); state.rows.forEach((r) => state.sel.add(r.id)); } draw(); });
  $('#lb-selx').addEventListener('click', () => { state.sel.clear(); state.all = false; draw(); });

  // ---- Bulk actions ----
  const target = () => (state.all ? { all: true, filters: state.f } : { ids: [...state.sel] });
  const pick = $('#lb-pick');
  let pickAction = null;
  const runBulk = async (action, extra = {}) => {
    try {
      const j = await post(U.bulk, { action, ...target(), ...extra });
      if (action === 'talk' && j.url) { toast(`Made a list of ${j.count}. Choose who talks to them and what to say.`); setTimeout(() => { location.href = j.url; }, 700); return; }
      const msg = {
        pipeline: `${plural(j.count, 'lead')} added to the pipeline${j.skipped ? ` (${j.skipped} without a phone were left)` : ''}.`,
        move: `${plural(j.count, 'lead')} moved.`, copy: `${plural(j.count, 'lead')} copied.`,
        delete: `${plural(j.count, 'lead')} deleted${j.kept ? ` (${j.kept} already messaged were kept)` : ''}.`, skip: `${plural(j.count, 'lead')} skipped.`,
      }[action];
      toast(msg || 'Done.');
      await loadLists(); load();
    } catch (err) { toast(err.message, true); }
  };
  $$('[data-bulk]').forEach((b) => b.addEventListener('click', () => {
    const a = b.dataset.bulk, n = selCount();
    if (a === 'export') {
      const q = new URLSearchParams(state.f); if (!state.all) q.set('ids', [...state.sel].join(','));
      location.href = U.export + '?' + q; return;
    }
    if (a === 'delete') { if (confirm(`Delete ${plural(n, 'saved lead')}? Leads already messaged are kept, and nothing is removed from the pipeline.`)) runBulk('delete'); return; }
    if (a === 'skip') { runBulk('skip'); return; }
    if (a === 'talk') { if (confirm(`Start WhatsApp conversations with ${plural(n, 'lead')}? Next you choose who talks, from which number and what to say. Nothing is sent before that.`)) runBulk('talk'); return; }
    pickAction = a;
    $('#lb-pick-title').textContent = a === 'pipeline' ? `Add ${plural(n, 'lead')} to the pipeline` : `${a === 'move' ? 'Move' : 'Copy'} ${plural(n, 'lead')} to a list`;
    $('#lb-pick-list').hidden = a === 'pipeline'; $('#lb-pick-agent').hidden = a !== 'pipeline';
    $('#lb-pick-go').textContent = a === 'pipeline' ? 'Add to pipeline' : a === 'move' ? 'Move' : 'Copy';
    if (!state.lists.length) $('input[name=lb-pick-to][value=new]', pick).checked = true;
    pick.showModal();
  }));
  $('#lb-pick-name').addEventListener('focus', () => { $('input[name=lb-pick-to][value=new]', pick).checked = true; });
  $('#lb-pick-go').addEventListener('click', () => {
    if (pickAction === 'pipeline') { pick.close(); runBulk('pipeline', { agent_id: Number($('#lb-pick-agentsel').value) || null }); return; }
    const isNew = $('input[name=lb-pick-to]:checked', pick).value === 'new';
    const name = $('#lb-pick-name').value.trim();
    if (isNew && !name) { toast('Give the new list a name.', true); return; }
    pick.close();
    runBulk(pickAction, isNew ? { list_name: name } : { list_id: Number($('#lb-pick-sel').value) });
  });

  // ---- Lead details ----
  const drawer = $('#lb-drawer');
  let openId = null;
  const field = (k, label, v, type = 'text') => `<label class="lb-fld"><span>${esc(label)}</span>${k === 'notes'
    ? `<textarea data-k="${k}" rows="3" maxlength="2000">${esc(v || '')}</textarea>`
    : `<input data-k="${k}" type="${type}" value="${esc(v || '')}">`}</label>`;
  const openLead = async (rid) => {
    openId = rid; drawer.hidden = false; requestAnimationFrame(() => drawer.classList.add('open'));
    $$('#lb-rows tr.on').forEach((t) => t.classList.remove('on')); $(`#lb-rows tr[data-id="${rid}"]`)?.classList.add('on');
    $('#lb-dr-b').innerHTML = '<div class="lb-skel"></div><div class="lb-skel"></div>';
    let d; try { d = await (await pilot.get(id(U.lead, rid))).json(); } catch (_) { $('#lb-dr-b').innerHTML = '<p class="muted">Could not open this lead.</p>'; return; }
    if (openId !== rid) return;
    const p = d.p;
    $('#lb-dr-title').textContent = p.company || p.name || (p.phone ? '+' + p.phone : 'Lead');
    $('#lb-dr-sub').innerHTML = `<span class="lb-st" data-tone="${esc(d.status.tone)}">${esc(d.status.label)}</span> · in <button type="button" class="lb-link" data-golist="${p.list_id}">${esc(p.list)}</button>`;
    const extra = Object.entries(p.extra || {}).filter(([, v]) => v !== '' && v != null);
    const links = [p.phone && `<a class="btn sm" href="https://wa.me/${esc(p.phone)}" target="_blank" rel="noopener"><span class="lb-wa"></span> WhatsApp</a>`,
      p.phone && `<a class="btn sm" href="tel:+${esc(p.phone)}"><svg viewBox="0 0 24 24" class="i"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/></svg> Call</a>`,
      (p.address || p.city) && `<a class="btn sm" target="_blank" rel="noopener" href="https://www.google.com/maps/search/?api=1&query=${encodeURIComponent([p.company, p.address, p.city].filter(Boolean).join(', '))}">Map</a>`,
      p.website && `<a class="btn sm" target="_blank" rel="noopener" href="${esc(/^https?:/i.test(p.website) ? p.website : 'https://' + p.website)}">Website</a>`].filter(Boolean).join('');
    $('#lb-dr-b').innerHTML = `
      ${d.lead ? `<div class="lb-dr-lead"><div><b>${esc(d.lead.stage)}</b><span>${[d.lead.agent && 'with ' + d.lead.agent, d.lead.temperature, d.lead.score != null && 'score ' + d.lead.score, d.lead.orders && plural(d.lead.orders, 'order')].filter(Boolean).map(esc).join(' · ')}</span></div>
        <a class="btn sm primary" href="${esc(d.lead.url)}">Open lead card</a>${d.lead.chat ? `<a class="btn sm" href="${esc(d.lead.chat)}">Chat</a>` : ''}</div>`
        : `<div class="lb-dr-lead none"><div><b>Not in the pipeline yet</b><span>${p.phone ? 'Add it as a lead, or start a WhatsApp conversation.' : 'Add a phone number to message them.'}</span></div>
        ${p.phone ? `<button type="button" class="btn sm" data-dr="pipeline">Add to pipeline</button><button type="button" class="btn sm primary" data-dr="talk">Start talking</button>` : ''}</div>`}
      <div class="lb-dr-links">${links}</div>
      <section class="lb-dr-sec"><h3>Details</h3><div class="lb-dr-form">
        ${field('name', 'Name', p.name)}${field('company', 'Business / shop', p.company)}${field('phone', 'Phone', p.phone ? '+' + p.phone : '', 'tel')}${field('email', 'Email', p.email, 'email')}
        ${field('city', 'City / area', p.city)}${field('category', 'Type', p.category)}${field('address', 'Address', p.address)}${field('website', 'Website', p.website)}${field('notes', 'Notes', p.notes)}
      </div><p class="hint" id="lb-dr-saved">Changes save by themselves.</p></section>
      ${p.fit != null ? `<section class="lb-dr-sec"><h3>Fit for your business</h3><p><b>${Number(p.fit)}/100</b>${p.fit_reason ? ' · ' + esc(p.fit_reason) : ''}</p></section>` : ''}
      ${extra.length ? `<section class="lb-dr-sec"><h3>More from the source</h3><dl class="lb-dl">${extra.map(([k, v]) => `<dt>${esc(k)}</dt><dd>${/^https?:\/\//.test(String(v)) ? `<a href="${esc(v)}" target="_blank" rel="noopener">${esc(String(v).replace(/^https?:\/\/(www\.)?/, '').slice(0, 48))}</a>` : esc(v)}</dd>`).join('')}</dl></section>` : ''}
      <section class="lb-dr-sec"><h3>History</h3><ol class="lb-tl">${d.timeline.map((t) => `<li><span>${esc(t.when || '')}</span>${esc(t.text)}</li>`).join('')}</ol>
        ${p.source_url ? `<p class="small"><a href="${esc(p.source_url)}" target="_blank" rel="noopener">Where it was found</a></p>` : ''}
        <p class="small muted">From ${esc(p.source)} · saved ${esc(p.added)}${p.wa !== 'unknown' ? ` · ${p.wa === 'yes' ? 'on' : 'not on'} WhatsApp` : ''}${p.error ? ' · ' + esc(p.error) : ''}</p></section>
      ${d.others.length ? `<section class="lb-dr-sec"><h3>Also saved in</h3>${d.others.map((o) => `<button type="button" class="lb-link block" data-golist="${o.list_id}">${esc(o.list)} <span class="muted small">${esc(o.added)}</span></button>`).join('')}</section>` : ''}
      <div class="lb-dr-foot"><button type="button" class="btn sm" data-dr="move">Move to list</button><button type="button" class="btn sm danger" data-dr="delete">Delete</button></div>`;
  };
  const closeLead = () => { drawer.classList.remove('open'); openId = null; $$('#lb-rows tr.on').forEach((t) => t.classList.remove('on')); setTimeout(() => { if (!openId) drawer.hidden = true; }, 220); };
  $('#lb-dr-x').addEventListener('click', closeLead);
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && openId && !document.querySelector('dialog[open]')) closeLead(); });
  let saveT = null;
  $('#lb-dr-b').addEventListener('input', (e) => {
    const el = e.target.closest('[data-k]'); if (!el) return;
    clearTimeout(saveT); const rid = openId;
    saveT = setTimeout(async () => {
      try { await post(id(U.lead, rid) , { [el.dataset.k]: el.value.trim() }); $('#lb-dr-saved').textContent = 'Saved.'; el.classList.remove('bad'); load(true); }
      catch (err) { $('#lb-dr-saved').textContent = err.message; el.classList.add('bad'); }
    }, 600);
  });
  $('#lb-dr-b').addEventListener('click', async (e) => {
    const go = e.target.closest('[data-golist]'); if (go) { closeLead(); state.f = { list: go.dataset.golist }; state.page = 1; fillForm(); markList(); load(); return; }
    const b = e.target.closest('[data-dr]'); if (!b || !openId) return;
    const one = { ids: [openId] }, rid = openId;
    if (b.dataset.dr === 'delete') { if (!confirm('Delete this saved lead?')) return; try { await post(U.bulk, { action: 'delete', ...one }); closeLead(); load(); loadLists(); toast('Deleted.'); } catch (err) { toast(err.message, true); } return; }
    if (b.dataset.dr === 'pipeline') { try { const j = await post(U.bulk, { action: 'pipeline', ...one }); toast(j.count ? 'Added to the pipeline.' : 'It needs a phone number first.', !j.count); openLead(rid); load(true); } catch (err) { toast(err.message, true); } return; }
    if (b.dataset.dr === 'talk') { await startTalk(rid, b); openLead(rid); return; }
    if (b.dataset.dr === 'move') { state.sel = new Set([rid]); state.all = false; selBar(); $('[data-bulk=move]').click(); }
  });

  // ---- One tap: the AI starts the WhatsApp conversation ----
  const startTalk = async (rid, btn) => {
    if (btn) { if (btn.disabled) return; btn.disabled = true; btn.classList.add('busy'); }
    try {
      const j = await post(id(U.start, rid), {});
      if (btn) { btn.classList.remove('busy'); btn.classList.add('done'); const t = btn.querySelector('span'); if (t) t.textContent = 'Started'; btn.title = j.message; }
      toast(j.message);
      setTimeout(() => load(true), 900);
      return j;
    } catch (err) {
      if (btn) { btn.disabled = false; btn.classList.remove('busy'); }
      toast(err.message, true);
      return null;
    }
  };

  // ---- Scan a visiting card: photo in, lead details out (checked by you before saving) ----
  const scan = $('#lb-scan');
  const scanList = $('#lb-scan-list');
  let scanCards = [];   // {el, data}
  const SCAN_FIELDS = [['name', 'Name'], ['company', 'Business / shop'], ['phone', 'Phone'], ['email', 'Email'], ['city', 'City / area'], ['category', 'Type'], ['address', 'Address'], ['website', 'Website'], ['notes', 'Notes']];
  // Phones send big photos (and iPhones send HEIC): redraw each one as a JPEG about 1600 px wide before sending.
  const shrink = (file) => new Promise((resolve) => {
    const url = URL.createObjectURL(file); const img = new Image();
    img.onload = () => {
      const k = Math.min(1, 1600 / Math.max(img.naturalWidth, img.naturalHeight)); const c = document.createElement('canvas');
      c.width = Math.round(img.naturalWidth * k); c.height = Math.round(img.naturalHeight * k);
      c.getContext('2d').drawImage(img, 0, 0, c.width, c.height); URL.revokeObjectURL(url);
      c.toBlob((b) => resolve({ blob: b || file, preview: c.toDataURL('image/jpeg', 0.6) }), 'image/jpeg', 0.85);
    };
    img.onerror = () => { URL.revokeObjectURL(url); resolve({ blob: file, preview: '' }); };
    img.src = url;
  });
  const cardForm = (c, preview) => {
    const el = document.createElement('div'); el.className = 'lb-scan-card';
    el.innerHTML = `${preview ? `<img class="lb-scan-img" src="${preview}" alt="">` : ''}<div class="lb-scan-fields">
      <div class="lb-scan-top"><label class="lb-c"><input type="checkbox" class="lb-scan-keep" checked> Save this one</label>${c.saved ? '<span class="lb-scan-dupe">This number is already in the Lead Bank</span>' : ''}<span class="grow"></span><button type="button" class="lb-ib lb-scan-x" aria-label="Remove">✕</button></div>
      <div class="lb-two">${SCAN_FIELDS.map(([k, l]) => `<label class="f${k === 'address' || k === 'notes' ? ' wide' : ''}">${l}<input data-k="${k}" value="${esc(c[k] || '')}" maxlength="${k === 'notes' ? 2000 : 300}"${k === 'phone' ? ' inputmode="tel"' : ''}></label>`).join('')}</div></div>`;
    el.querySelector('.lb-scan-x').addEventListener('click', () => { el.remove(); scanCards = scanCards.filter((x) => x.el !== el); scanFoot(); });
    return el;
  };
  const scanFoot = () => { $('#lb-scan-foot').hidden = !scanCards.length; };
  const scanFiles = async (files) => {
    files = Array.from(files || []).filter((f) => /^image\//.test(f.type) || /\.(heic|heif|jpe?g|png|webp)$/i.test(f.name)); if (!files.length) return;
    for (const f of files) {
      const wait = document.createElement('div'); wait.className = 'lb-scan-wait'; wait.innerHTML = '<i class="lb-spin"></i> Reading the card…'; scanList.appendChild(wait);
      const { blob, preview } = await shrink(f);
      const fd = new FormData(); fd.append('photo', blob, 'card.jpg');
      try {
        const r = await fetch(U.scan, { method: 'POST', body: fd, headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' } });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.error || j.message || 'Could not read the photo.');
        wait.remove();
        if (!j.cards.length) { const n = document.createElement('div'); n.className = 'lb-scan-wait bad'; n.textContent = 'No name or number could be read on that photo. Try a sharper, closer photo.'; scanList.appendChild(n); continue; }
        j.cards.forEach((c) => { const el = cardForm(c, preview); scanList.appendChild(el); scanCards.push({ el }); });
      } catch (err) { wait.className = 'lb-scan-wait bad'; wait.textContent = err.message; }
      scanFoot();
    }
  };
  $('#lb-scan-btn')?.addEventListener('click', () => {
    scanList.innerHTML = ''; scanCards = []; scanFoot();
    $('#lb-scan-to').innerHTML = '<option value="">"Visiting cards" list</option>' + state.lists.filter((l) => l.source === 'manual').map((l) => `<option value="${l.id}">${esc(l.name)}</option>`).join('');
    const vc = state.lists.find((l) => l.name === 'Visiting cards'); if (vc) $('#lb-scan-to').value = vc.id;
    scan.showModal();
  });
  $('#lb-scan-file').addEventListener('change', (e) => { scanFiles(e.target.files); e.target.value = ''; });
  const sdrop = $('#lb-scan-drop');
  ['dragover', 'dragenter'].forEach((t) => sdrop.addEventListener(t, (e) => { e.preventDefault(); sdrop.classList.add('over'); }));
  ['dragleave', 'drop'].forEach((t) => sdrop.addEventListener(t, () => sdrop.classList.remove('over')));
  sdrop.addEventListener('drop', (e) => { e.preventDefault(); scanFiles(e.dataTransfer.files); });
  // Drop photos anywhere on the scan window, or anywhere on the Lead Bank page (that opens the scan window).
  const hasImage = (e) => Array.from(e.dataTransfer?.items || []).some((i) => i.kind === 'file' && (/^image\//.test(i.type) || !i.type));
  scan.addEventListener('dragover', (e) => { if (hasImage(e)) { e.preventDefault(); scan.classList.add('over'); } });
  scan.addEventListener('dragleave', (e) => { if (!scan.contains(e.relatedTarget)) scan.classList.remove('over'); });
  scan.addEventListener('drop', (e) => { scan.classList.remove('over'); if (e.defaultPrevented || !e.dataTransfer?.files?.length) return; e.preventDefault(); scanFiles(e.dataTransfer.files); });
  let pageDrag = 0;
  document.addEventListener('dragenter', (e) => { if (!scan.open && hasImage(e) && !document.querySelector('dialog[open]')) { pageDrag++; document.documentElement.classList.add('lb-dropping'); } });
  document.addEventListener('dragleave', () => { if (pageDrag && --pageDrag <= 0) { pageDrag = 0; document.documentElement.classList.remove('lb-dropping'); } });
  document.addEventListener('dragover', (e) => { if (!scan.open && hasImage(e) && !document.querySelector('dialog[open]')) e.preventDefault(); });
  document.addEventListener('drop', (e) => {
    pageDrag = 0; document.documentElement.classList.remove('lb-dropping');
    if (scan.open || document.querySelector('dialog[open]') || !e.dataTransfer?.files?.length) return;
    const imgs = Array.from(e.dataTransfer.files).filter((f) => /^image\//.test(f.type) || /\.(heic|heif|jpe?g|png|webp)$/i.test(f.name)); if (!imgs.length) return;
    e.preventDefault(); $('#lb-scan-btn').click(); scanFiles(imgs);
  });
  scan.addEventListener('paste', (e) => { const f = Array.from(e.clipboardData?.files || []); if (f.length) { e.preventDefault(); scanFiles(f); } });
  const scanSave = async (andStart) => {
    const keep = scanCards.filter((c) => c.el.isConnected && c.el.querySelector('.lb-scan-keep').checked);
    if (!keep.length) { toast('Nothing chosen to save.', true); return; }
    const btns = [$('#lb-scan-save'), $('#lb-scan-start')]; btns.forEach((b) => { b.disabled = true; });
    let listId = Number($('#lb-scan-to').value) || null, saved = 0, started = 0; const errs = [];
    for (const c of keep) {
      const data = Object.fromEntries(Array.from(c.el.querySelectorAll('[data-k]')).map((i) => [i.dataset.k, i.value.trim()]));
      data.notes = [data.notes, 'From a visiting card'].filter(Boolean).join('\n');
      try {
        const j = await post(U.store, { ...data, list_id: listId, list_name: listId ? null : 'Visiting cards' });
        saved++; c.el.classList.add('saved'); c.el.querySelector('.lb-scan-keep').checked = false;
        if (!listId) { await loadLists(); listId = (state.lists.find((l) => l.name === 'Visiting cards') || {}).id || null; }
        if (andStart && j.id && data.phone) { const s2 = await startTalk(j.id, null); if (s2) started++; }
      } catch (err) { errs.push((data.company || data.name || data.phone || 'A card') + ': ' + err.message); }
    }
    btns.forEach((b) => { b.disabled = false; });
    await loadLists(); load();
    if (errs.length) toast(errs.join(' · '), true);
    if (saved) { toast(plural(saved, 'lead') + ' saved' + (andStart ? ', ' + started + ' conversation' + (started === 1 ? '' : 's') + ' started' : '') + '.'); if (!errs.length) scan.close(); }
  };
  $('#lb-scan-save').addEventListener('click', () => scanSave(false));
  $('#lb-scan-start').addEventListener('click', () => scanSave(true));

  // ---- Add one lead ----
  const add = $('#lb-add');
  $('#lb-add-btn')?.addEventListener('click', () => { $('#lb-add-form').reset(); if (state.f.list) $('#lb-add-list').value = state.f.list; add.showModal(); });
  $('#lb-add-go').addEventListener('click', async () => {
    const data = Object.fromEntries(new FormData($('#lb-add-form')).entries());
    data.list_id = Number(data.list_id) || null;
    try { await post(U.store, data); add.close(); toast('Lead saved.'); await loadLists(); load(); } catch (err) { toast(err.message, true); }
  });

  // ---- Import from Excel / CSV (same reader as Find leads) ----
  const imp = $('#lb-imp'); let up = null;
  const impStep = (n) => { [1, 2, 3].forEach((i) => { $('#lb-imp-' + i).hidden = i !== n; }); $('#lb-imp-go').hidden = n !== 2; $('#lb-imp-cancel').textContent = n === 3 ? 'Close' : 'Cancel'; };
  $('#lb-imp-btn')?.addEventListener('click', () => { up = null; $('#lb-file').value = ''; impStep(1); imp.showModal(); });
  const drop = $('#lb-drop');
  $('#lb-file').addEventListener('change', (e) => e.target.files[0] && upload(e.target.files[0]));
  ['dragover', 'dragenter'].forEach((ev) => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.add('over'); }));
  ['dragleave', 'drop'].forEach((ev) => drop.addEventListener(ev, () => drop.classList.remove('over')));
  drop.addEventListener('drop', (e) => { e.preventDefault(); const f = e.dataTransfer.files[0]; if (f) upload(f); });
  async function upload(file) {
    drop.classList.add('busy'); $('b', drop).textContent = 'Reading ' + file.name + '…';
    const fd = new FormData(); fd.append('file', file);
    try {
      const r = await fetch(U.upload, { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' }, body: fd });
      const j = await r.json().catch(() => ({})); if (!r.ok) throw new Error(j.error || j.message || 'Could not read that file.');
      up = j;
      $('#lb-imp-sheet').innerHTML = j.sheets.map((s, i) => `<option value="${i}">${esc(s.name)} (${s.rows} rows)</option>`).join('');
      $('#lb-imp-name').value = file.name.replace(/\.[^.]+$/, '');
      drawMap(); impStep(2);
    } catch (err) { toast(err.message, true); }
    drop.classList.remove('busy'); $('b', drop).textContent = 'Choose a file or drop it here';
  }
  const sheet = () => up.sheets[Number($('#lb-imp-sheet').value) || 0];
  const drawMap = () => {
    const s = sheet();
    $('#lb-imp-intro').textContent = `${up.file}: ${s.rows} rows. Pilot guessed which column is what. Check them, especially Phone.`;
    const opts = (sel) => '<option value="">Not in the sheet</option>' + s.header.map((h, i) => `<option value="${i}" ${String(sel) === String(i) ? 'selected' : ''}>${esc(h || 'Column ' + (i + 1))}</option>`).join('');
    $('#lb-imp-map').innerHTML = Object.entries(FIELDS).map(([k, label]) => `<label class="lb-mapf ${k === 'phone' ? 'req' : ''}"><span>${esc(label)}${k === 'phone' ? ' *' : ''}</span><select data-field="${k}">${opts(s.mapping[k])}</select></label>`).join('');
    preview();
  };
  const preview = () => {
    const s = sheet(); const map = {}; $$('#lb-imp-map select').forEach((x) => { if (x.value !== '') map[x.dataset.field] = Number(x.value); });
    const cols = Object.keys(map); if (!cols.length) { $('#lb-imp-prev').innerHTML = ''; return; }
    const skip = Number($('#lb-imp-skip').value) || 0;
    $('#lb-imp-prev').innerHTML = `<table class="table"><thead><tr>${cols.map((k) => `<th>${esc(FIELDS[k])}</th>`).join('')}</tr></thead><tbody>${s.sample.slice(skip, skip + 4).map((r) => `<tr>${cols.map((k) => `<td>${esc(r[map[k]] ?? '')}</td>`).join('')}</tr>`).join('')}</tbody></table>`;
  };
  $('#lb-imp-sheet').addEventListener('change', drawMap);
  $('#lb-imp-map').addEventListener('change', preview);
  $('#lb-imp-skip').addEventListener('input', preview);
  $('#lb-imp-pipe').addEventListener('change', (e) => { $('#lb-imp-agentrow').hidden = !e.target.checked; });
  $('#lb-imp-name').addEventListener('focus', () => { $('input[name=lb-imp-to][value=new]', imp).checked = true; });
  $('#lb-imp-list').addEventListener('change', () => { $('input[name=lb-imp-to][value=old]', imp).checked = true; });
  $('#lb-imp-go').addEventListener('click', async () => {
    const s = sheet(); const mapping = {}; $$('#lb-imp-map select').forEach((x) => { if (x.value !== '') mapping[x.dataset.field] = Number(x.value); });
    const keep = $('#lb-imp-nophone').checked;
    if (mapping.phone === undefined && !(keep && (mapping.name !== undefined || mapping.company !== undefined))) { toast('Choose which column has the phone numbers, or keep rows without a phone.', true); return; }
    const old = $('input[name=lb-imp-to]:checked', imp).value === 'old';
    const b = $('#lb-imp-go'); b.disabled = true; b.textContent = 'Importing…';
    try {
      const j = await post(U.import, { token: up.token, sheet: s.name, mapping, list_id: old ? Number($('#lb-imp-list').value) || null : null, name: old ? null : $('#lb-imp-name').value.trim(),
        keep_without_phone: keep, bank_dupes: $('#lb-imp-bank').checked, to_pipeline: $('#lb-imp-pipe').checked, agent_id: Number($('#lb-imp-agent').value) || null,
        set_city: $('#lb-imp-city').value.trim() || null, set_category: $('#lb-imp-cat').value.trim() || null, skip_rows: Number($('#lb-imp-skip').value) || 0 });
      const bits = [j.duplicates && `${j.duplicates} repeated in the file`, j.in_bank && `${j.in_bank} already in the Lead Bank`, j.no_phone && !keep && `${j.no_phone} without a phone`].filter(Boolean);
      $('#lb-imp-3').innerHTML = `<div class="lb-done-ico">✓</div><b>${plural(j.added, 'lead')} saved in "${esc(j.list)}"</b>
        ${j.pipeline ? `<p>${plural(j.pipeline, 'lead')} also added to the pipeline.</p>` : ''}${bits.length ? `<p class="muted">Left out: ${esc(bits.join(', '))}.</p>` : ''}
        <div class="row" style="gap:8px;justify-content:center"><button type="button" class="btn sm primary" data-showlist="${j.list_id}">Show them</button><a class="btn sm" href="${esc(U.finder + '?list=' + j.list_id + '&start=1')}">Start talking</a></div>`;
      impStep(3); await loadLists(); state.f = { list: String(j.list_id) }; state.page = 1; fillForm(); markList(); load();
    } catch (err) { toast(err.message, true); }
    b.disabled = false; b.textContent = 'Import';
  });
  $('#lb-imp-3').addEventListener('click', (e) => { if (e.target.closest('[data-showlist]')) imp.close(); });

  // ---- Start ----
  state.f = { ...JSON.parse(root.dataset.filters || '{}'), ...fromUrl() };
  fillForm(); markList();
  loadLists().then(listBar);
  load(true);
})();
