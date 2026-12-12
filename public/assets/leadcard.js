// Full lead card: fields save themselves; stage bar moves the lead; one box sends WhatsApp, adds a note or sets a task;
// the timeline filters and searches; owners can customize which fields show.
(function () {
  const root = document.getElementById('lc'); if (!root) return;
  const $ = (s, el = document) => el.querySelector(s), $$ = (s, el = document) => [...el.querySelectorAll(s)];
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
  const STAGES = JSON.parse($('#lc-stages').textContent);
  const savedEl = $('[data-saved]', root);
  let savedT;
  const flash = (text, bad) => { savedEl.textContent = text; savedEl.classList.toggle('bad', !!bad); savedEl.classList.add('show'); clearTimeout(savedT); savedT = setTimeout(() => savedEl.classList.remove('show'), 1800); };
  const err = async (res, fallback) => { const j = await res.json().catch(() => ({})); return j.error || j.message || fallback; };
  const post = async (url, body, okText = 'Saved') => {
    flash('Saving…');
    const res = await pilot.post(url, body);
    if (!res.ok) { flash(await err(res, 'Could not save.'), true); return null; }
    flash(okText); return res;
  };
  const save = (body) => post(root.dataset.update, body);

  // ---- Built-in fields ----
  root.addEventListener('change', (e) => {
    const cf = e.target.closest('[data-cf]');
    if (cf) {
      const v = cf.type === 'checkbox' ? (cf.checked ? '1' : '') : cf.value;
      if (cf.type === 'checkbox') cf.nextElementSibling.textContent = cf.checked ? 'Yes' : 'No';
      post(root.dataset.custom, { key: cf.dataset.cf, value: v }); return;
    }
    const el = e.target.closest('[data-f]'); if (!el || el.dataset.f === 'pipe') return;
    let v = el.value;
    if (el.dataset.f === 'value') v = v === '' ? null : Number(v);
    else if (el.dataset.f !== 'customer_type') v = v === '' ? null : v;
    if (el.dataset.f === 'name') document.title = (el.value || 'Lead') + ' · Pilot';
    save({ [el.dataset.f]: v });
  });
  $('.lc-name', root).addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); e.target.blur(); } });
  $$('[data-seg] button', root).forEach((b) => b.addEventListener('click', () => {
    const seg = b.closest('[data-seg]'); $$('button', seg).forEach((x) => x.classList.toggle('on', x === b));
    save({ [seg.dataset.seg]: b.dataset.v });
  }));
  $$('[data-fu]', root).forEach((b) => b.addEventListener('click', () => { const i = $('[data-f=next_followup_at]', root); i.value = b.dataset.fu; i.dispatchEvent(new Event('change', { bubbles: true })); }));

  // Tags
  const tagBox = $('[data-tags]', root), tagIn = $('[data-tag-input]', root);
  if (tagBox) {
    const tags = () => $$('.tag-chip', tagBox).map((c) => c.firstChild.textContent.trim());
    const addTag = () => {
      const v = tagIn.value.replace(/,/g, ' ').trim().slice(0, 30); tagIn.value = '';
      if (!v || tags().includes(v) || tags().length >= 12) return;
      const s = document.createElement('span'); s.className = 'tag-chip'; s.innerHTML = `${esc(v)}<button type="button" data-untag aria-label="Remove tag ${esc(v)}">✕</button>`;
      tagBox.insertBefore(s, tagIn); save({ labels: tags() });
    };
    tagIn.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ',') { e.preventDefault(); addTag(); } });
    tagIn.addEventListener('change', (e) => { e.stopPropagation(); if (tagIn.value) addTag(); });
    tagBox.addEventListener('click', (e) => { const b = e.target.closest('[data-untag]'); if (b) { b.parentElement.remove(); save({ labels: tags() }); } else tagIn.focus(); });
  }

  // Tabs, copy
  $$('.lc-tabs button', root).forEach((b) => b.addEventListener('click', () => {
    $$('.lc-tabs button', root).forEach((x) => { x.classList.toggle('on', x === b); x.setAttribute('aria-selected', x === b); });
    $$('.lc-pane', root).forEach((p) => { p.hidden = p.dataset.pane !== b.dataset.tab; });
  }));
  root.addEventListener('click', (e) => { const c = e.target.closest('[data-copy]'); if (c) { navigator.clipboard?.writeText(c.dataset.copy); pilot.toast('Copied.'); } });

  // AI / Me
  $$('[data-chatmode]', root).forEach((b) => b.addEventListener('click', async () => {
    if (b.classList.contains('on')) return;
    let note = '';
    if (b.dataset.chatmode === 'ai' && window.pilotHandback) { note = await pilotHandback(); if (note === null) return; }
    if (await post(root.dataset.modeUrl, { mode: b.dataset.chatmode, note }, b.dataset.chatmode === 'ai' ? 'AI answers now' : 'You answer now')) $$('[data-chatmode]', root).forEach((x) => x.classList.toggle('on', x === b));
  }));

  // ---- Stage ----
  const pipeSel = $('[data-f=pipe]', root);
  const paintStage = (key) => {
    const s = (STAGES[pipeSel.value] || []).find((x) => x.key === key) || { label: key, color: 'gray' };
    const steps = $$('.lc-step', root), pos = steps.findIndex((b) => b.dataset.stage === key);
    steps.forEach((b, i) => { b.classList.toggle('on', pos >= 0 && i <= pos); b.setAttribute('aria-checked', i === pos); });
    $('.lc-stage-pill', root).dataset.c = s.color; $('[data-stage-label]', root).textContent = s.label;
    $$('.lc-wl', root).forEach((b) => { b.classList.toggle('won', key === 'won' && b.dataset.stage === 'won'); b.classList.toggle('lost', key === 'lost' && b.dataset.stage === 'lost'); });
    $$('[data-lost-row]', root).forEach((r) => { r.hidden = key !== 'lost'; });
    return s.label;
  };
  root.addEventListener('click', async (e) => {
    const b = e.target.closest('.lc-step, .lc-wl'); if (!b) return;
    if (!await post(root.dataset.stageUrl, { stage: b.dataset.stage }, 'Moved')) return;
    paintStage(b.dataset.stage); poll();
  });
  pipeSel.addEventListener('change', async () => {
    if (!confirm('Move this lead to the ' + pipeSel.options[pipeSel.selectedIndex].text.replace('Pipeline: ', '') + ' pipeline? It starts at the first stage.')) { location.reload(); return; }
    if (await save({ pipe: pipeSel.value, stage: (STAGES[pipeSel.value] || [{ key: 'new' }])[0].key })) location.reload();
  });

  // Open task: done
  root.addEventListener('click', async (e) => {
    if (!e.target.closest('[data-task-done]')) return;
    if (!await post(root.dataset.doneUrl, {}, 'Task done')) return;
    $('#lc-open-task')?.remove(); $('[data-f=next_followup_at]', root) && ($('[data-f=next_followup_at]', root).value = '');
    $$('.lc-card.t', root).at(-1)?.classList.add('done'); poll();
  });

  // ---- Timeline: filter, search, photo viewer ----
  const feed = $('#lc-feed');
  const toBottom = () => { feed.scrollTop = feed.scrollHeight; };
  $$('.lc-filter button', root).forEach((b) => b.addEventListener('click', () => {
    $$('.lc-filter button', root).forEach((x) => x.classList.toggle('on', x === b));
    feed.className = 'lc-feed' + (b.dataset.show === 'all' ? '' : ' f-' + b.dataset.show); toBottom();
  }));
  let qT;
  $('#lc-q').addEventListener('input', (e) => {
    clearTimeout(qT); qT = setTimeout(() => {
      const q = e.target.value.trim().toLowerCase(); let n = 0;
      $$('.lc-item', feed).forEach((it) => { const hit = !q || it.textContent.toLowerCase().includes(q); it.classList.toggle('nomatch', !hit); if (hit) n++; });
      $$('[data-day]', feed).forEach((d) => { d.hidden = !!q; });
      $('#lc-nomatch').hidden = !q || n > 0;
      if (q) $('.lc-item:not(.nomatch)', feed)?.scrollIntoView({ block: 'center' }); else toBottom();
    }, 180);
  });
  const zoom = $('#lc-zoom');
  feed.addEventListener('click', (e) => { const a = e.target.closest('[data-zoom]'); if (!a || !zoom) return; e.preventDefault(); $('img', zoom).src = a.href; zoom.showModal(); });
  zoom?.addEventListener('click', (e) => { if (e.target === zoom || e.target.closest('[data-close]')) zoom.close(); });
  // Photos load after the first scroll to the bottom; keep the newest in view while they arrive.
  toBottom();
  $$('img', feed).forEach((im) => im.addEventListener('load', () => { if (feed.scrollHeight - feed.scrollTop - feed.clientHeight < 400) toBottom(); }, { once: true }));

  // ---- Composer: WhatsApp / Note / Task ----
  const form = $('#lc-compose'), text = $('#lc-text'), btn = $('#lc-send'), hint = $('#lc-hint'), taskRow = $('#lc-taskrow'), taskAt = $('#lc-task-at');
  const MODES = {
    chat: { btn: 'Send', ph: 'Write a WhatsApp message…', hint: 'Sent from your WhatsApp. Ctrl/⌘ + Enter to send.' },
    note: { btn: 'Add note', ph: 'Write a note for the team…', hint: 'Only your team sees notes.' },
    task: { btn: 'Add task', ph: 'What needs doing? e.g. Call to confirm the order', hint: 'Shows on My day and reminds you at the time.' },
  };
  let mode = root.dataset.send ? 'chat' : 'note';
  const setMode = (m, focus = true) => {
    mode = m; $$('.lc-ctabs button', root).forEach((x) => x.classList.toggle('on', x.dataset.mode === m));
    form.className = 'lc-compose m-' + m; taskRow.hidden = m !== 'task';
    btn.textContent = MODES[m].btn; text.placeholder = MODES[m].ph; hint.textContent = MODES[m].hint + '  ·  Keys: J/K next/previous lead, W N T to switch, / search';
    if (focus) text.focus();
  };
  $$('.lc-ctabs button', root).forEach((b) => b.addEventListener('click', () => setMode(b.dataset.mode)));
  $$('[data-task-at]', root).forEach((b) => b.addEventListener('click', () => { taskAt.value = b.dataset.taskAt; }));
  setMode(mode, false);
  text.addEventListener('input', () => { text.style.height = 'auto'; text.style.height = Math.min(text.scrollHeight, 150) + 'px'; });
  text.addEventListener('keydown', (e) => { if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) { e.preventDefault(); form.requestSubmit(); } });
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const v = text.value.trim(); if (!v) { text.focus(); return; }
    btn.disabled = true;
    const url = { chat: root.dataset.send, note: root.dataset.note, task: root.dataset.task }[mode];
    const res = await pilot.post(url, mode === 'task' ? { text: v, at: taskAt.value } : { text: v });
    const j = await res.clone().json().catch(() => ({}));
    if (res.ok) {
      if (mode === 'task') { const fu = $('[data-f=next_followup_at]', root); if (fu) fu.value = taskAt.value; flash('Task added'); }
      text.value = ''; text.style.height = ''; await poll(); toBottom();
    } else pilot.toast(await err(res, 'Could not send.'), true);
    btn.disabled = false;
  });

  // ---- Live: new messages and changes appear by themselves ----
  const jump = $('#lc-jump');
  let since = Number(feed.dataset.since) || Math.floor(Date.now() / 1000), polling = null;
  const nearBottom = () => feed.scrollHeight - feed.scrollTop - feed.clientHeight < 160;
  function poll() {
    if (polling) return polling;
    polling = (async () => {
      try {
        const u = new URL(feed.dataset.feedUrl, location.href);
        u.searchParams.set('since', since); u.searchParams.set('day', feed.dataset.day || '');
        u.searchParams.set('have', $$('.lc-item[data-key]', feed).slice(-150).map((e) => e.dataset.key).join(','));
        const r = await fetch(u, { headers: { Accept: 'application/json' } });
        if (!r.ok) return;
        const j = await r.json();
        since = j.now;
        if (!j.html) return;
        const near = nearBottom();
        const tpl = document.createElement('template'); tpl.innerHTML = j.html;
        let added = 0;
        [...tpl.content.children].forEach((n) => {
          if (n.dataset.key && feed.querySelector(`.lc-item[data-key="${CSS.escape(n.dataset.key)}"]`)) return;
          if (n.matches('[data-day]') && feed.dataset.day === n.textContent.trim()) return;
          if (n.classList.contains('lc-item')) { n.classList.add('fresh'); added++; }
          feed.insertBefore(n, $('#lc-nomatch'));
          $$('img', n).forEach((im) => im.addEventListener('load', () => { if (nearBottom()) toBottom(); }, { once: true }));
        });
        feed.dataset.day = j.day;
        if (!added) return;
        $$('.lc-empty', feed).forEach((x) => { if (x.id !== 'lc-nomatch') x.remove(); });
        if (near) toBottom(); else jump.hidden = false;
      } catch (_) { /* offline for a moment: next round */ } finally { polling = null; }
    })();
    return polling;
  }
  setInterval(() => { if (!document.hidden) poll(); }, 8000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });
  feed.addEventListener('scroll', () => { if (!jump.hidden && nearBottom()) jump.hidden = true; }, { passive: true });
  jump.addEventListener('click', () => { feed.scrollTo({ top: feed.scrollHeight, behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' }); jump.hidden = true; });

  // ---- Message actions: copy, save as note ----
  feed.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-msg-copy], [data-msg-note]'); if (!b) return;
    const item = b.closest('.lc-item'), txt = [...item.querySelectorAll('.lc-txt')].map((t) => t.textContent.trim()).join('\n') || item.querySelector('.lc-file span, img')?.textContent || '';
    if (b.matches('[data-msg-copy]')) { navigator.clipboard?.writeText(txt); pilot.toast('Copied.'); return; }
    const who = item.querySelector('.lc-who')?.textContent.trim() || 'chat';
    if (!txt) return pilot.toast('Nothing to save from this message.', true);
    const res = await pilot.post(root.dataset.note, { text: ('From chat (' + who + '): ' + txt).slice(0, 490) });
    if (res.ok) { pilot.toast('Saved as a note.'); poll(); } else pilot.toast(await err(res, 'Could not save.'), true);
  });

  // ---- Keyboard: J/K next/previous lead, W/N/T switch the box, / search, Esc back ----
  document.addEventListener('keydown', (e) => {
    if (e.metaKey || e.ctrlKey || e.altKey || document.querySelector('dialog[open]')) return;
    const typing = e.target.closest('input, textarea, select, [contenteditable]');
    if (e.key === 'Escape') { if (typing) { e.target.blur(); return; } location.href = root.dataset.back; return; }
    if (typing) return;
    const k = e.key.toLowerCase(), go = (sel) => { const a = $(sel, root); if (a?.href) location.href = a.href; };
    if (k === 'j') go('.lc-nav a[aria-label="Next lead"]');
    else if (k === 'k') go('.lc-nav a[aria-label="Previous lead"]');
    else if (k === 'w' && root.dataset.send) { e.preventDefault(); setMode('chat'); }
    else if (k === 'n') { e.preventDefault(); setMode('note'); }
    else if (k === 't') { e.preventDefault(); setMode('task'); }
    else if (k === '/') { e.preventDefault(); $('#lc-q').focus(); }
  });

  // ---- Map: where they are, and your customers nearby ----
  const mapBox = $('.lc-mapbox', root);
  const drawWhere = async () => {
    if (!mapBox || !window.L) return;
    const mEl = $('#lc-map'), near = $('#lc-near');
    let d; try { d = await (await pilot.get(mapBox.dataset.where)).json(); } catch (_) { mEl.innerHTML = '<span class="lc-map-wait">Could not reach the map.</span>'; return; }
    if (!d.point) { mEl.innerHTML = '<span class="lc-map-wait">Add an address or city above to see them on the map.</span>'; near.innerHTML = d.tip ? `<p class="lc-tip">${esc(d.tip)}</p>` : ''; return; }
    mEl.innerHTML = '';
    if (mEl._map) mEl._map.remove();
    const m = L.map(mEl, { zoomControl: false, attributionControl: true, scrollWheelZoom: false, dragging: !L.Browser.mobile });
    mEl._map = m;
    L.tileLayer(d.tiles.url, { maxZoom: d.tiles.max || 19, subdomains: d.tiles.sub || 'abc', attribution: d.tiles.attr }).addTo(m);
    const dot = (cls, label) => L.divIcon({ className: '', html: `<span class="lc-dot ${cls}" title="${esc(label)}"></span>`, iconSize: [16, 16], iconAnchor: [8, 8] });
    const me = L.marker([d.point.lat, d.point.lon], { icon: L.divIcon({ className: '', html: '<span class="lc-me"></span>', iconSize: [22, 22], iconAnchor: [11, 11] }) }).addTo(m).bindTooltip('This customer' + (d.point.exact ? '' : ' (area)'));
    const pts = [[d.point.lat, d.point.lon]];
    d.nearby.forEach((n) => { if (n.lat == null) return; pts.push([n.lat, n.lon]); L.marker([n.lat, n.lon], { icon: dot(n.won ? 'won' : '', n.name) }).addTo(m).bindTooltip(`${esc(n.name)}${n.km != null ? ' · ' + n.km + ' km' : ''}${n.won ? ' · customer' : ''}`); });
    if (pts.length > 1) m.fitBounds(pts, { padding: [24, 24], maxZoom: 14 }); else m.setView(pts[0], d.point.exact ? 15 : 12);
    const q = d.point.lat.toFixed(6) + ',' + d.point.lon.toFixed(6);
    near.innerHTML = `<div class="lc-map-acts"><span class="muted">${esc(d.text)}${d.point.exact ? '' : ' · area only'}</span><span class="grow"></span><a href="https://www.google.com/maps?q=${q}" target="_blank" rel="noopener">Google Maps</a><a href="https://www.google.com/maps/dir/?api=1&destination=${q}" target="_blank" rel="noopener">Directions</a></div>`
      + (d.tip ? `<p class="lc-tip">${esc(d.tip)}</p>` : '')
      + (d.nearby.length ? `<div class="lc-near-h">Nearby (${d.nearby.length})</div>` + d.nearby.slice(0, 6).map((n) => `<a class="lc-near-r" href="${n.lead ? root.dataset.leads + '/' + n.lead : '#'}"><span class="lc-dot ${n.won ? 'won' : ''}"></span><b>${esc(n.name)}</b><span>${n.won ? (n.orders ? n.orders + ' order' + (n.orders === 1 ? '' : 's') : 'customer') : esc(n.stage || 'lead')}</span><em>${n.km != null ? n.km + ' km' : 'same city'}</em></a>`).join('') : '');
  };
  drawWhere();
  // the map follows a new address or city
  root.addEventListener('change', (e) => { if (e.target.matches('[data-f=address], [data-f=city]')) setTimeout(drawWhere, 900); });

  // ---- Delete ----
  $('[data-lc-delete]', root)?.addEventListener('click', async () => {
    const name = $('.lc-name', root).value || 'this lead';
    if (!confirm('Delete the lead for ' + name + '?\n\nThe WhatsApp chat and the contact stay; notes, tasks and fields on this lead are removed. This cannot be undone.')) return;
    const res = await pilot.post(root.dataset.delUrl, {});
    if (!res.ok) { pilot.toast(await err(res, 'Could not delete.'), true); return; }
    pilot.toast('Lead deleted.'); location.href = root.dataset.back;
  });

  // ---- Customize ----
  const cdlg = $('#lc-cdlg');
  if (cdlg) {
    const C = JSON.parse($('#lc-config').textContent);
    let fields = C.cfg.fields.map((f) => ({ ...f })), custom = C.cfg.custom.map((f) => ({ ...f }));
    const labelOf = (k) => C.builtin[k] || custom.find((f) => f.key === k)?.label || k;
    const list = $('#lc-flist');
    const draw = () => {
      list.innerHTML = fields.map((f, i) => {
        const cf = custom.find((x) => x.key === f.key);
        return `<li draggable="true" data-i="${i}"><span class="grip">⋮⋮</span><input type="checkbox" ${f.show ? 'checked' : ''} data-show="${i}" aria-label="Show ${esc(labelOf(f.key))}"><span class="n">${esc(labelOf(f.key))}</span>${cf ? `<small>${esc(C.types[cf.type])}</small><button type="button" data-delf="${esc(f.key)}" title="Delete this field">Delete</button>` : ''}</li>`;
      }).join('');
    };
    let dragI = null;
    list.addEventListener('dragstart', (e) => { const li = e.target.closest('li'); dragI = Number(li.dataset.i); li.classList.add('drag'); e.dataTransfer.effectAllowed = 'move'; });
    list.addEventListener('dragover', (e) => { e.preventDefault(); $$('li', list).forEach((x) => x.classList.remove('over')); e.target.closest('li')?.classList.add('over'); });
    list.addEventListener('drop', (e) => {
      e.preventDefault(); const li = e.target.closest('li'); if (!li || dragI === null) return;
      const to = Number(li.dataset.i); const [m] = fields.splice(dragI, 1); fields.splice(to, 0, m); dragI = null; draw();
    });
    list.addEventListener('dragend', () => { dragI = null; $$('li', list).forEach((x) => x.classList.remove('drag', 'over')); });
    list.addEventListener('change', (e) => { const c = e.target.closest('[data-show]'); if (c) fields[Number(c.dataset.show)].show = c.checked; });
    list.addEventListener('click', (e) => {
      const d = e.target.closest('[data-delf]'); if (!d) return;
      if (!confirm('Delete the field "' + labelOf(d.dataset.delf) + '"? What was typed in it stays saved but will not show.')) return;
      custom = custom.filter((f) => f.key !== d.dataset.delf); fields = fields.filter((f) => f.key !== d.dataset.delf); draw();
    });
    const nfType = $('#lc-nf-type'), nfOpts = $('#lc-nf-opts'), nfLabel = $('#lc-nf-label');
    nfType.addEventListener('change', () => { nfOpts.hidden = nfType.value !== 'select'; });
    $('#lc-nf-add').addEventListener('click', () => {
      const label = nfLabel.value.trim(); if (!label) { nfLabel.focus(); return; }
      if (nfType.value === 'select' && !nfOpts.value.trim()) { nfOpts.focus(); pilot.toast('Add the choices, separated by commas.', true); return; }
      const key = 'cf_' + label.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '').slice(0, 14) + '_' + Math.random().toString(36).slice(2, 6);
      custom.push({ key, label, type: nfType.value, options: nfOpts.value.split(',').map((s) => s.trim()).filter(Boolean) });
      fields.push({ key, show: true }); nfLabel.value = ''; nfOpts.value = ''; draw();
      list.lastElementChild?.scrollIntoView({ block: 'nearest' });
    });
    $('#lc-custom-btn').addEventListener('click', () => {
      fields = C.cfg.fields.map((f) => ({ ...f })); custom = C.cfg.custom.map((f) => ({ ...f })); draw();
      $('#lc-o-density').value = C.cfg.density; $('#lc-o-next').checked = C.cfg.next_step; $('#lc-o-ai').checked = C.cfg.ai_tab; $('#lc-o-money').checked = C.cfg.money;
      cdlg.showModal();
    });
    $('#lc-c-save').addEventListener('click', async () => {
      const res = await pilot.post(root.dataset.config, { fields, custom, density: $('#lc-o-density').value, next_step: $('#lc-o-next').checked, ai_tab: $('#lc-o-ai').checked, money: $('#lc-o-money').checked });
      if (!res.ok) { pilot.toast(await err(res, 'Could not save.'), true); return; }
      cdlg.close(); pilot.toast('Lead card updated.'); setTimeout(() => location.reload(), 300);
    });
  }
})();
