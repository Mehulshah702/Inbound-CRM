/* Sales pipeline: pipelines, search and filter panel, minimized stages, card setup, edit/add a lead, edit a pipeline. */
(function () {
  const $ = (s, r) => (r || document).querySelector(s);
  const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
  const wrap = $('.pipe-wrap'); if (!wrap) return;
  const board = $('.board.pipe');
  const base = wrap.dataset.update;
  const cur = wrap.dataset.currency || 'Rs';
  const PIPE = wrap.dataset.pipe || 'main';
  const DATA = JSON.parse($('#pipes-json').textContent);
  const pipeOf = (k) => DATA.pipes.find((p) => p.key === k) || DATA.pipes[0];
  const money = (v) => cur + ' ' + Math.round(v).toLocaleString('en-IN');
  const esc = (t) => String(t ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  const store = { get(k, d) { try { const v = localStorage.getItem(k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } }, set(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) {} } };
  const fail = async (res) => { let m = 'Could not save. Try again.'; try { const j = await res.json(); m = j.error || j.message || (j.errors && Object.values(j.errors)[0][0]) || m; } catch (e) {} pilot.toast(m, true); };

  // ---- Little menus (pipeline switcher, more, minimized) ----
  const closePops = (except) => $$('.kb-pop').forEach((p) => { if (p !== except && !p.hidden) { p.hidden = true; $(`[data-pop="${p.id}"]`)?.setAttribute('aria-expanded', 'false'); } });
  $$('[data-pop]').forEach((b) => b.addEventListener('click', (e) => {
    e.stopPropagation();
    const pop = document.getElementById(b.dataset.pop); closePops(pop);
    pop.hidden = !pop.hidden; b.setAttribute('aria-expanded', pop.hidden ? 'false' : 'true');
  }));
  document.addEventListener('click', (e) => { if (!e.target.closest('.kb-pop')) closePops(); });

  // ---- Search and filter panel ----
  const panel = $('#kb-panel'), q = $('[data-kb-q]');
  const openPanel = (on) => { panel.hidden = !on; $('[data-kb-filter]')?.classList.toggle('open', on); };
  q?.addEventListener('focus', () => openPanel(true));
  $('[data-kb-filter]')?.addEventListener('click', (e) => { e.stopPropagation(); openPanel(panel.hidden); });
  $('[data-panel-close]', panel)?.addEventListener('click', () => openPanel(false));
  document.addEventListener('mousedown', (e) => { if (!panel.hidden && !e.target.closest('#kb-panel, #kb-search, [data-kb-filter]')) openPanel(false); });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !panel.hidden) openPanel(false); });
  // Typing in the search box and the panel are one search: the panel's Apply carries the words, Enter carries the panel.
  q?.addEventListener('input', () => { panel.elements.q.value = q.value; });
  $('#kb-search')?.addEventListener('submit', (e) => { e.preventDefault(); panel.elements.q.value = q.value; panel.requestSubmit(); });
  panel.addEventListener('submit', () => { $$('input, select', panel).forEach((el) => { if (!el.value && el.name) el.disabled = true; }); });
  $('[data-tagfind]', panel)?.addEventListener('input', (e) => {
    const t = e.target.value.trim().toLowerCase();
    $$('.kb-tag', panel).forEach((l) => { l.hidden = t && !l.textContent.toLowerCase().includes(t); });
  });
  // Saved searches live on this computer.
  const SKEY = 'pilot-saved-searches';
  const drawSaved = () => {
    const box = $('[data-saved]', panel); const list = store.get(SKEY, []);
    box.innerHTML = list.length ? list.map((s, i) => `<span class="kb-saved-row"><a href="${esc(s.url)}">${esc(s.name)}</a><button type="button" data-unsave="${i}" aria-label="Delete saved search">✕</button></span>`).join('') : '<span class="tiny muted">None yet.</span>';
  };
  drawSaved();
  $('[data-save-search]', panel)?.addEventListener('click', () => {
    if (!location.search || location.search === '?') return pilot.toast('Apply some filters first, then save them.', true);
    const name = prompt('Name this search', 'My search'); if (!name) return;
    const list = store.get(SKEY, []); list.push({ name: name.slice(0, 40), url: location.pathname + location.search }); store.set(SKEY, list); drawSaved();
    pilot.toast('Search saved.');
  });
  $('[data-saved]', panel)?.addEventListener('click', (e) => {
    const b = e.target.closest('[data-unsave]'); if (!b) return;
    const list = store.get(SKEY, []); list.splice(Number(b.dataset.unsave), 1); store.set(SKEY, list); drawSaved();
  });

  // ---- Lead cards: what they show, and how tall ----
  const CKEY = 'pilot-card-hide', SZKEY = 'pilot-card-size';
  const applyCards = () => {
    const hide = store.get(CKEY, []);
    if (board) { board.dataset.hide = hide.join(' '); board.dataset.size = store.get(SZKEY, 'cozy'); }
    $$('[data-card-opts] input').forEach((i) => { i.checked = !hide.includes(i.value); });
    $$('[data-card-size] button').forEach((b) => b.classList.toggle('on', b.dataset.v === store.get(SZKEY, 'cozy')));
  };
  applyCards();
  $('[data-card-setup]')?.addEventListener('click', () => { closePops(); $('#card-dlg').showModal(); });
  $('[data-card-opts]')?.addEventListener('change', () => { store.set(CKEY, $$('[data-card-opts] input').filter((i) => !i.checked).map((i) => i.value)); applyCards(); });
  $('[data-card-size]')?.addEventListener('click', (e) => { const b = e.target.closest('[data-v]'); if (b) { store.set(SZKEY, b.dataset.v); applyCards(); } });

  // ---- Minimized stages (per pipeline, on this computer) ----
  const MKEY = 'pilot-min-' + PIPE;
  const minWrap = $('.kb-min-wrap');
  const applyMin = () => {
    if (!board) return;
    const min = store.get(MKEY, []);
    $$('.col', board).forEach((c) => c.classList.toggle('min', min.includes(c.dataset.stage)));
    const cols = $$('.col.min', board);
    if (minWrap) {
      minWrap.hidden = !cols.length;
      $('[data-min-n]', minWrap).textContent = cols.length;
      $('[data-min-list]', minWrap).innerHTML = cols.map((c) => `<button type="button" role="menuitem" data-unmin="${esc(c.dataset.stage)}"><i class="kb-dot" style="background:var(--sc)" data-c="${esc(c.dataset.c)}"></i><span class="grow truncate">${esc(c.dataset.label)}</span><span class="tiny muted num">${c.querySelectorAll('.lead').length}</span></button>`).join('');
    }
  };
  const setMin = (stage, on) => { const m = new Set(store.get(MKEY, [])); on ? m.add(stage) : m.delete(stage); store.set(MKEY, [...m]); applyMin(); };
  applyMin();
  board?.addEventListener('click', (e) => {
    const minB = e.target.closest('[data-col-min]'), openB = e.target.closest('[data-col-open]'), addB = e.target.closest('[data-col-add]');
    if (minB) { e.preventDefault(); setMin(minB.closest('.col').dataset.stage, true); }
    if (openB) { e.preventDefault(); setMin(openB.closest('.col').dataset.stage, false); }
    if (addB) { e.preventDefault(); openNew(addB.closest('.col').dataset.stage); }
  }, true);
  document.addEventListener('click', (e) => {
    const u = e.target.closest('[data-unmin]'); if (u) { setMin(u.dataset.unmin, false); closePops(); }
    if (e.target.closest('[data-expand-all]')) { store.set(MKEY, []); applyMin(); closePops(); }
    if (e.target.closest('[data-min-empty]') && board) { store.set(MKEY, $$('.col', board).filter((c) => !c.querySelector('.lead')).map((c) => c.dataset.stage)); applyMin(); closePops(); }
  });

  // ---- Copy a phone number from a card ----
  wrap.addEventListener('click', (e) => {
    const b = e.target.closest('[data-copy]'); if (!b) return;
    e.preventDefault(); e.stopPropagation();
    navigator.clipboard?.writeText(b.dataset.copy).then(() => pilot.toast('Number copied.'), () => pilot.toast(b.dataset.copy));
  }, true);

  // ---- Column count and value stay right when cards move ----
  const totals = () => board && $$('.col', board).forEach((col) => {
    const cards = $$('.lead:not(.lifted)', col);
    const n = cards.length + (col.querySelector('.lead-slot') ? 1 : 0);
    const sum = cards.reduce((a, c) => a + (parseFloat(c.dataset.value) || 0), 0);
    $$('[data-count]', col).forEach((el) => { el.textContent = n; });
    const nn = $('[data-n]', col); if (nn) nn.textContent = n;
    const s = $('[data-sum]', col); if (s) s.textContent = money(sum);
  });
  if (board) new MutationObserver(() => { clearTimeout(totals.t); totals.t = setTimeout(totals, 60); }).observe(board, { childList: true, subtree: true });

  // ---- Tag editor (chips) ----
  const tagBox = $('[data-tag-edit]'), tagIn = $('[data-tag-input]');
  let tags = [];
  const drawTags = () => { $$('.tag-chip', tagBox).forEach((c) => c.remove()); tags.forEach((t, i) => { const s = document.createElement('span'); s.className = 'tag-chip'; s.innerHTML = `${esc(t)}<button type="button" data-untag="${i}" aria-label="Remove tag ${esc(t)}">✕</button>`; tagBox.insertBefore(s, tagIn); }); };
  const addTag = () => { const v = tagIn.value.replace(/,/g, ' ').trim().slice(0, 30); if (v && !tags.includes(v) && tags.length < 12) tags.push(v); tagIn.value = ''; drawTags(); };
  tagIn?.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ',') { e.preventDefault(); addTag(); } else if (e.key === 'Backspace' && !tagIn.value && tags.length) { tags.pop(); drawTags(); } });
  tagIn?.addEventListener('change', () => { if (tagIn.value) addTag(); });
  tagBox?.addEventListener('click', (e) => { const b = e.target.closest('[data-untag]'); if (b) { tags.splice(Number(b.dataset.untag), 1); drawTags(); } else tagIn.focus(); });

  // ---- Click a card or a row: edit it (dragging is handled by motion.js and swallows its own click) ----
  const dlg = $('#lead-dlg'), form = $('[data-lead-form]');
  const stageSel = $('[data-stage-select]'), pipeSel = $('[data-pipe-select]');
  const fillStages = (pipe, stage) => {
    stageSel.innerHTML = pipeOf(pipe).stages.map((s) => `<option value="${esc(s.key)}">${esc(s.label)}</option>`).join('');
    stageSel.value = pipeOf(pipe).stages.some((s) => s.key === stage) ? stage : 'new';
  };
  pipeSel.addEventListener('change', () => { fillStages(pipeSel.value, stageSel.value); lostRow(); });
  let editing = null;
  const PROFILE = { who: 'Who', need: 'Needs', crop: 'Crop / use', place: 'Place', language: 'Language', tone: 'Style', budget: 'Budget', objections: 'Worries', decision: 'Decides', stage_note: 'Where they are' };
  const openEdit = (card) => {
    editing = card;
    const d = JSON.parse(card.dataset.lead || '{}');
    $('[data-title]', dlg).textContent = d.name || ('+' + (d.phone || ''));
    $('[data-summary]', dlg).textContent = d.summary || '';
    for (const k of ['name', 'city', 'interest', 'value', 'temperature', 'notes', 'lost_reason']) { const el = form.elements[k]; if (el) el.value = d[k] ?? ''; }
    pipeSel.value = d.pipe || PIPE; fillStages(pipeSel.value, d.stage);
    form.elements.phone.value = d.phone ? '+' + d.phone : ''; form.elements.phone.readOnly = true;
    form.elements.assigned_agent_id.value = d.owner || '';
    form.elements.next_followup_at.value = d.next || '';
    form.elements.source.value = d.source || ''; form.elements.customer_type.value = d.ctype || '';
    tags = Array.isArray(d.labels) ? d.labels.slice() : []; tagIn.value = ''; drawTags();
    const chat = $('[data-chat]', dlg); if (d.chat) { chat.href = d.chat; chat.hidden = false; } else chat.hidden = true;
    $$('[data-make]', dlg).forEach((a) => { a.href = (wrap.dataset.accounts || '/accounts') + '?make=' + a.dataset.make + '&lead=' + d.id; });
    const due = $('[data-due]', dlg); if (due) { due.hidden = !(d.due > 0); due.textContent = d.due > 0 ? 'Owes ' + money(d.due) : ''; }
    const p = d.profile || {}, box = $('[data-profile]', dlg);
    const rows = Object.keys(PROFILE).filter((k) => p[k] && String(p[k]).trim() !== '').map((k) => `<div><dt>${PROFILE[k]}</dt><dd>${esc(Array.isArray(p[k]) ? p[k].join(', ') : p[k])}</dd></div>`);
    box.innerHTML = rows.length ? '<b class="small">What the AI understood about this customer</b><dl>' + rows.join('') + '</dl>' : '';
    box.hidden = !rows.length;
    lostRow();
    dlg.showModal();
  };
  wrap.addEventListener('click', (e) => {
    const card = e.target.closest('.lead, tr.kb-row'); if (!card || e.target.closest('button, [data-copy]')) return;
    if (e.target.closest('.kb-sel-col')) return;
    if (selecting || e.metaKey || e.ctrlKey || e.shiftKey) { e.preventDefault(); toggleSel(card); return; }
    e.preventDefault(); openCard(card);
  });
  // A click opens the full lead card; Alt-click keeps the quick edit window.
  const openCard = (card) => { const id = JSON.parse(card.dataset.lead || '{}').id; if (!id) return; if (window.event?.altKey) return openEdit(card); location.href = base + '/' + id; };
  wrap.addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target.matches('tr.kb-row')) openCard(e.target); });
  const lostRow = () => { const r = $('[data-lost-row]', dlg); if (r) r.hidden = stageSel.value !== 'lost'; };
  stageSel.addEventListener('change', lostRow);
  dlg.addEventListener('close', async () => {
    if (dlg.returnValue !== 'save' || !editing) return;
    if (tagIn.value) addTag();
    const id = JSON.parse(editing.dataset.lead).id;
    const body = {};
    for (const k of ['name', 'city', 'interest', 'stage', 'temperature', 'notes', 'assigned_agent_id', 'next_followup_at', 'lost_reason', 'source']) body[k] = form.elements[k].value || null;
    body.customer_type = form.elements.customer_type.value;
    body.value = form.elements.value.value === '' ? null : Number(form.elements.value.value);
    body.pipe = pipeSel.value; body.labels = tags;
    const res = await pilot.post(base + '/' + id, body);
    if (!res.ok) return fail(res);
    pilot.toast(body.pipe !== PIPE ? 'Lead moved to ' + pipeOf(body.pipe).name + '.' : 'Lead saved.');
    setTimeout(() => location.reload(), 350);
  });

  // ---- Add a lead (also from a stage's + button) ----
  const ndlg = $('#new-lead-dlg'), nform = $('[data-new-form]');
  const openNew = (stage) => { nform.reset(); nform.elements.pipe.value = PIPE; if (stage) nform.elements.stage.value = stage; ndlg.showModal(); nform.elements.name.focus(); };
  $('[data-new-lead]')?.addEventListener('click', () => openNew());
  ndlg?.addEventListener('close', async () => {
    if (ndlg.returnValue !== 'save') return;
    const body = Object.fromEntries(new FormData(nform).entries());
    if (!body.phone) return;
    body.labels = (body.labels || '').split(',').map((t) => t.trim()).filter(Boolean);
    const res = await pilot.post(base, body);
    if (!res.ok) return fail(res);
    pilot.toast('Lead added.');
    setTimeout(() => location.reload(), 350);
  });

  // ---- Select leads and act on many at once ----
  let selecting = false;
  const sel = new Set();
  const bulk = $('#kb-bulk');
  const drawSel = () => {
    $$('.lead[data-id], tr.kb-row').forEach((c) => { const on = sel.has(c.dataset.id); c.classList.toggle('picked', on); const cb = c.querySelector('.kb-sel'); if (cb) cb.checked = on; });
    $('[data-bulk-n]', bulk).textContent = sel.size;
    bulk.hidden = !(selecting || sel.size);
    if (board) board.classList.toggle('selecting', selecting || sel.size > 0);
  };
  function toggleSel(card) { const id = card.dataset.id; if (!id) return; sel.has(id) ? sel.delete(id) : sel.add(id); drawSel(); }
  $('[data-select-mode]')?.addEventListener('click', () => { closePops(); selecting = true; drawSel(); pilot.toast('Click leads to select them. Shift-click also works any time.'); });
  wrap.addEventListener('change', (e) => {
    if (e.target.matches('.kb-sel')) { e.target.checked ? sel.add(e.target.value) : sel.delete(e.target.value); drawSel(); }
    if (e.target.matches('[data-sel-all]')) { $$('.kb-sel').forEach((c) => (e.target.checked ? sel.add(c.value) : sel.delete(c.value))); drawSel(); }
  });
  const runBulk = async (action, value) => {
    if (!sel.size) return pilot.toast('Select some leads first.', true);
    const res = await pilot.post(bulk.dataset.url, { ids: [...sel].map(Number), action, value });
    if (!res.ok) return fail(res);
    const j = await res.json();
    pilot.toast(j.changed + ' lead' + (j.changed === 1 ? '' : 's') + (action === 'remove' ? ' deleted.' : ' updated.'));
    setTimeout(() => location.reload(), 400);
  };
  // Dropdown menus in the bulk bar (open upwards; one at a time)
  const ddClose = () => $$('.kbb-menu', bulk).forEach((m) => { m.hidden = true; m.previousElementSibling.setAttribute('aria-expanded', 'false'); });
  $$('[data-dd]', bulk).forEach((b) => b.addEventListener('click', (e) => {
    e.stopPropagation(); const m = b.nextElementSibling, open = m.hidden; ddClose();
    if (open) { m.hidden = false; b.setAttribute('aria-expanded', 'true'); (m.querySelector('input') || m.querySelector('button'))?.focus(); }
  }));
  document.addEventListener('click', (e) => { if (!e.target.closest('.kbb-dd')) ddClose(); });
  bulk.addEventListener('keydown', (e) => { if (e.key === 'Escape') ddClose(); });
  bulk.addEventListener('click', (e) => {
    const it = e.target.closest('[data-act]'); if (!it) return;
    ddClose();
    if (it.dataset.act === 'remove' && !confirm('Delete ' + sel.size + ' lead' + (sel.size === 1 ? '' : 's') + '? Their WhatsApp chats stay in Chats. This cannot be undone.')) return;
    if (it.dataset.act === 'stage' && ['won', 'lost'].includes(it.dataset.v) && sel.size > 5 && !confirm('Mark ' + sel.size + ' leads as ' + it.dataset.v + '?')) return;
    runBulk(it.dataset.act, it.dataset.v);
  });
  const bulkTag = $('#kbb-tag', bulk);
  $$('[data-tag-act]', bulk).forEach((b) => b.addEventListener('click', () => { const t = bulkTag.value.trim(); if (!t) return bulkTag.focus(); ddClose(); runBulk(b.dataset.tagAct, t); }));
  bulkTag?.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); $('[data-tag-act=tag]', bulk).click(); } });
  $('[data-export-sel]', bulk)?.addEventListener('click', () => { ddClose(); if (!sel.size) return; location.href = bulk.dataset.export + '?ids=' + [...sel].join(','); });
  $('[data-bulk-all]', bulk)?.addEventListener('click', () => { $$('.lead[data-id], tr.kb-row').forEach((c) => { if (c.offsetParent !== null) sel.add(c.dataset.id); }); drawSel(); });
  $('[data-bulk-cancel]', bulk)?.addEventListener('click', () => { selecting = false; sel.clear(); drawSel(); });
  // ---- Start AI on the chosen leads ----
  const sai = document.getElementById('sai-dlg');
  if (sai) {
    $('[data-start-ai]', bulk)?.addEventListener('click', () => {
      ddClose(); if (!sel.size) return pilot.toast('Select some leads first.', true);
      $('[data-sai-n]', sai).textContent = sel.size; sai.showModal(); setTimeout(() => $('#sai-goal', sai).focus(), 50);
    });
    $$('[data-g]', sai).forEach((b) => b.addEventListener('click', () => { $('#sai-goal', sai).value = b.dataset.g; $$('[data-g]', sai).forEach((x) => x.classList.toggle('on', x === b)); }));
    $('#sai-go', sai).addEventListener('click', async (e) => {
      const btn = e.currentTarget; btn.disabled = true;
      try {
        const r = await pilot.post(sai.dataset.url, { ids: [...sel].map(Number), agent_id: Number($('#sai-agent', sai).value) || null, channel_id: Number($('#sai-channel', sai).value) || null,
          goal: $('#sai-goal', sai).value.trim(), gap: Number($('#sai-gap', sai).value) || 180 });
        const j = await r.json().catch(() => ({})); if (!r.ok) throw new Error(j.message || j.error || 'Could not start.');
        sai.close(); pilot.toast(`AI picks up ${j.queued} chat${j.queued === 1 ? '' : 's'}. ${j.note}`);
        selecting = false; sel.clear(); drawSel(); setTimeout(() => location.reload(), 1600);
      } catch (err) { pilot.toast(err.message, true); }
      btn.disabled = false;
    });
  }

  // ---- Automate ----
  const adlg = $('#auto-dlg');
  if (adlg) {
    const RULES = JSON.parse($('#rules-json').textContent || '[]');
    const af = $('[data-auto-form]', adlg);
    const stageName = (k) => (pipeOf(PIPE).stages.find((s) => s.key === k) || { label: k }).label;
    const actLabel = (r) => {
      const v = r.value || '';
      return { message: 'Send: “' + v.slice(0, 70) + (v.length > 70 ? '…' : '') + '”', ai_message: 'AI message: ' + v.slice(0, 70), file: 'Send file: ' + ((af.elements.v_file.querySelector(`option[value="${v}"]`) || {}).textContent || 'file'),
        move: 'Move to ' + stageName(v), temperature: 'Set ' + v, tag: 'Tag “' + v + '”', assign: 'Give to ' + ((af.elements.v_assign.querySelector(`option[value="${v}"]`) || {}).textContent || 'person'),
        handoff: 'Hand to a person', followup: 'Follow up in ' + v + ' day(s)', notify: 'Tell me on WhatsApp' }[r.action] || r.action;
    };
    const when = (r) => r.trigger === 'enter' ? 'When a lead enters' : r.trigger === 'stay' ? 'After ' + r.days + ' day(s) in this stage' : 'No reply for ' + r.days + ' day(s)';
    const drawRules = () => {
      const box = $('[data-auto-list]', adlg);
      const by = {}; RULES.forEach((r) => (by[r.stage] = by[r.stage] || []).push(r));
      box.innerHTML = pipeOf(PIPE).stages.filter((s) => by[s.key]).map((s) => `<div class="auto-stage" data-c="${esc(s.color)}"><h4><i class="dot"></i>${esc(s.label)}</h4>${by[s.key].map((r) => `
        <div class="auto-rule ${r.is_active ? '' : 'off'}"><span class="grow"><b>${esc(when(r))}</b> → ${esc(actLabel(r))}${r.runs ? ` <span class="tiny muted">· done ${r.runs}×</span>` : ''}</span>
        <label class="switch sm" title="On / off"><input type="checkbox" data-toggle="${r.id}" ${r.is_active ? 'checked' : ''}><i></i></label>
        <button type="button" class="btn icon sm" data-edit-rule="${r.id}" aria-label="Edit">✎</button><button type="button" class="btn icon sm danger" data-del-rule="${r.id}" aria-label="Delete">✕</button></div>`).join('')}</div>`).join('')
        || '<p class="small muted" style="margin:0">No automatic actions yet. Add the first one below — for example: when a lead enters “Price shared”, send the price list file; if there is no reply for 2 days, AI follows up; after 15 days, move to Lost.</p>';
    };
    const showV = () => {
      const a = af.elements.action.value;
      $$('[data-v]', af).forEach((el) => { el.hidden = !el.dataset.v.split(' ').includes(a); });
      $('[data-days]', af).hidden = af.elements.trigger.value === 'enter';
    };
    const valOf = () => { const a = af.elements.action.value; const el = af.elements['v_' + (a === 'handoff' ? 'assign' : a)]; return el ? el.value : ''; };
    const resetForm = () => { af.reset(); af.elements.id.value = ''; $('[data-auto-save]', af).textContent = 'Add rule'; showV(); };
    af.elements.action.addEventListener('change', showV); af.elements.trigger.addEventListener('change', showV);
    $('[data-auto-reset]', af).addEventListener('click', resetForm);
    const saveRule = async (r) => {
      const res = await pilot.post(adlg.dataset.save, r);
      if (!res.ok) { fail(res); return null; }
      const j = await res.json(); const i = RULES.findIndex((x) => x.id === j.rule.id);
      if (i >= 0) RULES[i] = j.rule; else RULES.push(j.rule);
      drawRules(); return j.rule;
    };
    af.addEventListener('submit', async (e) => {
      e.preventDefault();
      const r = { id: af.elements.id.value || null, pipeline: PIPE, stage: af.elements.stage.value, trigger: af.elements.trigger.value, days: af.elements.trigger.value === 'enter' ? 0 : Number(af.elements.days.value || 0), action: af.elements.action.value, value: valOf(), is_active: true };
      if (await saveRule(r)) { pilot.toast(r.id ? 'Rule saved.' : 'Rule added.'); resetForm(); }
    });
    $('[data-auto-list]', adlg).addEventListener('click', async (e) => {
      const ed = e.target.closest('[data-edit-rule]'), del = e.target.closest('[data-del-rule]');
      if (ed) {
        const r = RULES.find((x) => String(x.id) === ed.dataset.editRule);
        af.elements.id.value = r.id; af.elements.stage.value = r.stage; af.elements.trigger.value = r.trigger; af.elements.days.value = r.days || 3; af.elements.action.value = r.action;
        const el = af.elements['v_' + (r.action === 'handoff' ? 'assign' : r.action)]; if (el) el.value = r.value || '';
        $('[data-auto-save]', af).textContent = 'Save rule'; showV(); af.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
      }
      if (del && confirm('Delete this rule?')) {
        const res = await pilot.post(adlg.dataset.del + '/' + del.dataset.delRule + '/delete', {});
        if (!res.ok) return fail(res);
        RULES.splice(RULES.findIndex((x) => String(x.id) === del.dataset.delRule), 1); drawRules();
      }
    });
    $('[data-auto-list]', adlg).addEventListener('change', (e) => {
      const t = e.target.closest('[data-toggle]'); if (!t) return;
      const r = RULES.find((x) => String(x.id) === t.dataset.toggle);
      saveRule({ ...r, pipeline: PIPE, is_active: t.checked });
    });
    $$('[data-close]', adlg).forEach((b) => b.addEventListener('click', () => { adlg.close(); location.reload(); }));
    $('[data-automate]')?.addEventListener('click', () => { drawRules(); resetForm(); adlg.showModal(); });
    if (location.hash === '#automate') { history.replaceState(null, '', location.pathname + location.search); drawRules(); resetForm(); adlg.showModal(); }
  }

  // ---- Duplicates ----
  const ddlg = $('#dupe-dlg');
  $('[data-dupes]')?.addEventListener('click', async () => {
    closePops(); ddlg.showModal();
    const box = $('[data-dupe-list]', ddlg); box.innerHTML = '<p class="muted">Looking…</p>';
    const res = await pilot.get(ddlg.dataset.list); const j = await res.json();
    box.innerHTML = j.groups.length ? j.groups.map((g, gi) => `<div class="dupe-group card" data-g="${gi}"><div class="row between"><b>${esc(g.reason)}</b><button type="button" class="btn sm primary" data-merge-g="${gi}">Merge into the picked one</button></div>
      ${g.leads.map((l, i) => `<label class="dupe-row"><input type="radio" name="keep${gi}" value="${l.id}" ${i === 0 ? 'checked' : ''}><span class="grow"><b>${esc(l.name)}</b> <span class="muted">${esc(l.phone)}${l.city ? ' · ' + esc(l.city) : ''}</span><br><span class="tiny muted">${esc(l.pipeline)} · ${esc(l.stage)} · added ${esc(l.created)}${l.value ? ' · ' + money(l.value) : ''}${l.interest ? ' · ' + esc(l.interest) : ''}</span></span></label>`).join('')}</div>`).join('')
      : '<p class="muted">No duplicates found.</p>';
    box.onclick = async (e) => {
      const b = e.target.closest('[data-merge-g]'); if (!b) return;
      const g = j.groups[b.dataset.mergeG]; const keep = Number($(`input[name="keep${b.dataset.mergeG}"]:checked`, box).value);
      if (!confirm('Merge ' + (g.leads.length - 1) + ' lead(s) into the one you picked?')) return;
      const r = await pilot.post(ddlg.dataset.merge, { keep, merge: g.leads.map((l) => l.id) });
      if (!r.ok) return fail(r);
      b.closest('.dupe-group').remove(); pilot.toast('Merged.');
    };
  });
  $$('[data-close]', ddlg).forEach((b) => b.addEventListener('click', () => { ddlg.close(); location.reload(); }));

  // ---- Quick peek: hover a card for a moment ----
  let peekEl = null, peekT = null, peekFor = null;
  const peekCache = {};
  const hidePeek = () => { clearTimeout(peekT); peekFor = null; if (peekEl) peekEl.hidden = true; };
  const showPeek = async (card) => {
    const url = card.dataset.peek; if (!url) return;
    peekFor = card;
    const d = peekCache[url] || (peekCache[url] = await pilot.get(url).then((r) => r.json()).catch(() => null));
    if (!d || peekFor !== card || document.body.classList.contains('dragging-lead')) return;
    if (!peekEl) { peekEl = document.createElement('div'); peekEl.className = 'peek card'; peekEl.setAttribute('role', 'tooltip'); document.body.appendChild(peekEl); peekEl.addEventListener('mouseleave', hidePeek); }
    peekEl.innerHTML = `<div class="peek-h"><span class="orb sm" style="--c:#7aa7ff">${esc((d.name || '#').charAt(0).toUpperCase())}</span><div class="grow"><b>${esc(d.name)}</b><div class="tiny muted">${d.phone ? '+' + esc(d.phone) : ''}${d.city ? ' · ' + esc(d.city) : ''} · ${esc(d.stage)}</div></div></div>
      ${d.next ? `<div class="lead-next"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg>${esc(d.next)}</div>` : ''}
      <div class="peek-row">${d.interest ? `<span class="chip">${esc(d.interest)}</span>` : ''}${d.value ? `<span class="chip">${esc(d.value)}</span>` : ''}${d.owes ? `<span class="chip amber">Owes ${esc(d.owes)}</span>` : ''}${(d.pis || []).map((p) => `<span class="chip sky">${esc(p.number)} · ${esc(p.total)}${p.sent ? ' · sent' : ''}</span>`).join('')}</div>
      ${d.msgs && d.msgs.length ? `<div class="peek-msgs">${d.msgs.map((m) => `<div class="peek-msg ${m.dir}">${esc(m.text)}<small>${esc(m.at)} ago</small></div>`).join('')}</div>` : '<div class="tiny muted">No messages yet.</div>'}
      <div class="peek-acts">${d.chat ? `<a class="btn sm" href="${esc(d.chat)}">Chat</a>` : ''}${d.pi ? `<a class="btn sm" href="${esc(d.pi)}">Make PI</a>` : ''}${d.phone ? `<a class="btn sm" href="tel:+${esc(d.phone)}">Call</a>` : ''}</div>`;
    const r = card.getBoundingClientRect(), w = 320;
    let x = r.right + 10; if (x + w > innerWidth - 10) x = Math.max(10, r.left - w - 10);
    peekEl.style.left = x + 'px'; peekEl.style.top = Math.min(Math.max(10, r.top), innerHeight - 340) + 'px';
    peekEl.hidden = false;
  };
  if (board && matchMedia('(hover: hover)').matches) {
    board.addEventListener('mouseover', (e) => {
      const card = e.target.closest('.lead[data-peek]'); if (!card || card === peekFor || selecting) return;
      clearTimeout(peekT); peekT = setTimeout(() => showPeek(card), 650);
    });
    board.addEventListener('mouseout', (e) => {
      const card = e.target.closest('.lead[data-peek]'); if (!card || card.contains(e.relatedTarget)) return;
      clearTimeout(peekT); setTimeout(() => { if (peekEl && !peekEl.matches(':hover')) hidePeek(); }, 180);
    });
    board.addEventListener('pointerdown', hidePeek);
    addEventListener('scroll', hidePeek, true);
  }

  // ---- Drop a lead on Accounts in the menu: make a PI for it ----
  document.addEventListener('pilot:lead-drop', (e) => {
    const card = e.detail.card, z = e.detail.target;
    const d = JSON.parse(card.dataset.lead || '{}');
    if (z.dataset.dropLead === 'pi' && d.id) { pilot.toast('Opening a PI for ' + (d.name || 'this lead') + '…'); location.href = (wrap.dataset.accounts || '/accounts') + '?make=pi&lead=' + d.id; }
  });

  // ---- Card menu (⋯): open, quick edit, won, lost, delete ----
  let menu = null;
  const closeMenu = () => { menu?.remove(); menu = null; };
  const CSRF = document.querySelector('meta[name=csrf-token]')?.content || '';
  wrap.addEventListener('click', (e) => {
    const b = e.target.closest('[data-lead-menu]'); if (!b) return;
    e.preventDefault(); e.stopPropagation();
    if (menu && menu.dataset.for === b.closest('.lead').dataset.id) return closeMenu();
    closeMenu();
    const card = b.closest('.lead'), d = JSON.parse(card.dataset.lead || '{}');
    menu = document.createElement('div'); menu.className = 'lead-menu'; menu.setAttribute('role', 'menu'); menu.dataset.for = card.dataset.id;
    menu.innerHTML = `<button type="button" role="menuitem" data-m="open">Open lead card</button><button type="button" role="menuitem" data-m="edit">Quick edit</button>`
      + (d.chat ? `<a role="menuitem" href="${esc(d.chat)}">Open chat</a>` : '')
      + `<hr><button type="button" role="menuitem" data-m="won">Mark as won</button><button type="button" role="menuitem" data-m="lost">Mark as lost</button><hr><button type="button" role="menuitem" class="danger" data-m="delete">Delete lead</button>`;
    document.body.appendChild(menu);
    const r = b.getBoundingClientRect(), mw = menu.offsetWidth, mh = menu.offsetHeight;
    menu.style.left = Math.min(innerWidth - mw - 8, Math.max(8, r.right - mw)) + 'px';
    menu.style.top = (r.bottom + mh + 8 > innerHeight ? r.top - mh - 6 : r.bottom + 6) + 'px';
    menu.querySelector('button').focus();
    menu.addEventListener('click', async (ev) => {
      const m = ev.target.closest('[data-m]')?.dataset.m; if (!m) return;
      closeMenu();
      if (m === 'open') location.href = base + '/' + d.id;
      else if (m === 'edit') openEdit(card);
      else if (m === 'won' || m === 'lost') {
        const res = await pilot.post(card.dataset.move, { stage: m });
        if (!res.ok) return pilot.toast('Could not move the lead.', true);
        const col = board && $(`.col[data-stage="${m}"] .cards`, board);
        if (col) { (window.pilotMotion?.flip ? (f) => pilotMotion.flip($$('.lead', board), f) : (f) => f())(() => col.prepend(card)); totals(); }
        pilot.toast((d.name || 'Lead') + ' marked as ' + m + '.');
      } else if (m === 'delete') deleteLead(card, d);
    });
  });
  document.addEventListener('click', (e) => { if (menu && !e.target.closest('.lead-menu')) closeMenu(); });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeMenu(); });
  addEventListener('scroll', closeMenu, true);

  // Delete with 8 seconds to undo: the card leaves at once, the server is told when the time runs out.
  const pendingDel = new Map();
  const sendDelete = (id, beacon) => {
    const url = base + '/' + id + '/delete';
    if (beacon && navigator.sendBeacon) { const f = new FormData(); f.append('_token', CSRF); return navigator.sendBeacon(url, f); }
    return pilot.post(url, {});
  };
  const deleteLead = (card, d) => {
    const home = { parent: card.parentElement, next: card.nextElementSibling };
    card.style.height = card.offsetHeight + 'px'; card.classList.add('leaving');
    requestAnimationFrame(() => { card.style.height = '0px'; });
    setTimeout(() => { card.remove(); totals(); }, 260);
    undoBar?.remove();
    undoBar = document.createElement('div'); undoBar.className = 'undo-bar'; undoBar.setAttribute('role', 'status');
    undoBar.innerHTML = '<span></span><button type="button">Undo</button><i></i>';
    undoBar.classList.add('d8'); undoBar.querySelector('span').textContent = (d.name || 'Lead') + ' deleted. The chat stays in Chats.';
    document.body.appendChild(undoBar);
    const bar = undoBar;
    const t = setTimeout(async () => { bar.remove(); pendingDel.delete(d.id); const res = await sendDelete(d.id); if (res && !res.ok) pilot.toast('Could not delete. Reload and try again.', true); }, 8000);
    pendingDel.set(d.id, t);
    bar.querySelector('button').addEventListener('click', () => {
      clearTimeout(t); pendingDel.delete(d.id); bar.remove();
      card.classList.remove('leaving'); card.style.height = '';
      home.parent.insertBefore(card, home.next && home.next.isConnected ? home.next : null); totals();
      pilot.toast((d.name || 'Lead') + ' is back.');
    });
  };
  addEventListener('pagehide', () => { pendingDel.forEach((t, id) => { clearTimeout(t); sendDelete(id, true); }); pendingDel.clear(); });

  // ---- Undo a move for 10 seconds ----
  let undoBar = null;
  document.addEventListener('pilot:lead-moved', (e) => {
    const { card, from, fromCol, to } = e.detail;
    undoBar?.remove();
    const name = JSON.parse(card.dataset.lead || '{}').name || 'Lead';
    const label = (k) => (pipeOf(PIPE).stages.find((s) => s.key === k) || { label: k }).label;
    undoBar = document.createElement('div'); undoBar.className = 'undo-bar'; undoBar.setAttribute('role', 'status');
    undoBar.innerHTML = '<span></span><button type="button">Undo</button><i></i>';
    undoBar.querySelector('span').textContent = name + ' moved to ' + label(to);
    document.body.appendChild(undoBar);
    const bar = undoBar; const t = setTimeout(() => bar.remove(), 10000);
    bar.querySelector('button').addEventListener('click', async () => {
      clearTimeout(t); bar.remove();
      const res = await pilot.post(card.dataset.move, { stage: from });
      if (!res.ok) return pilot.toast('Could not undo.', true);
      const box = fromCol.querySelector('.cards');
      (window.pilotMotion?.flip ? (f) => pilotMotion.flip($$('.lead', board), f) : (f) => f())(() => box.prepend(card));
      pilot.toast(name + ' is back in ' + label(from) + '.');
    });
  });

  // ---- Edit a pipeline, or make a new one ----
  const sdlg = $('#stages-dlg'); if (!sdlg) return;
  const list = $('[data-stage-list]', sdlg);
  const COLORS = ['sky', 'indigo', 'violet', 'amber', 'orange', 'teal', 'mint', 'rose', 'gray'];
  const NAMES = { sky: 'Sky', indigo: 'Indigo', violet: 'Violet', amber: 'Amber', orange: 'Orange', teal: 'Teal', mint: 'Green', rose: 'Red', gray: 'Grey' };
  const SYSTEM = ['new', 'engaged', 'qualified', 'order_pending', 'won', 'lost'];
  let editPipe = PIPE;
  const row = (s) => {
    const fixed = s.key === 'won' || s.key === 'lost';
    const el = document.createElement('div');
    el.className = 'stage-row'; el.dataset.key = s.key || ''; el.dataset.c = s.color || 'gray'; if (fixed) el.dataset.fixed = '1';
    el.innerHTML = `
      <div class="stage-move">${fixed ? '' : '<button type="button" class="btn icon sm" data-up aria-label="Move up">▲</button><button type="button" class="btn icon sm" data-down aria-label="Move down">▼</button>'}</div>
      <label class="stage-color" title="Colour"><i class="dot"></i><select data-color aria-label="Colour">${COLORS.map((c) => `<option value="${c}" ${c === (s.color || 'gray') ? 'selected' : ''}>${NAMES[c]}</option>`).join('')}</select></label>
      <input data-label value="${esc(s.label)}" maxlength="40" required aria-label="Stage name" placeholder="Stage name">
      <input data-meaning value="${esc(s.meaning)}" maxlength="200" aria-label="What it means" placeholder="What it means (the AI reads this)">
      ${SYSTEM.includes(s.key) ? '<span class="tiny muted stage-lock" title="Built-in stage">Built-in</span>' : '<button type="button" class="btn icon sm danger" data-del aria-label="Remove stage">✕</button>'}`;
    return el;
  };
  const openPipe = (key) => {
    closePops();
    editPipe = key;
    const isNew = key === 'new', p = isNew ? null : pipeOf(key);
    $('[data-stages-title]', sdlg).textContent = isNew ? 'New pipeline' : 'Edit pipeline';
    $('[data-pipe-name]', sdlg).value = isNew ? '' : p.name;
    $('[data-delete-pipe]', sdlg).hidden = isNew || key === 'main';
    list.innerHTML = '';
    (isNew ? DATA.default : p.stages).forEach((s) => list.appendChild(row(s)));
    sdlg.showModal();
    if (isNew) $('[data-pipe-name]', sdlg).focus();
  };
  $$('[data-edit-pipe]').forEach((b) => b.addEventListener('click', () => openPipe(b.dataset.editPipe)));
  $$('[data-close]', sdlg).forEach((b) => b.addEventListener('click', () => sdlg.close()));
  $('[data-add-stage]', sdlg).addEventListener('click', () => {
    const r = row({ key: '', label: '', color: 'teal', meaning: '' });
    list.insertBefore(r, list.querySelector('[data-fixed]'));
    r.querySelector('[data-label]').focus();
  });
  list.addEventListener('change', (e) => { if (e.target.matches('[data-color]')) e.target.closest('.stage-row').dataset.c = e.target.value; });
  list.addEventListener('click', (e) => {
    const r = e.target.closest('.stage-row'); if (!r) return;
    const swap = (a, b) => (window.pilotMotion?.flip ? pilotMotion.flip($$('.stage-row', list), () => list.insertBefore(a, b)) : list.insertBefore(a, b));
    if (e.target.closest('[data-up]')) { const p = r.previousElementSibling; if (p) swap(r, p); }
    if (e.target.closest('[data-down]')) { const n = r.nextElementSibling; if (n && !n.dataset.fixed) swap(n, r); }
    if (e.target.closest('[data-del]')) {
      const col = editPipe === PIPE && board ? board.querySelector(`.col[data-stage="${r.dataset.key}"]`) : null;
      const n = col ? col.querySelectorAll('.lead').length : 0;
      if (n && !confirm(`${n} lead${n > 1 ? 's are' : ' is'} in this stage. They will move to the stage before it. Remove the stage?`)) return;
      r.remove();
    }
  });
  $('[data-save-stages]', sdlg).addEventListener('click', async () => {
    const stages = $$('.stage-row', list).map((r) => ({ key: r.dataset.key || null, label: r.querySelector('[data-label]').value.trim(), color: r.querySelector('[data-color]').value, meaning: r.querySelector('[data-meaning]').value.trim() }));
    const name = $('[data-pipe-name]', sdlg).value.trim();
    if (editPipe === 'new' && !name) return pilot.toast('Give the pipeline a name.', true);
    if (stages.some((s) => !s.label)) return pilot.toast('Every stage needs a name.', true);
    const res = await pilot.post(sdlg.dataset.saveUrl, { pipe: editPipe, name, stages });
    if (!res.ok) return fail(res);
    const j = await res.json();
    sdlg.close();
    pilot.toast((editPipe === 'new' ? 'Pipeline created.' : 'Pipeline saved.') + (j.moved ? ` ${j.moved} lead${j.moved > 1 ? 's' : ''} moved.` : ''));
    setTimeout(() => { location.href = base + (j.pipe && j.pipe !== 'main' ? '?p=' + encodeURIComponent(j.pipe) : ''); }, 400);
  });
  $('[data-delete-pipe]', sdlg).addEventListener('click', async () => {
    const p = pipeOf(editPipe);
    if (!confirm(`Remove the "${p.name}" pipeline? Its leads move back to ${DATA.pipes[0].name}.`)) return;
    const res = await pilot.post(sdlg.dataset.deleteUrl, { pipe: editPipe });
    if (!res.ok) return fail(res);
    const j = await res.json();
    pilot.toast('Pipeline removed.' + (j.moved ? ` ${j.moved} lead${j.moved > 1 ? 's' : ''} moved back.` : ''));
    setTimeout(() => { location.href = base; }, 400);
  });
})();
