/* Pilot Business Suite – the WhatsApp workspace (chat list, conversation, contact panel). Vanilla JS, no libraries. */
(function () {
  const B = window.PILOT_CHATS;
  const $ = (id) => document.getElementById(id);
  const wa = $('wa');
  const url = (name, id) => B.urls[name].replace('__ID__', id);
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  // WhatsApp-style formatting: *bold*, _italic_, ~strike~, links. Escaped first, so nothing from a message can run.
  const fmt = (s) => esc(s)
    .replace(/(^|[\s(])\*([^*\n]+)\*(?=[\s).,!?]|$)/g, '$1<b>$2</b>')
    .replace(/(^|[\s(])_([^_\n]+)_(?=[\s).,!?]|$)/g, '$1<i>$2</i>')
    .replace(/(^|[\s(])~([^~\n]+)~(?=[\s).,!?]|$)/g, '$1<s>$2</s>')
    .replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>')
    .replace(/\n/g, '<br>');
  const TICK = '<svg viewBox="0 0 16 11" aria-hidden="true"><path d="M1 5.500l3.500 3.500L11 2"/></svg>';
  const TICKS = '<svg viewBox="0 0 20 11" aria-hidden="true"><path d="M1 5.500l3.500 3.500L11 2M7.500 9L14 2.500"/></svg>';
  const CLOCK = '<svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="6"/><path d="M8 4.500V8l2.500 1.500"/></svg>';
  const tick = (status) => status === 'read' || status === 'played' ? '<i class="tk read" title="Read">' + TICKS + '</i>'
    : status === 'delivered' ? '<i class="tk" title="Delivered">' + TICKS + '</i>'
    : status === 'sent' ? '<i class="tk" title="Sent">' + TICK + '</i>'
    : status === 'failed' ? '<i class="tk bad" title="Not sent">!</i>'
    : status === 'pending' ? '<i class="tk wait" title="Waiting to send">' + CLOCK + '</i>' : '';
  const MEDIA = { image: '📷 Photo', video: '🎥 Video', audio: '🎤 Voice message', document: '📄 Document', sticker: 'Sticker', location: '📍 Location', contact: '👤 Contact' };

  const S = { filter: B.filter, q: '', chats: [], counts: {}, open: null, lastId: 0, lead: null, busy: false, quickIndex: 0 };

  // ------------------------------------------------------------------ chat list
  function drawFilters() {
    $('wa-filters').innerHTML = Object.entries(B.filters).map(([k, v]) => {
      const n = S.counts[k];
      return `<button type="button" role="tab" aria-selected="${S.filter === k}" class="${S.filter === k ? 'on' : ''}" data-f="${k}">${esc(v)}${n ? ` <em>${n}</em>` : ''}</button>`;
    }).join('');
  }
  $('wa-filters').addEventListener('click', (e) => {
    const b = e.target.closest('[data-f]'); if (!b) return;
    S.filter = b.dataset.f; drawFilters(); loadChats();
  });
  let qTimer; $('wa-q').addEventListener('input', (e) => { clearTimeout(qTimer); qTimer = setTimeout(() => { S.q = e.target.value.trim(); loadChats(); }, 250); });

  async function loadChats() {
    try {
      const res = await pilot.get(B.urls.chats + '?f=' + encodeURIComponent(S.filter) + '&q=' + encodeURIComponent(S.q));
      if (!res.ok) return;
      const d = await res.json();
      S.chats = d.chats; S.counts = d.counts; drawFilters(); drawChats();
    } catch (e) { /* next round */ }
  }

  function drawChats() {
    const box = $('wa-chats');
    const arch = S.filter === 'archived'
      ? `<button type="button" class="wa-archived-row" data-f-go="all">← Back to chats <span class="muted small">Archived chats</span></button>`
      : (S.counts.archived ? `<button type="button" class="wa-archived-row" data-f-go="archived"><span class="wa-arch-ico">🗄</span> Archived <em>${S.counts.archived}</em>${S.counts.archived_unread ? `<span class="wa-unread">${S.counts.archived_unread}</span>` : ''}</button>` : '');
    if (!S.chats.length) { box.innerHTML = arch + `<div class="wa-none">${S.q ? 'No chats match that search.' : S.filter === 'archived' ? 'No archived chats.' : 'No chats here yet.'}</div>`; return; }
    box.innerHTML = arch + S.chats.map((c) => {
      const who = c.mode === 'human' ? `<span class="wa-who person" title="Handled by ${esc(c.handler || 'a person')}">${esc((c.handler || 'Person').split(' ')[0])}</span>` : (c.handler ? `<span class="wa-who" title="Handled by ${esc(c.handler)}">${esc(c.handler.split(' ')[0])}</span>` : '');
      const preview = c.typing ? '<em class="wa-typing-mini">typing…</em>' : (c.last_dir === 'out' ? tick(c.last_status) : '') + esc(c.preview || '');
      const unread = c.unread || (c.marked_unread ? '' : 0);
      return `<button type="button" role="option" aria-selected="${S.open === c.id}" class="wa-chat ${S.open === c.id ? 'on' : ''} ${c.unread || c.marked_unread ? 'unread' : ''}" data-id="${c.id}">
        <span class="wa-av" style="--c:${c.color}">${esc(c.initial)}</span>
        <span class="wa-chat-main">
          <span class="wa-row"><b>${esc(c.name)}</b><time>${esc(c.time)}</time></span>
          <span class="wa-row"><span class="wa-prev">${preview}</span>${c.pinned ? '<span class="wa-pin" title="Pinned">📌</span>' : ''}${c.unread ? `<span class="wa-unread">${c.unread}</span>` : c.marked_unread ? '<span class="wa-unread dot"></span>' : ''}<span class="wa-row-menu" role="button" tabindex="-1" data-menu="${c.id}" aria-label="Chat options">⌄</span></span>
          <span class="wa-tags">${c.staff ? `<span class="wa-tag staff">${esc(c.staff)}</span>` : ''}${who}${c.temperature === 'hot' ? '<span class="wa-tag hot">Hot</span>' : ''}${c.stage === 'won' ? '<span class="wa-tag won">Won</span>' : ''}${(c.labels || []).slice(0, 2).map((l) => `<span class="wa-tag">${esc(l)}</span>`).join('')}${c.test ? '<span class="wa-tag test">Test</span>' : ''}${c.blocked ? '<span class="wa-tag hot">Blocked</span>' : ''}</span>
        </span></button>`;
    }).join('');
  }
  $('wa-chats').addEventListener('click', (e) => {
    const go = e.target.closest('[data-f-go]');
    if (go) { S.filter = go.dataset.fGo; drawFilters(); loadChats(); return; }
    const m = e.target.closest('[data-menu]');
    if (m && e.currentTarget.contains(m)) { e.stopPropagation(); chatMenu(Number(m.dataset.menu), m); return; }
    const b = e.target.closest('[data-id]'); if (b) openChat(Number(b.dataset.id));
  });
  $('wa-chats').addEventListener('contextmenu', (e) => {
    const b = e.target.closest('[data-id]'); if (!b) return;
    e.preventDefault(); chatMenu(Number(b.dataset.id), null, e.clientX, e.clientY);
  });

  // ---- menus (chat and message) ----
  function popMenu(items, anchor, x, y) {
    closeMenus();
    const m = document.createElement('div');
    m.className = 'wa-pop'; m.setAttribute('role', 'menu');
    m.innerHTML = items.filter(Boolean).map((it, i) => it === '-' ? '<hr>' : it.html ? it.html : `<button type="button" role="menuitem" data-i="${i}" class="${it.danger ? 'danger' : ''}">${esc(it.label)}</button>`).join('');
    document.body.appendChild(m);
    const r = anchor ? anchor.getBoundingClientRect() : { left: x, right: x, bottom: y, top: y };
    const w = m.offsetWidth, h = m.offsetHeight;
    m.style.left = Math.max(8, Math.min(window.innerWidth - w - 8, (anchor ? r.right - w : r.left))) + 'px';
    m.style.top = Math.max(8, (r.bottom + h + 8 > window.innerHeight ? r.top - h - 4 : r.bottom + 4)) + 'px';
    m.addEventListener('click', (e) => { const b = e.target.closest('[data-i]'); if (b) { closeMenus(); items.filter(Boolean)[Number(b.dataset.i)].run(); } });
    m.querySelector('button')?.focus();
    return m;
  }
  function closeMenus() { document.querySelectorAll('.wa-pop').forEach((x) => x.remove()); }
  document.addEventListener('click', (e) => { if (!e.target.closest('.wa-pop')) closeMenus(); });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeMenus(); });

  async function chatAction(id, action, confirmText) {
    if (confirmText && !confirm(confirmText)) return;
    const res = await pilot.post(url('action', id), { action });
    const d = await res.json().catch(() => ({}));
    if (!res.ok) { pilot.toast(d.message || 'Could not do that.', true); return; }
    pilot.toast(d.message || 'Done.');
    if (d.gone && S.open === id) { S.open = null; $('wa-conv').hidden = true; $('wa-empty').hidden = false; wa.dataset.mode = 'list'; }
    if (S.open === id && !d.gone) loadChat(true);
    loadChats();
  }
  function chatMenu(id, anchor, x, y) {
    const c = S.chats.find((k) => k.id === id) || S.cur || {};
    popMenu([
      { label: c.pinned ? 'Unpin chat' : 'Pin chat', run: () => chatAction(id, c.pinned ? 'unpin' : 'pin') },
      { label: c.archived ? 'Unarchive chat' : 'Archive chat', run: () => chatAction(id, c.archived ? 'unarchive' : 'archive') },
      { label: c.unread || c.marked_unread ? 'Mark as read' : 'Mark as unread', run: () => chatAction(id, c.unread || c.marked_unread ? 'read' : 'unread') },
      S.open === id ? { label: 'Search in this chat', run: () => openSearch() } : null,
      { label: 'Export chat (text file)', run: () => { location.href = url('export', id); } },
      '-',
      { label: c.blocked ? 'Unblock contact' : 'Block contact', danger: !c.blocked, run: () => chatAction(id, c.blocked ? 'unblock' : 'block', c.blocked ? null : 'Block this contact? Nothing will be sent to them, and the AI stops replying.') },
      { label: 'Clear messages', danger: true, run: () => chatAction(id, 'clear', 'Clear all messages in this chat? This cannot be undone.') },
      { label: 'Remove chat or lead…', danger: true, run: () => openRemove(id) },
    ], anchor, x, y);
  }

  // ------------------------------------------------------------------ conversation
  async function openChat(id) {
    S.open = id; S.lastId = 0; S.lead = null; S.limit = 250; endReply(); closeFind();
    $('wa-msgs').innerHTML = '<div class="wa-loading">Loading…</div>';
    $('wa-empty').hidden = true; $('wa-conv').hidden = false; wa.dataset.mode = 'chat';
    history.replaceState(null, '', '?c=' + id + (S.filter !== 'all' ? '&f=' + S.filter : ''));
    drawChats();
    await loadChat(true);
    const c = S.chats.find((x) => x.id === id); if (c) c.unread = 0; drawChats();
    $('wa-text').focus();
  }

  async function loadChat(first, keepPlace) {
    const id = S.open; if (!id) return;
    try {
      const res = await pilot.get(url('chat', id) + (first ? '?limit=' + (S.limit || 250) : '?after=' + S.lastId));
      if (!res.ok || id !== S.open) return;
      const d = await res.json();
      // Older messages arrived (from the phone): redraw in time order, keeping the reader's place.
      if (d.reload) return loadChat(true, true);
      drawHeader(d.chat);
      const box = $('wa-msgs');
      const fromBottom = box.scrollHeight - box.scrollTop;
      if (first) { box.innerHTML = ''; S.lastId = 0; S.lead = d.lead; S.staff = d.staff; drawInfo(); S.older = d.older; olderBar(); }
      appendMessages(d.messages, first && !keepPlace);
      if (first && keepPlace) box.scrollTop = box.scrollHeight - fromBottom;
      (d.ticks || []).forEach((t) => { const el = document.querySelector(`.wa-msg[data-id="${t.id}"] .wa-meta`); if (el) setTick(el, t.status, t.error); });
      (d.changed || []).forEach(replaceMessage);
      $('wa-typing').hidden = !d.typing; $('wa-typing-who').textContent = d.typing || '';
    } catch (e) { /* next round */ }
  }

  // "Load older messages" at the top of the chat: first what Pilot already has, then the phone is asked.
  function olderBar() {
    const o = S.older; const box = $('wa-msgs');
    if (!o || (!o.in_pilot && !o.phone)) return;
    const bar = document.createElement('div');
    bar.className = 'wa-older';
    bar.innerHTML = `<button type="button" class="btn sm" id="wa-older-btn">${o.in_pilot ? `Show ${Math.min(250, o.in_pilot)} older messages` : 'Load older messages from the phone'}</button>`;
    box.prepend(bar);
  }
  $('wa-msgs').addEventListener('click', async (e) => {
    const b = e.target.closest('#wa-older-btn'); if (!b) return;
    if (S.older?.in_pilot) { S.limit = (S.limit || 250) + 250; return loadChat(true, true); }
    b.disabled = true; b.textContent = 'Asking the phone…';
    const res = await pilot.post(url('older', S.open), {});
    const d = await res.json().catch(() => ({}));
    pilot.toast(d.message || (res.ok ? 'Asked the phone.' : 'Could not ask the phone.'), !res.ok);
    b.textContent = res.ok ? 'Waiting for the phone…' : 'Load older messages from the phone';
    b.disabled = !!res.ok;
    if (res.ok) setTimeout(() => { const x = $('wa-older-btn'); if (x) { x.disabled = false; x.textContent = 'Load more from the phone'; } }, 15000);
  });

  // Remove the chat and/or the lead from Pilot.
  let removeId = null;
  function openRemove(id) {
    removeId = id;
    const c = S.chats.find((k) => k.id === id) || (S.open === id ? S.cur : null) || {};
    const hasLead = S.open === id ? !!(S.lead && S.lead.id) : !!c.stage;
    $('wa-remove-title').textContent = 'Remove ' + (c.name || 'this chat') + ' from Pilot';
    const f = $('wa-remove-form');
    f.reset();
    $('wa-remove-lead-row').hidden = !hasLead;
    f.lead.checked = hasLead;
    $('dlg-wa-remove').showModal();
  }
  $('wa-remove-btn').addEventListener('click', () => S.open && openRemove(S.open));
  $('wa-remove-form').addEventListener('change', (e) => { if (e.target.name === 'chat') { e.currentTarget.phone.disabled = !e.target.checked; if (!e.target.checked) e.currentTarget.phone.checked = false; } });
  $('wa-remove-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const f = e.currentTarget; const id = removeId;
    const body = { chat: f.chat.checked, lead: !$('wa-remove-lead-row').hidden && f.lead.checked, phone: f.chat.checked && f.phone.checked };
    if (!body.chat && !body.lead) { pilot.toast('Choose what to remove.', true); return; }
    const res = await pilot.post(url('remove', id), body);
    const d = await res.json().catch(() => ({}));
    if (!res.ok) { pilot.toast(d.message || 'Could not remove.', true); return; }
    $('dlg-wa-remove').close();
    pilot.toast(d.message || 'Removed.');
    if (d.gone && S.open === id) { S.open = null; $('wa-conv').hidden = true; $('wa-empty').hidden = false; wa.dataset.mode = 'list'; history.replaceState(null, '', '?'); }
    else if (S.open === id) loadChat(true);
    loadChats();
  });

  // ---- Lead stage in the chat header: shows where this lead is, click to move it; "Lead" opens the full card ----
  const PIPES = (() => { try { return JSON.parse(document.getElementById('wa-pipes').textContent); } catch (_) { return {}; } })();
  function drawStage(c) {
    const box = $('wa-stage'), lb = $('wa-lead-btn'); if (!box) return;
    const on = !!c.lead_id && !c.staff;
    box.hidden = !on; lb.hidden = !on; $('wa-stage-menu').hidden = true; $('wa-stage-btn').setAttribute('aria-expanded', 'false');
    if (!on) return;
    const list = PIPES[c.pipe] || PIPES.main || [];
    const s = list.find((x) => x.key === c.stage) || { label: c.stage || 'New', color: 'gray' };
    $('wa-stage-btn').dataset.c = s.color; $('wa-stage-label').textContent = s.label;
    lb.href = wa.dataset.leads + '/' + c.lead_id;
    $('wa-stage-menu').innerHTML = list.map((x) => `<button type="button" role="menuitemradio" aria-checked="${x.key === c.stage}" data-c="${esc(x.color)}" data-set-stage="${esc(x.key)}"><i class="dot"></i><span>${esc(x.label)}</span>${x.key === c.stage ? '<svg class="i" viewBox="0 0 24 24"><path d="M5 12l5 5 9-10"/></svg>' : ''}</button>`).join('');
  }
  $('wa-stage-btn')?.addEventListener('click', (e) => {
    e.stopPropagation(); const m = $('wa-stage-menu'); m.hidden = !m.hidden; $('wa-stage-btn').setAttribute('aria-expanded', String(!m.hidden));
  });
  $('wa-stage-menu')?.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-set-stage]'); if (!b || !S.cur?.lead_id) return;
    e.stopPropagation();
    const key = b.dataset.setStage, c = S.cur;
    const res = await pilot.post(wa.dataset.leads + '/' + c.lead_id + '/stage', { stage: key });
    if (!res.ok) { pilot.toast('Could not move the lead.', true); return; }
    c.stage = key; drawStage(c); pilot.toast('Moved to ' + $('wa-stage-label').textContent + '.');
  });
  document.addEventListener('click', (e) => { const m = $('wa-stage-menu'); if (m && !m.hidden && !e.target.closest('#wa-stage')) { m.hidden = true; $('wa-stage-btn').setAttribute('aria-expanded', 'false'); } });
  document.addEventListener('keydown', (e) => { const m = $('wa-stage-menu'); if (e.key === 'Escape' && m && !m.hidden) { m.hidden = true; $('wa-stage-btn').focus(); } });

  function drawHeader(c) {
    S.cur = c;
    const av = $('wa-h-av'); av.textContent = c.initial; av.style.setProperty('--c', c.color);
    $('wa-h-name').textContent = c.name;
    $('wa-h-sub').textContent = (c.phone ? '+' + c.phone : '') + ' · ' + (c.mode === 'human' ? 'Handled by ' + (c.handler || 'a person') : 'Handled by ' + (c.handler || 'the AI team')) + (c.test ? ' · Test phone' : '');
    document.querySelectorAll('.wa-handler button').forEach((b) => b.classList.toggle('on', b.dataset.mode === c.mode));
    drawStage(c);
    const ban = $('wa-banner');
    if (c.blocked) { ban.hidden = false; ban.className = 'wa-banner bad'; ban.innerHTML = 'You blocked this contact. Nothing is sent to them. <button type="button" class="btn sm" id="wa-unblock">Unblock</button>'; }
    else if (c.opted_out) { ban.hidden = false; ban.className = 'wa-banner bad'; ban.textContent = 'This person asked not to receive messages. The AI will not write to them.'; }
    else if (c.cover && c.mode !== 'human') { ban.hidden = false; ban.className = 'wa-banner away'; ban.innerHTML = `${esc(c.cover.name)} is out of the office (back ${esc(c.cover.back)}). The AI is covering this chat${c.cover.waiting ? ' and has taken a message for them' : ''}.`; }
    else if (c.mode === 'human') { ban.hidden = false; ban.className = 'wa-banner'; ban.innerHTML = `${esc(c.handler || 'A person')} is handling this chat. The AI stays quiet. <button type="button" class="btn sm" data-mode="ai">Give back to AI</button>`; }
    else ban.hidden = true;
    $('wa-note').textContent = c.mode === 'ai' ? 'The AI answers here. If you send a message, you take over the chat.' : 'Enter to send · Shift+Enter for a new line · / for quick replies';
    // Office staff: no AI here, so no AI/Me switch and no AI wording.
    const hw = document.querySelector('.wa-handler'); if (hw) hw.hidden = !!c.staff;
    if (c.staff) {
      $('wa-h-sub').textContent = (c.phone ? '+' + c.phone : '') + ' · Office staff · ' + c.staff;
      if (!c.blocked) ban.hidden = true;
      $('wa-note').textContent = 'Office staff chat · the AI never replies here · Enter to send';
    }
  }

  let lastDay = '';
  function appendMessages(list, first) {
    const box = $('wa-msgs');
    const atBottom = first || box.scrollHeight - box.scrollTop - box.clientHeight < 120;
    if (first) lastDay = '';
    const frag = document.createDocumentFragment();
    list.forEach((m) => {
      if (document.querySelector(`.wa-msg[data-id="${m.id}"]`)) return;
      if (m.day !== lastDay) { lastDay = m.day; const d = document.createElement('div'); d.className = 'wa-day'; d.innerHTML = `<span>${esc(m.day)}</span>`; frag.appendChild(d); }
      frag.appendChild(msgEl(m));
      S.lastId = Math.max(S.lastId, m.id);
    });
    if (first && !list.length) box.innerHTML = '<div class="wa-none">No messages yet.</div>';
    box.appendChild(frag);
    if (atBottom) box.scrollTop = box.scrollHeight;
  }

  function msgEl(m) {
    const el = document.createElement('div');
    // "from-phone", not "phone": .phone is the Test phone mock-up, which drew these messages as a big black phone.
    el.className = 'wa-msg ' + (m.dir === 'out' ? 'out' : 'in') + (m.sender === 'phone' ? ' from-phone' : '');
    el.dataset.id = m.id;
    const media = m.type && m.type !== 'text' ? mediaHtml(m) : '';
    const label = m.dir === 'out' && m.sender === 'phone'
      ? '<div class="wa-from wa-from-phone"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="7" y="2.5" width="10" height="19" rx="2.2"/><path d="M11 18.5h2"/></svg>Sent from your phone</div>'
      : m.dir === 'out' && m.who ? `<div class="wa-from ${m.ai ? 'ai' : ''}">${esc(m.who)}${m.ai ? ' · AI' : ''}</div>` : '';
    const showBody = m.body && !((m.type === 'location' && m.location) || (m.type === 'contact' && m.contacts));
    const quote = m.quote ? `<button type="button" class="wa-quote ${m.quote.mine ? 'mine' : ''}" data-jump="${m.quote.id || ''}"><b>${m.quote.mine ? 'You' : esc(S.cur?.name || 'Customer')}</b><span>${esc(m.quote.text || 'Message')}</span></button>` : '';
    const reacts = m.reactions && Object.keys(m.reactions).length ? `<div class="wa-reacts" title="${Object.entries(m.reactions).map(([k, v]) => (k === 'team' ? 'You' : 'Customer') + ' ' + v).join(', ')}">${Object.values(m.reactions).map(esc).join('')}</div>` : '';
    const content = m.revoked ? `<div class="wa-text wa-revoked">🚫 ${m.dir === 'out' ? 'You deleted this message' : 'This message was deleted'}</div>` : `${quote}${media}${showBody ? `<div class="wa-text">${fmt(m.body)}</div>` : ''}`;
    el.dataset.sig = JSON.stringify([m.reactions || null, !!m.revoked, !!m.starred]);
    el._m = m;
    el.innerHTML = `<div class="wa-bubble">${label}${content}<div class="wa-meta">${m.starred ? '<span class="wa-star" title="Starred">★</span>' : ''}<time>${esc(m.time)}</time></div>${String(m.id).startsWith('tmp') || m.revoked ? '' : '<button type="button" class="wa-msg-menu" aria-label="Message options">⌄</button>'}</div>${reacts}`;
    if (m.dir === 'out') setTick(el.querySelector('.wa-meta'), m.status, m.error, m.id);
    return el;
  }

  function replaceMessage(m) {
    const old = document.querySelector(`.wa-msg[data-id="${m.id}"]`);
    if (!old) return;
    const sig = JSON.stringify([m.reactions || null, !!m.revoked, !!m.starred]);
    if (old.dataset.sig === sig) return;
    old.replaceWith(msgEl(m));
  }

  // Message options: reply, react, copy, star, delete.
  const EMOJI = ['👍', '❤️', '😂', '😮', '🙏', '👏'];
  $('wa-msgs').addEventListener('click', (e) => {
    const j = e.target.closest('[data-jump]');
    if (j && j.dataset.jump) { const t = document.querySelector(`.wa-msg[data-id="${j.dataset.jump}"]`); if (t) { t.scrollIntoView({ block: 'center', behavior: 'smooth' }); t.classList.add('flash'); setTimeout(() => t.classList.remove('flash'), 1400); } return; }
    const b = e.target.closest('.wa-msg-menu'); if (!b) return;
    e.stopPropagation();
    const el = b.closest('.wa-msg'); const m = el._m; if (!m) return;
    const pop = popMenu([
      { html: `<div class="wa-emoji-row">${EMOJI.map((x) => `<button type="button" data-emoji="${x}" class="${m.reactions?.team === x ? 'on' : ''}">${x}</button>`).join('')}</div>` },
      { label: 'Reply', run: () => startReply(m) },
      m.body ? { label: 'Copy text', run: () => navigator.clipboard?.writeText(m.body).then(() => pilot.toast('Copied')) } : null,
      { label: m.starred ? 'Unstar' : 'Star', run: () => msgAction(m, 'star') },
      '-',
      { label: 'Delete for me', danger: true, run: () => { if (confirm('Delete this message from Pilot? It stays on the phone.')) msgAction(m, 'delete_me'); } },
      m.canRevoke ? { label: 'Delete for everyone', danger: true, run: () => { if (confirm('Delete this message for everyone? The customer will see "This message was deleted".')) msgAction(m, 'delete_all'); } } : null,
    ], b);
    pop.querySelectorAll('[data-emoji]').forEach((x) => x.addEventListener('click', () => { closeMenus(); msgAction(m, 'react', x.dataset.emoji); }));
  });
  async function msgAction(m, action, emoji) {
    const res = await pilot.post(url('msgAction', m.id), { action, emoji });
    const d = await res.json().catch(() => ({}));
    if (!res.ok) { pilot.toast(d.message || 'Could not do that.', true); return; }
    if (d.gone) { document.querySelector(`.wa-msg[data-id="${m.id}"]`)?.remove(); return; }
    if (d.message) { const old = document.querySelector(`.wa-msg[data-id="${m.id}"]`); if (old) old.replaceWith(msgEl(d.message)); }
  }

  // Replying to a message.
  let replyTo = null;
  function startReply(m) {
    replyTo = m;
    const bar = $('wa-reply');
    bar.hidden = false;
    bar.innerHTML = `<div><b>${m.dir === 'out' ? 'Replying to yourself' : 'Replying to ' + esc(S.cur?.name || 'customer')}</b><span>${esc(m.body || m.label || 'Message')}</span></div><button type="button" class="btn icon sm" id="wa-reply-x" aria-label="Cancel reply">✕</button>`;
    $('wa-reply-x').addEventListener('click', endReply);
    $('wa-text').focus();
  }
  function endReply() { replyTo = null; $('wa-reply').hidden = true; }

  // Search inside the open chat.
  function openSearch() {
    const bar = $('wa-find'); bar.hidden = false; const inp = $('wa-find-q'); inp.value = ''; inp.focus();
  }
  let findHits = [], findAt = -1;
  function runFind() {
    const q = $('wa-find-q').value.trim().toLowerCase();
    document.querySelectorAll('.wa-msg.hit').forEach((x) => x.classList.remove('hit', 'now'));
    findHits = q.length < 2 ? [] : [...document.querySelectorAll('.wa-msg')].filter((x) => x.textContent.toLowerCase().includes(q));
    findHits.forEach((x) => x.classList.add('hit'));
    findAt = findHits.length - 1; showFind();
  }
  function showFind() {
    $('wa-find-n').textContent = findHits.length ? `${findAt + 1} of ${findHits.length}` : ($('wa-find-q').value.trim().length >= 2 ? 'No matches' : '');
    document.querySelectorAll('.wa-msg.now').forEach((x) => x.classList.remove('now'));
    if (findHits[findAt]) { findHits[findAt].classList.add('now'); findHits[findAt].scrollIntoView({ block: 'center' }); }
  }
  $('wa-find-q').addEventListener('input', runFind);
  $('wa-find-q').addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); if (findHits.length) { findAt = (findAt - 1 + findHits.length) % findHits.length; showFind(); } } if (e.key === 'Escape') closeFind(); });
  $('wa-find-up').addEventListener('click', () => { if (findHits.length) { findAt = (findAt - 1 + findHits.length) % findHits.length; showFind(); } });
  $('wa-find-down').addEventListener('click', () => { if (findHits.length) { findAt = (findAt + 1) % findHits.length; showFind(); } });
  function closeFind() { $('wa-find').hidden = true; document.querySelectorAll('.wa-msg.hit').forEach((x) => x.classList.remove('hit', 'now')); findHits = []; }
  $('wa-find-x').addEventListener('click', closeFind);
  $('wa-more-btn').addEventListener('click', (e) => { e.stopPropagation(); if (S.open) chatMenu(S.open, e.currentTarget); });
  document.addEventListener('click', (e) => { if (e.target.id === 'wa-unblock' && S.open) chatAction(S.open, 'unblock'); });

  const fsize = (b) => !b ? '' : b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB';
  const fdur = (s) => s ? Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0') : '';
  const ext = (n) => (String(n || '').match(/\.([a-z0-9]{1,5})$/i) || [, 'file'])[1].toUpperCase();

  // Photos, videos, voice notes, documents, stickers, locations and contacts, shown inside the chat.
  function mediaHtml(m) {
    const f = m.file ? esc(m.file) : '';
    if (m.type === 'location' && m.location) {
      const q = `${m.location.lat},${m.location.lng}`;
      return `<a class="wa-loc" href="https://www.google.com/maps?q=${encodeURIComponent(q)}" target="_blank" rel="noopener noreferrer"><span>📍</span><div><b>${esc(m.location.name || 'Location')}</b><small>${esc(m.location.address || q)}</small></div></a>`;
    }
    if (m.type === 'contact' && m.contacts) {
      return m.contacts.map((c) => `<div class="wa-contact"><span>👤</span><div><b>${esc(c.name || 'Contact')}</b><small>${(c.phones || []).map(esc).join(', ')}</small></div></div>`).join('');
    }
    if (!f) {
      const why = m.tooBig ? 'Too big to download here' : m.missing ? 'Open WhatsApp on the phone to view it' : '';
      return `<div class="wa-media">${esc(m.label || MEDIA[m.type] || m.type)}${why ? `<small>${why}</small>` : ''}</div>`;
    }
    if (m.type === 'image') return `<button type="button" class="wa-img" data-view="${f}" aria-label="Open photo"><img src="${f}" alt="Photo" loading="lazy"></button>`;
    if (m.type === 'sticker') return `<img class="wa-sticker" src="${f}" alt="Sticker" loading="lazy">`;
    if (m.type === 'video') return `<video class="wa-video" src="${f}" controls preload="metadata"></video>`;
    if (m.type === 'audio') return `<div class="wa-audio">${m.ptt ? '<span class="wa-mic">🎤</span>' : '<span class="wa-mic">🎵</span>'}<audio src="${f}" controls preload="none"></audio>${m.seconds ? `<small>${fdur(m.seconds)}</small>` : ''}</div>`;
    const x = ext(m.fileName);
    const col = /^(XLSX?|CSV)$/.test(x) ? '#1f9d63' : /^DOCX?$/.test(x) ? '#2f6fdb' : /^PPTX?$/.test(x) ? '#e07b2c' : x === 'PDF' ? '#e05a4f' : '#7a8794';
    return `<div class="wa-doc"><span class="wa-doc-ext" style="background:${col}">${esc(x)}</span><div class="wa-doc-name"><b>${esc(m.fileName || 'Document')}</b><small>${fsize(m.size)}</small></div>`
      + `<a class="btn sm" href="${f}" target="_blank" rel="noopener">Open</a><a class="btn sm icon" href="${f}${f.includes('?') ? '&' : '?'}download=1" aria-label="Download" title="Download">⬇</a></div>`;
  }

  // Photo viewer
  document.addEventListener('click', (e) => {
    const b = e.target.closest('[data-view]');
    if (!b) return;
    const v = document.createElement('div');
    v.className = 'wa-viewer'; v.tabIndex = -1;
    v.innerHTML = `<img src="${b.dataset.view}" alt="Photo"><div class="wa-viewer-bar"><a class="btn sm" href="${b.dataset.view}?download=1">Download</a><button type="button" class="btn sm">Close</button></div>`;
    const close = () => v.remove();
    v.addEventListener('click', (ev) => { if (ev.target === v || ev.target.closest('button')) close(); });
    v.addEventListener('keydown', (ev) => { if (ev.key === 'Escape') close(); });
    document.body.appendChild(v); v.focus();
  });

  function setTick(meta, status, error, id) {
    meta.querySelectorAll('.tk, .wa-retry').forEach((x) => x.remove());
    meta.insertAdjacentHTML('beforeend', tick(status));
    const msg = meta.closest('.wa-msg');
    msg.classList.toggle('failed', status === 'failed');
    if (status === 'failed') {
      const b = document.createElement('button'); b.type = 'button'; b.className = 'wa-retry'; b.textContent = 'Retry'; b.title = error || 'Not sent';
      b.addEventListener('click', async () => {
        const r = await pilot.post(url('retry', id || msg.dataset.id));
        if (r.ok) { const d = await r.json(); setTick(meta, d.message.status, d.message.error, d.message.id); } else pilot.toast('Could not resend.', true);
      });
      meta.appendChild(b);
      if (error) { let n = msg.querySelector('.wa-err'); if (!n) { n = document.createElement('div'); n.className = 'wa-err'; msg.querySelector('.wa-bubble').appendChild(n); } n.textContent = error; }
    }
  }

  // ------------------------------------------------------------------ sending
  const text = $('wa-text');
  const grow = () => { text.style.height = 'auto'; text.style.height = Math.min(160, text.scrollHeight) + 'px'; };
  text.addEventListener('input', () => { grow(); if (text.value === '/') showQuick(); else if (!text.value.startsWith('/')) hideQuick(); else filterQuick(text.value.slice(1)); });
  text.addEventListener('keydown', (e) => {
    if (!$('wa-quick').hidden) {
      const items = [...$('wa-quick').querySelectorAll('button:not([hidden])')];
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); S.quickIndex = (S.quickIndex + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length; items.forEach((b, i) => b.classList.toggle('on', i === S.quickIndex)); return; }
      if (e.key === 'Enter' && items[S.quickIndex]) { e.preventDefault(); items[S.quickIndex].click(); return; }
      if (e.key === 'Escape') { hideQuick(); return; }
    }
    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); $('wa-compose').requestSubmit(); }
  });

  // ---- attachments: a file from this computer, or one from Knowledge ----
  const att = { file: null, kb: null };
  const attBar = $('wa-att');
  function showAtt() {
    const has = att.file || att.kb;
    attBar.hidden = !has;
    if (!has) return;
    const name = att.file ? att.file.name : att.kb.name;
    const isImg = att.file ? att.file.type.startsWith('image/') : att.kb.image;
    attBar.innerHTML = `<span class="wa-att-ico">${isImg ? '📷' : '📄'}</span><div><b>${esc(name)}</b><small>${att.file ? fsize(att.file.size) : 'From Knowledge'} · what you type below is sent with it</small></div><button type="button" class="btn icon sm" id="wa-att-x" aria-label="Remove attachment">✕</button>`;
    $('wa-att-x').addEventListener('click', () => { att.file = null; att.kb = null; $('wa-file').value = ''; showAtt(); });
    text.focus();
  }
  $('wa-attach').addEventListener('click', (e) => { e.stopPropagation(); $('wa-att-menu').hidden = !$('wa-att-menu').hidden; });
  document.addEventListener('click', (e) => { if (!e.target.closest('#wa-att-menu')) $('wa-att-menu').hidden = true; });
  $('wa-att-pc').addEventListener('click', () => { $('wa-att-menu').hidden = true; $('wa-file').click(); });
  $('wa-file').addEventListener('change', (e) => {
    const f = e.target.files[0]; if (!f) return;
    if (f.size > 30 * 1048576) { pilot.toast('That file is bigger than 30 MB. Send it from the phone.', true); e.target.value = ''; return; }
    att.file = f; att.kb = null; showAtt();
  });
  $('wa-att-kb').addEventListener('click', () => {
    $('wa-att-menu').hidden = true;
    const list = $('wa-kb-list');
    list.innerHTML = (B.files || []).length ? B.files.map((f) => `<button type="button" class="wa-kb-item" data-kb="${f.id}"><span>${f.image ? '📷' : '📄'}</span><div><b>${esc(f.title)}</b><small>${esc(f.name)}${f.sendable ? ' · marked as sendable' : ''}</small></div></button>`).join('')
      : `<p class="muted">No files in Knowledge yet. <a href="${B.urls.knowledge}" style="color:var(--mint)">Add files</a></p>`;
    $('dlg-wa-kb').showModal();
  });
  $('wa-kb-list').addEventListener('click', (e) => {
    const b = e.target.closest('[data-kb]'); if (!b) return;
    att.kb = (B.files || []).find((f) => String(f.id) === b.dataset.kb); att.file = null;
    $('dlg-wa-kb').close(); showAtt();
  });
  // Paste or drop a file into the chat.
  text.addEventListener('paste', (e) => { const f = [...(e.clipboardData?.files || [])][0]; if (f) { e.preventDefault(); att.file = f; att.kb = null; showAtt(); } });
  $('wa-msgs').addEventListener('dragover', (e) => { if (S.open) e.preventDefault(); });
  $('wa-msgs').addEventListener('drop', (e) => { const f = e.dataTransfer?.files?.[0]; if (f && S.open) { e.preventDefault(); att.file = f; att.kb = null; showAtt(); } });

  async function sendAttachment(caption) {
    const fd = new FormData();
    if (caption) fd.append('text', caption);
    if (replyTo) { fd.append('reply_to', replyTo.id); endReply(); }
    if (att.file) fd.append('file', att.file); else fd.append('file_id', att.kb.id);
    const name = att.file ? att.file.name : att.kb.name;
    const tmp = msgEl({ id: 'tmp' + Date.now(), dir: 'out', sender: 'human', who: 'You', type: 'document', label: '📎 ' + name, body: caption, status: 'pending', time: new Date().toTimeString().slice(0, 5) });
    $('wa-msgs').appendChild(tmp); $('wa-msgs').scrollTop = $('wa-msgs').scrollHeight;
    att.file = null; att.kb = null; $('wa-file').value = ''; showAtt();
    const res = await fetch(url('send', S.open), { method: 'POST', headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, Accept: 'application/json' }, body: fd }).catch(() => null);
    tmp.remove();
    if (!res || !res.ok) {
      let msg = 'File not sent. Try again.';
      try { const j = await res.json(); msg = j.message || (j.errors && Object.values(j.errors).flat()[0]) || msg; } catch (_) { /* keep default */ }
      pilot.toast(msg, true); return;
    }
    const d = await res.json(); appendMessages([d.message]); loadChats(); loadChat(false);
  }

  $('wa-compose').addEventListener('submit', async (e) => {
    e.preventDefault();
    if ((att.file || att.kb) && S.open && !S.busy) {
      S.busy = true; const cap = text.value.trim(); text.value = ''; grow(); hideQuick();
      try { await sendAttachment(cap); } finally { S.busy = false; }
      return;
    }
    const body = text.value.trim(); if (!body || !S.open || S.busy) return;
    S.busy = true; text.value = ''; grow(); hideQuick();
    const tmp = msgEl({ id: 'tmp' + Date.now(), dir: 'out', sender: 'human', who: 'You', body, status: 'pending', time: new Date().toTimeString().slice(0, 5) });
    $('wa-msgs').appendChild(tmp); $('wa-msgs').scrollTop = $('wa-msgs').scrollHeight;
    try {
      const rt = replyTo ? replyTo.id : null; endReply();
      const res = await pilot.post(url('send', S.open), { text: body, reply_to: rt });
      tmp.remove();
      if (!res.ok) { pilot.toast('Not sent. Check the connection and try again.', true); text.value = body; grow(); return; }
      const d = await res.json(); appendMessages([d.message]); loadChats(); loadChat(false);
    } finally { S.busy = false; }
  });

  $('wa-suggest').addEventListener('click', async (e) => {
    if (!S.open) return;
    const b = e.currentTarget; b.disabled = true; const label = b.innerHTML; b.innerHTML = 'Thinking…';
    try {
      const res = await pilot.post(url('suggest', S.open));
      const d = res.ok ? await res.json() : null;
      if (d && d.text) { text.value = d.text; grow(); text.focus(); pilot.toast('Draft ready. Check it, then press Enter to send.'); } else pilot.toast('No draft this time.', true);
    } finally { b.disabled = false; b.innerHTML = label; }
  });

  // Quick replies
  function showQuick() {
    const box = $('wa-quick');
    box.innerHTML = B.quick.map((q, i) => `<button type="button" role="option" class="${i === 0 ? 'on' : ''}" data-i="${i}">${esc(q)}</button>`).join('') + '<a href="/settings#rules">Edit quick replies</a>';
    S.quickIndex = 0; box.hidden = false;
  }
  function filterQuick(q) {
    const items = [...$('wa-quick').querySelectorAll('button')];
    items.forEach((b) => { b.hidden = q && !b.textContent.toLowerCase().includes(q.toLowerCase()); });
    S.quickIndex = 0; items.filter((b) => !b.hidden).forEach((b, i) => b.classList.toggle('on', i === 0));
  }
  function hideQuick() { $('wa-quick').hidden = true; }
  $('wa-quick-btn').addEventListener('click', () => ($('wa-quick').hidden ? showQuick() : hideQuick()));
  $('wa-quick').addEventListener('click', (e) => { const b = e.target.closest('button[data-i]'); if (!b) return; text.value = B.quick[b.dataset.i]; grow(); hideQuick(); text.focus(); });

  // Who answers: AI or me
  document.addEventListener('click', async (e) => {
    const b = e.target.closest('.wa-handler [data-mode], .wa-banner [data-mode]'); if (!b || !S.open) return;
    let note = '';
    if (b.dataset.mode === 'ai' && S.cur?.mode === 'human' && window.pilotHandback) { note = await pilotHandback(S.cur?.name); if (note === null) return; }
    const res = await pilot.post(url('mode', S.open), { mode: b.dataset.mode, note });
    if (res.ok) { pilot.toast(b.dataset.mode === 'ai' ? 'The AI team is answering this chat again.' : 'You are answering this chat. The AI stays quiet.'); loadChat(true); loadChats(); }
  });

  // ------------------------------------------------------------------ contact panel
  const info = $('wa-info');
  const showInfo = (on) => { info.hidden = !on; wa.classList.toggle('with-info', on); try { localStorage.setItem('pilot-wa-info', on ? '1' : '0'); } catch (e) { /* this page only */ } };
  $('wa-info-btn').addEventListener('click', () => showInfo(info.hidden));
  $('wa-h-who').addEventListener('click', () => showInfo(true));
  $('wa-info-close').addEventListener('click', () => showInfo(false));
  try { if (localStorage.getItem('pilot-wa-info') === '1' ? window.innerWidth > 1100 : window.innerWidth > 1500) showInfo(true); } catch (e) { /* default closed */ }

  function staffCard() {
    return B.canStaff ? `<div class="wa-card wa-staff-mark"><b class="small">Is this one of your staff?</b><p class="small muted" style="margin:4px 0 8px">Office staff chats move to the “Office staff” tab, never become leads, get no AI replies, and you can give them tasks.</p><button type="button" class="btn sm" data-staff-open>Mark as office staff</button></div>` : '';
  }
  function drawStaff(T) {
    const body = $('wa-info-body');
    const chip = (st) => st === 'done' ? '<span class="chip mint">Done</span>' : st === 'failed' ? '<span class="chip rose">Not done</span>' : '<span class="chip amber">Open</span>';
    body.innerHTML = `
      <div class="wa-card center"><span class="wa-av lg" style="--c:${esc((S.chats.find((c) => c.id === S.open) || {}).color || '#54C8FF')}">${esc((T.name || '#').charAt(0).toUpperCase())}</span>
        <b style="margin-top:6px">${esc(T.name)}</b><div class="small muted">${esc(T.title || '')}${T.department ? ' · ' + esc(T.department) : ''}</div><div class="small muted">+${esc(T.phone || '')}</div>
        <span class="chip sky" style="margin-top:6px">Office staff</span></div>
      ${B.canTask ? `<form class="wa-card wa-task-form" data-staff-task>
        <label class="f">Give a task</label>
        <input name="title" maxlength="190" placeholder="e.g. Send ledger of Patel Agro" required>
        <textarea name="details" rows="2" maxlength="3000" placeholder="Details (optional)"></textarea>
        <label class="f" style="margin-top:2px">By when (optional)</label><input name="due_at" type="datetime-local" aria-label="By when">
        <select name="priority" aria-label="Priority"><option value="normal">Normal priority</option><option value="high">High priority</option><option value="urgent">Urgent</option></select>
        <button class="btn sm primary">Send task on WhatsApp</button>
        <div class="hint">They get it on WhatsApp and reply “done” with the task number when finished. You see it here, in Tasks, and under the bell.</div></form>` : ''}
      <div class="wa-card"><label class="f">Tasks</label>${T.tasks.length ? T.tasks.map((t) => `<div class="wa-task ${t.status}"><div class="grow"><b>#${t.id} ${esc(t.title)}</b><div class="tiny muted">${t.status === 'done' ? 'Done ' + esc(t.done || '') : (t.due ? 'By ' + esc(t.due) : 'Sent')}${t.result && t.status === 'done' ? ' · ' + esc(t.result) : ''}</div></div>${chip(t.status)}${t.status !== 'done' && B.canTask ? `<button type="button" class="btn sm" data-task-done="${t.id}" title="Mark done yourself">Done</button>` : ''}</div>`).join('') : '<div class="small muted">No tasks yet.</div>'}</div>
      ${B.canStaff ? `<div class="wa-card"><button type="button" class="btn sm" data-staff-open>Change name or department</button> <button type="button" class="btn sm danger" data-staff-remove>Not office staff</button></div>` : ''}`;
  }
  function staffDialog() {
    const T = S.staff || {}; const L = S.lead || {}; const c = S.chats.find((x) => x.id === S.open) || {};
    let dlg = document.getElementById('wa-staff-dlg');
    if (!dlg) { dlg = document.createElement('dialog'); dlg.id = 'wa-staff-dlg'; dlg.className = 'pipe-dlg'; document.body.appendChild(dlg); }
    const depts = B.departments.map((d) => `<option value="${d.id ? 'id:' + d.id : 'new:' + esc(d.name)}" ${T.department === d.name ? 'selected' : ''}>${esc(d.name)}${d.id ? '' : ' (new)'}</option>`).join('');
    dlg.innerHTML = `<form method="dialog" class="stack"><div class="row between"><h2 style="margin:0">Office staff</h2><button class="btn icon sm" value="cancel" aria-label="Close">✕</button></div>
      <div class="fields"><div class="full"><label class="f">Name</label><input name="name" required maxlength="60" value="${esc(T.name || L.name || c.name || '')}"></div>
      <div><label class="f">Department</label><select name="dept">${depts}<option value="other">Other…</option></select></div>
      <div><label class="f">Job title</label><input name="title" maxlength="80" value="${esc(T.title || '')}" placeholder="Accountant, Sales executive…"></div>
      <div class="full" data-other hidden><label class="f">Department name</label><input name="other" maxlength="60"></div></div>
      <p class="small muted" style="margin:0">They appear as an employee on the Team page in this department. Their chat moves to “Office staff”; any open lead for this number is removed from the pipeline.</p>
      <div class="row" style="gap:8px;justify-content:flex-end"><button class="btn" value="cancel">Cancel</button><button class="btn primary" value="save">Save</button></div></form>`;
    const f = dlg.querySelector('form');
    f.dept.addEventListener('change', () => { dlg.querySelector('[data-other]').hidden = f.dept.value !== 'other'; });
    dlg.onclose = async () => {
      if (dlg.returnValue !== 'save') return;
      const v = f.dept.value, body = { name: f.name.value, title: f.title.value };
      if (v.startsWith('id:')) body.department_id = Number(v.slice(3)); else body.department = v === 'other' ? f.other.value : v.slice(4);
      const res = await pilot.post(B.urls.inbox + '/' + S.open + '/staff', body);
      if (!res.ok) { const j = await res.json().catch(() => ({})); return pilot.toast(j.error || j.message || 'Could not save.', true); }
      pilot.toast(body.name + ' is now office staff.'); setTimeout(() => location.reload(), 400);
    };
    dlg.showModal();
  }

  // Two lines on top of the chat: who this customer is, at a glance (from what the AI learned, orders and money).
  function drawBrief() {
    const el = $('wa-brief'); if (!el) return;
    const L = S.lead;
    if (!L || S.staff) { el.hidden = true; return; }
    const bits = [];
    if (L.interest) bits.push('Wants ' + L.interest);
    if (L.orders && L.orders.length) bits.push(L.orders.length + (L.orders.length === 1 ? ' order' : ' orders') + ' before');
    if (L.due && L.due > 0.5) bits.push('Owes ₹' + Math.round(L.due).toLocaleString('en-IN'));
    if (L.city) bits.push(L.city);
    if (L.followup) bits.push('Follow-up ' + L.followup);
    const sum = (L.summary || '').trim();
    if (!sum && !bits.length) { el.hidden = true; return; }
    el.hidden = false;
    el.innerHTML = `<svg class="i" viewBox="0 0 24 24"><path d="M12 3l1.8 4.7L18.5 9.5l-4.7 1.8L12 16l-1.8-4.7L5.5 9.5l4.7-1.8z"/></svg><div><b>${esc(sum || 'In short')}</b>${bits.length ? `<span>${esc(bits.join(' · '))}</span>` : ''}</div><button type="button" class="wa-brief-x" aria-label="Hide" title="Hide">✕</button>`;
    el.querySelector('.wa-brief-x').onclick = () => { el.hidden = true; };
  }
  function drawInfo() {
    drawBrief();
    const L = S.lead; const body = $('wa-info-body');
    if (S.staff) return drawStaff(S.staff);
    if (!L || !L.id) { body.innerHTML = '<div class="wa-none">No lead for this chat.</div>' + staffCard() + '<div class="wa-card"><button type="button" class="btn sm danger" data-remove-chat>Remove this chat from Pilot…</button></div>'; return; }
    const opt = (v, cur) => `<option value="${esc(v[0])}" ${String(cur ?? '') === String(v[0]) ? 'selected' : ''}>${esc(v[1])}</option>`;
    const handlers = [['', 'AI team (automatic)'], ...B.people.filter((p) => p.ai).map((p) => [p.id, p.name + ' (AI) – ' + p.title]), ...B.people.filter((p) => !p.ai).map((p) => [p.id, p.name + ' – ' + p.title])];
    body.innerHTML = `
      <div class="wa-card center"><span class="wa-av lg" style="--c:${esc((S.chats.find((c) => c.id === S.open) || {}).color || '#54C8FF')}">${esc((L.name || '#').charAt(0).toUpperCase())}</span>
        <input class="wa-name-in" data-field="name" value="${esc(L.name || '')}" placeholder="Add a name" aria-label="Name">
        <div class="small muted">+${esc(L.phone)}${L.city ? ' · ' + esc(L.city) : ''}${L.language ? ' · ' + esc(L.language) : ''}</div>
        ${L.saved_name && L.saved_name !== L.name ? `<div class="small muted">Saved on your phone as ${esc(L.saved_name)}</div>` : ''}
        ${L.wa_name && L.wa_name !== L.name ? `<div class="small muted" title="The name they set in WhatsApp">~${esc(L.wa_name)}</div>` : ''}</div>
      <div class="wa-card"><label class="f">Handled by</label><select data-field="assigned_agent_id">${handlers.map((h) => opt(h, L.mode === 'human' || L.assigned ? L.assigned : '')).join('')}</select>
        ${L.reason && L.mode === 'human' ? `<div class="hint">${esc(L.reason)}</div>` : ''}</div>
      <div class="wa-card"><label class="f">Stage</label><select data-field="stage">${Object.entries(B.stages).map((s) => opt(s, L.stage)).join('')}</select>
        <label class="f" style="margin-top:10px">Temperature</label><div class="seg" data-field="temperature">${['hot', 'warm', 'cold'].map((t) => `<button type="button" data-v="${t}" class="${L.temperature === t ? 'on' : ''}">${t[0].toUpperCase() + t.slice(1)}</button>`).join('')}</div>
        <label class="f" style="margin-top:10px">Labels</label><div class="wa-labels">${(L.labels || []).map((l) => `<span class="wa-tag">${esc(l)}<button type="button" data-unlabel="${esc(l)}" aria-label="Remove ${esc(l)}">×</button></span>`).join('')}<input id="wa-label-in" placeholder="Add label + Enter" maxlength="30" aria-label="Add a label"></div></div>
      ${L.summary ? `<div class="wa-card"><label class="f">What the AI knows</label><p class="small">${esc(L.summary)}</p>${L.interest ? `<p class="small muted">Interested in: ${esc(L.interest)}</p>` : ''}</div>` : ''}
      <div class="wa-card"><label class="f" for="wa-notes">Notes</label><textarea id="wa-notes" data-field="notes" rows="4" placeholder="Anything the team should know">${esc(L.notes || '')}</textarea></div>
      <div class="wa-card small"><div class="wa-kv"><span>Came from</span><b>${esc(L.ad || 'No ad matched')}</b></div><div class="wa-kv"><span>Next follow-up</span><b>${esc(L.followup || 'None')}</b></div><div class="wa-kv"><span>Number</span><b>${esc(L.channel || '–')}</b></div><div class="wa-kv"><span>Lead score</span><b>${esc(L.score ?? '–')}</b></div></div>
      <div class="wa-card"><label class="f">Orders</label>${L.orders.length ? L.orders.map((o) => `<div class="wa-kv"><span>${esc(o.number)} · ${esc(o.status)}</span><b>${esc(o.total)}</b></div>`).join('') : '<div class="small muted">No orders yet.</div>'}<a class="small" href="${B.urls.orders}" style="color:var(--mint)">All orders →</a>
        ${B.urls.accounts ? `<div class="row" style="gap:6px;margin-top:10px;flex-wrap:wrap">${L.due > 0 ? `<span class="chip amber" title="Balance in Accounts">Owes ₹${Math.round(L.due).toLocaleString('en-IN')}</span>` : ''}<a class="btn sm" href="${B.urls.accounts}?make=pi&lead=${L.id}">Make PI</a><a class="btn sm" href="${B.urls.accounts}?make=invoice&lead=${L.id}">Invoice</a></div>` : ''}</div>
      <div class="wa-card"><label class="f">Done by the team</label>${L.actions.length ? L.actions.map((a) => `<div class="wa-act"><span>${esc(a.text)}</span><time>${esc(a.ago)}</time></div>`).join('') : '<div class="small muted">Nothing yet. Use the tasks button at the top to ask an AI employee.</div>'}</div>
      <div class="wa-card"><label class="switch"><input type="checkbox" data-field="opted_out" ${L.opted_out ? 'checked' : ''}><i></i> Do not message this person</label></div>
      ${staffCard()}
      <div class="wa-card wa-remove-card"><button type="button" class="btn sm danger" data-remove-lead>Remove lead</button><button type="button" class="btn sm danger" data-remove-chat>Remove chat…</button>
        <div class="hint">“Remove lead” takes them out of the Sales pipeline and keeps the chat. “Remove chat” lets you choose.</div></div>`;
  }

  async function saveLead(change) {
    if (!S.open) return;
    const res = await pilot.post(url('lead', S.open), change);
    if (!res.ok) { pilot.toast('Could not save.', true); return; }
    Object.assign(S.lead, change);
    loadChats();
    if ('assigned_agent_id' in change) loadChat(true);
  }
  $('wa-info-body').addEventListener('change', (e) => {
    const f = e.target.dataset.field; if (!f) return;
    if (f === 'opted_out') return saveLead({ opted_out: e.target.checked });
    saveLead({ [f]: e.target.value || (f === 'assigned_agent_id' ? null : e.target.value) });
    if (f !== 'assigned_agent_id') pilot.toast('Saved');
  });
  $('wa-info-body').addEventListener('submit', async (e) => {
    const f = e.target.closest('[data-staff-task]'); if (!f) return;
    e.preventDefault();
    const res = await pilot.post(B.urls.staff + '/' + S.staff.id + '/task', { title: f.title.value, details: f.details.value, due_at: f.due_at.value || null, priority: f.priority.value });
    const j = await res.json().catch(() => ({}));
    if (!res.ok) return pilot.toast(j.error || j.message || 'Could not send the task.', true);
    pilot.toast('Task sent to ' + S.staff.name + ' on WhatsApp.');
    S.staff.tasks.unshift({ id: j.task.id, title: f.title.value, status: 'working' }); drawStaff(S.staff);
  });
  $('wa-info-body').addEventListener('click', async (e) => {
    if (e.target.closest('[data-staff-open]')) return staffDialog();
    if (e.target.closest('[data-staff-remove]')) {
      if (!confirm('Move this chat back to customers? Their tasks stay in Tasks.')) return;
      const r = await pilot.post(B.urls.inbox + '/' + S.open + '/staff/remove', {});
      if (r.ok) { pilot.toast('Moved back to customers.'); setTimeout(() => location.reload(), 400); } return;
    }
    const td = e.target.closest('[data-task-done]');
    if (td) { const r = await pilot.post(B.urls.staff + '/tasks/' + td.dataset.taskDone + '/done', {}); if (r.ok) { const t = S.staff.tasks.find((x) => String(x.id) === td.dataset.taskDone); if (t) { t.status = 'done'; t.done = 'now'; } drawStaff(S.staff); } return; }
    if (e.target.closest('[data-remove-chat]')) return openRemove(S.open);
    if (e.target.closest('[data-remove-lead]')) {
      if (!confirm('Remove ' + (S.lead?.name || 'this lead') + ' from the Sales pipeline? The chat stays.')) return;
      const res = await pilot.post(url('remove', S.open), { lead: true, chat: false });
      const d = await res.json().catch(() => ({}));
      pilot.toast(d.message || (res.ok ? 'Removed.' : 'Could not remove.'), !res.ok);
      if (res.ok) { loadChat(true); loadChats(); }
      return;
    }
    const t = e.target.closest('.seg[data-field] button'); if (t) { t.parentElement.querySelectorAll('button').forEach((x) => x.classList.toggle('on', x === t)); saveLead({ temperature: t.dataset.v }); return; }
    const u = e.target.closest('[data-unlabel]'); if (u) { const labels = (S.lead.labels || []).filter((l) => l !== u.dataset.unlabel); saveLead({ labels }); u.parentElement.remove(); }
  });
  $('wa-info-body').addEventListener('keydown', (e) => {
    if (e.target.id !== 'wa-label-in' || e.key !== 'Enter') return;
    e.preventDefault(); const v = e.target.value.trim(); if (!v) return;
    const labels = [...new Set([...(S.lead.labels || []), v])]; saveLead({ labels }).then(drawInfo);
  });

  // ------------------------------------------------------------------ new chat, ask an employee, mobile
  $('wa-new-btn').addEventListener('click', () => $('dlg-wa-new').showModal());
  $('wa-new-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const f = new FormData(e.target);
    const res = await pilot.post(B.urls.new, { phone: f.get('phone'), name: f.get('name'), message: f.get('message'), ai: !!f.get('ai') });
    const d = await res.json().catch(() => ({}));
    if (!res.ok) { pilot.toast(d.error || d.message || 'Could not start the chat.', true); return; }
    $('dlg-wa-new').close(); e.target.reset();
    await loadChats(); openChat(d.id);
  });

  $('wa-ask-btn').addEventListener('click', () => {
    const sel = $('wa-ask-who');
    sel.innerHTML = B.people.filter((p) => p.ai).map((p) => `<option value="${p.id}">${esc(p.name)} – ${esc(p.title)}</option>`).join('');
    $('dlg-wa-ask').showModal();
  });
  $('wa-ask-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const f = new FormData(e.target);
    const res = await pilot.post(url('ask', S.open), { agent_id: f.get('agent_id'), text: f.get('text') });
    const d = await res.json().catch(() => ({}));
    if (!res.ok) { pilot.toast(d.message || 'Could not give the task.', true); return; }
    $('dlg-wa-ask').close(); e.target.reset(); pilot.toast(d.text);
  });

  $('wa-back').addEventListener('click', () => { wa.dataset.mode = 'list'; S.open = null; drawChats(); history.replaceState(null, '', location.pathname); });

  // ------------------------------------------------------------------ start and keep fresh
  drawFilters();
  loadChats().then(() => { if (B.open) openChat(B.open); });
  setInterval(() => { if (!document.hidden) loadChats(); }, 4000);
  setInterval(() => { if (!document.hidden && S.open) loadChat(false); }, 2500);
  // Refresh the contact panel now and then (summary, actions, follow-up), without disturbing typing.
  setInterval(async () => {
    if (document.hidden || !S.open || info.hidden || info.contains(document.activeElement)) return;
    const res = await pilot.get(url('chat', S.open) + '?read=0').catch(() => null);
    if (res && res.ok) { const d = await res.json(); S.lead = d.lead; drawInfo(); }
  }, 20000);
})();
