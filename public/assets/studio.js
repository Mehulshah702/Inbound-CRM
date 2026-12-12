/* Pilot Business Suite — Studio interface behaviour: Jump to anything (⌘K / Ctrl+K), the AI card in the menu bar,
   the first-paint reveal and small touches. Loaded after pilot.js, only when Studio is on. */
(() => {
  const html = document.documentElement;
  if (html.dataset.ui !== 'studio') return;
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const motion = html.dataset.motion || 'full';

  // Clicking the Pilot logo (or pressing [ ) folds the menu bar to icons and back; pilot.setSide saves it per person.

  // First paint: one reveal per visit to a page (not on every poll or refresh within a second).
  try {
    const key = 'st-seen:' + location.pathname;
    const last = Number(sessionStorage.getItem(key) || 0);
    if (motion !== 'off' && Date.now() - last > 1500) document.body.classList.add('st-enter');
    sessionStorage.setItem(key, String(Date.now()));
    setTimeout(() => document.body.classList.remove('st-enter'), 1200);
  } catch (e) { /* storage blocked */ }

  // Top bar gets a material once the page scrolls.
  const top = $('.top');
  if (top) addEventListener('scroll', () => top.classList.toggle('scrolled', scrollY > 8), { passive: true });

  // ---------------------------------------------------------------- AI card (mirrors the top-bar switch)
  const card = $('#st-ai');
  const realSw = $('#ai-sw [role=switch]');
  if (card && realSw) {
    const mine = $('.st-switch', card);
    const sync = () => {
      const on = realSw.getAttribute('aria-checked') === 'true';
      mine.setAttribute('aria-checked', on ? 'true' : 'false');
      card.classList.toggle('off', !on);
      $('.st-ai-t', card).textContent = on ? 'AI replies on' : 'AI replies off';
      $('.st-ai-d', card).textContent = on ? card.dataset.on : 'Nobody is answering automatically. Chats wait for you.';
    };
    mine.disabled = realSw.disabled;
    mine.title = realSw.title;
    mine.addEventListener('click', () => realSw.click());
    new MutationObserver(sync).observe(realSw, { attributes: true, attributeFilter: ['aria-checked'] });
    sync();
  }

  // Badges bounce when their number goes up (the pulse poll updates them).
  $$('.nav .badge').forEach((b) => {
    let last = b.textContent;
    new MutationObserver(() => {
      const n = parseInt(b.textContent, 10) || 0;
      if (n > (parseInt(last, 10) || 0) && motion === 'full') { b.classList.remove('bump'); void b.offsetWidth; b.classList.add('bump'); }
      last = b.textContent;
    }).observe(b, { childList: true, characterData: true, subtree: true });
  });

  // ---------------------------------------------------------------- Jump to anything
  const items = () => {
    const out = [];
    const seen = new Set();
    $$('.side .nav a[href]').forEach((a) => {
      const label = (a.dataset.nav || a.textContent).trim();
      if (!label || seen.has(a.href)) return;
      seen.add(a.href);
      out.push({ label, href: a.href, icon: a.querySelector('svg')?.outerHTML || '', hint: a.closest('.nav-more') ? (a.closest('.nav-more-body') && [...a.parentElement.querySelectorAll('.nav-label, a')].reduce((g, x) => (x.classList.contains('nav-label') ? x.textContent : x === a ? g + '|' : g), '').split('|')[0].split(/(?=[A-Z])/).pop()) || 'Tools' : 'Go to' });
    });
    const base = location.origin;
    const extra = [
      ['Start a new WhatsApp chat', '/inbox?new=1', 'Action'], ['Add a lead', '/leads?add=1', 'Action'], ['Find leads on Google', '/leadfinder', 'Action'],
      ['Assign a task to the team', '/tasks', 'Action'], ['Appearance and interface', '/settings#appearance', 'Settings'], ['AI settings', '/settings#ai', 'Settings'],
      ['WhatsApp numbers', '/whatsapp', 'Settings'],
    ];
    for (const [label, path, hint] of extra) if (!seen.has(base + path)) out.push({ label, href: base + path, icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M5 12h14M13 6l6 6-6 6"/></svg>', hint });
    return out;
  };
  let back = null; let list = []; let pick = 0;
  const score = (q, s) => {
    s = s.toLowerCase(); q = q.toLowerCase().trim();
    if (!q) return 1;
    if (s.startsWith(q)) return 3;
    if (s.split(/\s+/).some((w) => w.startsWith(q))) return 2;
    let i = 0; for (const ch of s) if (ch === q[i]) i++;
    return i === q.length ? 1 : 0;
  };
  function draw(q) {
    list = items().map((x) => ({ ...x, s: score(q, x.label) })).filter((x) => x.s > 0).sort((a, b) => b.s - a.s).slice(0, 12);
    pick = Math.min(pick, Math.max(0, list.length - 1));
    const ul = $('ul', back);
    ul.innerHTML = list.length ? list.map((x, i) => `<li role="option" data-i="${i}" class="${i === pick ? 'on' : ''}" aria-selected="${i === pick}">${x.icon}<span>${esc(x.label)}</span><small>${esc(x.hint)}</small></li>`).join('') : '<div class="st-pal-none">Nothing matches. Try another word.</div>';
  }
  function open() {
    if (back) return;
    back = document.createElement('div');
    back.className = 'st-pal-back';
    back.innerHTML = '<div class="st-pal" role="dialog" aria-label="Jump to anything"><input type="text" placeholder="Jump to a screen or action…" aria-label="Search screens and actions" autocomplete="off"><ul role="listbox"></ul><div class="st-pal-foot"><span>↑ ↓ to move</span><span>Enter to open</span><span>Esc to close</span></div></div>';
    document.body.appendChild(back);
    const input = $('input', back);
    pick = 0; draw('');
    requestAnimationFrame(() => back.classList.add('open'));
    input.focus();
    input.addEventListener('input', () => { pick = 0; draw(input.value); });
    input.addEventListener('keydown', (e) => {
      if (e.key === 'ArrowDown') { pick = Math.min(list.length - 1, pick + 1); draw(input.value); e.preventDefault(); }
      else if (e.key === 'ArrowUp') { pick = Math.max(0, pick - 1); draw(input.value); e.preventDefault(); }
      else if (e.key === 'Enter' && list[pick]) { go(list[pick].href); }
      else if (e.key === 'Escape') close();
    });
    back.addEventListener('click', (e) => {
      const li = e.target.closest('li[data-i]');
      if (li) go(list[Number(li.dataset.i)].href);
      else if (e.target === back) close();
    });
  }
  function close() {
    if (!back) return;
    const b = back; back = null;
    b.classList.remove('open');
    setTimeout(() => b.remove(), 200);
  }
  function go(href) { close(); location.href = href; }
  addEventListener('keydown', (e) => {
    if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); back ? close() : open(); }
  });
  $('#st-jump')?.addEventListener('click', open);
  window.pilotJump = open;
})();

/* New menu + deep links (?new=1 / ?add=1 open the page's create dialog) */
(function () {
  const btn = document.getElementById('st-new'), pop = document.getElementById('st-new-pop');
  if (btn && pop) {
    const set = (on) => { pop.hidden = !on; btn.setAttribute('aria-expanded', on ? 'true' : 'false'); };
    set(false);
    btn.addEventListener('click', (e) => { e.stopPropagation(); set(pop.hidden); });
    document.addEventListener('click', (e) => { if (!pop.hidden && !pop.contains(e.target)) set(false); });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') set(false); });
  }
  const q = new URLSearchParams(location.search);
  if (q.get('new') === '1' || q.get('add') === '1') {
    addEventListener('load', () => setTimeout(() => {
      const t = document.querySelector('#wa-new-btn, [data-new-lead], [data-open="dlg-task"]');
      if (t) t.click();
      q.delete('new'); q.delete('add');
      history.replaceState(null, '', location.pathname + (q.toString() ? '?' + q : '') + location.hash);
    }, 150));
  }
})();

/* Rail menu: More flyout, find a tool, AI switch, switch to the full list */
(function () {
  const more = document.getElementById('rail-more'), fly = document.getElementById('rail-fly');
  if (!more || !fly) return;
  const open = (on) => { fly.hidden = !on; more.setAttribute('aria-expanded', on ? 'true' : 'false'); if (on) setTimeout(() => fly.querySelector('[data-rail-find]')?.focus(), 30); };
  more.addEventListener('click', (e) => { e.stopPropagation(); if (document.documentElement.classList.contains('rail-editing')) return; open(fly.hidden); });
  document.addEventListener('click', (e) => { if (!fly.hidden && !fly.contains(e.target) && !document.documentElement.classList.contains('rail-editing')) open(false); });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !fly.hidden) { open(false); more.focus(); } });
  const find = fly.querySelector('[data-rail-find]');
  find?.addEventListener('input', () => {
    const q = find.value.trim().toLowerCase();
    fly.querySelectorAll('.rail-tool').forEach((a) => { a.hidden = q && !a.dataset.name.includes(q); });
    fly.querySelectorAll('.rail-group').forEach((g) => { g.hidden = ![...g.querySelectorAll('.rail-tool')].some((a) => !a.hidden); });
  });
  find?.addEventListener('keydown', (e) => { if (e.key === 'Enter') { const a = [...fly.querySelectorAll('.rail-tool')].find((x) => !x.hidden); if (a) location.href = a.href; } });
  document.getElementById('rail-panel')?.addEventListener('click', () => { window.pilot?.pref({ menu: 'panel' }); setTimeout(() => location.reload(), 250); });
  // AI replies: the rail button drives the real switch (kept in the top bar markup) and mirrors it.
  const ai = document.getElementById('rail-ai'), real = document.querySelector('#ai-sw [role="switch"]');
  if (ai && real) {
    const sync = () => { const on = real.getAttribute('aria-checked') === 'true'; ai.classList.toggle('is-on', on); ai.setAttribute('aria-checked', on ? 'true' : 'false'); ai.querySelector('.rail-lbl').textContent = on ? 'AI on' : 'AI off'; ai.title = 'AI replies: ' + (on ? 'on — the AI answers chats and follows up' : 'off — chats wait for you'); };
    ai.addEventListener('click', () => real.click());
    new MutationObserver(sync).observe(real, { attributes: true, attributeFilter: ['aria-checked'] });
  }
})();

/* Customize the rail: drag tools from More onto the menu (or press +), drag to reorder, × to remove. Saved per person. */
(function () {
  const rail = document.querySelector('.rail-nav'), fly = document.getElementById('rail-fly'), edit = document.getElementById('rail-edit');
  if (!rail || !fly || !edit) return;
  const html = document.documentElement, tip = fly.querySelector('.rail-edit-tip');
  const items = () => [...rail.querySelectorAll('.rail-item[data-route]')];
  // Report what happens while customizing to the server log, so a problem seen only in one browser can be found.
  const report = (msg) => { try { const f = new FormData(); f.append('_token', document.querySelector('meta[name=csrf-token]')?.content || ''); f.append('page', location.pathname); f.append('msg', 'menu: ' + String(msg).slice(0, 400) + ' | ' + navigator.userAgent.slice(0, 120)); navigator.sendBeacon('/client-error', f); } catch (_) { /* never break the page */ } };
  window.addEventListener('error', (e) => { if (editing) report('script error ' + e.message + ' @' + (e.filename || '').split('/').pop() + ':' + e.lineno); });
  const MAX = 100; // no practical limit: every screen can go on the side menu (it scrolls when long)
  let editing = false, dragged = null;
  const setEdit = (on) => {
    editing = on; html.classList.toggle('rail-editing', on); tip.hidden = !on; edit.hidden = on;
    items().forEach((a) => a.setAttribute('draggable', on ? 'true' : 'false'));
    if (on) { fly.hidden = false; document.getElementById('rail-more')?.setAttribute('aria-expanded', 'true'); }
  };
  // Save, wait for the server to confirm, then reload. A failed save says so instead of silently reloading the old menu.
  const save = async (list) => {
    const done = document.getElementById('rail-done'); if (done) { done.disabled = true; done.textContent = 'Saving…'; }
    try {
      const url = document.body.dataset.prefsUrl;
      report('Done pressed, saving ' + (list ? list.length : 0) + ' items');
      const r = url ? await window.pilot.post(url, { rail: list }) : null;
      if (r && !r.ok) report('save refused, status ' + r.status);
      if (r && !r.ok) { const j = await r.json().catch(() => ({})); throw new Error(j.message || 'Could not save the menu.'); }
      location.reload();
    } catch (err) {
      if (done) { done.disabled = false; done.textContent = 'Done'; }
      report('save failed: ' + (err && err.message));
      window.pilot?.toast((err && err.message) || 'Could not save the menu. Try again.', true);
    }
  };
  edit.addEventListener('click', (e) => { e.stopPropagation(); setEdit(true); });
  document.getElementById('rail-done')?.addEventListener('click', (e) => { e.stopPropagation(); save(items().map((a) => a.dataset.route)); });
  document.getElementById('rail-reset')?.addEventListener('click', (e) => { e.stopPropagation(); if (confirm('Go back to the standard menu?')) save(null); });
  // While customizing, the flyout stays open and links do not navigate.
  document.addEventListener('click', (e) => { if (editing && e.target.closest('a.rail-item, a.rail-tool')) e.preventDefault(); }, true);
  const addTool = (tool, before) => {
    if (items().length >= MAX) { window.pilot?.toast('The menu holds up to ' + MAX + ' items. Remove one first.', true); return; }
    const a = document.createElement('a');
    a.className = 'rail-item'; a.href = tool.href; a.dataset.route = tool.dataset.route; a.setAttribute('draggable', 'true');
    a.innerHTML = '<span class="rail-ico">' + tool.querySelector('.rail-tool-ico').innerHTML + '</span><span class="rail-lbl"></span><span class="rail-x" role="button" aria-label="Take off the menu" title="Take off the menu">−</span>';
    a.querySelector('.rail-lbl').textContent = tool.dataset.short;
    rail.insertBefore(a, before || document.getElementById('rail-more'));
    tool.hidden = true;
  };
  let pinDown = null, pinDone = 0;
  const pressPin = (pin) => { const tool = pin.closest('.rail-tool'); if (!tool || tool.hidden) return; if (!editing) setEdit(true); addTool(tool); pinDone = Date.now(); };
  fly.addEventListener('pointerdown', (e) => { pinDown = e.target.closest('.rail-pin'); });
  fly.addEventListener('pointerup', (e) => { const pin = e.target.closest('.rail-pin'); if (pin && pin === pinDown) { e.preventDefault(); pressPin(pin); } pinDown = null; });
  fly.addEventListener('click', (e) => {
    const pin = e.target.closest('.rail-pin'); if (!pin) return;
    e.preventDefault(); e.stopPropagation();
    if (Date.now() - pinDone < 600) return;   // already added on pointerup
    pressPin(pin);
  });
  rail.addEventListener('click', (e) => {
    const x = e.target.closest('.rail-x'); if (!x || !editing) return;
    e.preventDefault(); e.stopPropagation();
    const a = x.closest('.rail-item'); const t = fly.querySelector('.rail-tool[data-route="' + a.dataset.route + '"]'); if (t) t.hidden = false;
    a.style.transition = 'opacity .18s, transform .18s'; a.style.opacity = '0'; a.style.transform = 'scale(.6)'; setTimeout(() => a.remove(), 180);
  });
  // Drag and drop (mouse); + and × above do the same for keyboard and touch.
  fly.addEventListener('dragstart', (e) => { if (e.target.closest && e.target.closest('.rail-pin')) { e.preventDefault(); return; } const t = e.target.closest('.rail-tool'); if (!t) return; if (!editing) setEdit(true); dragged = t; e.dataTransfer.effectAllowed = 'copy'; e.dataTransfer.setData('text/plain', t.dataset.route); });
  rail.addEventListener('dragstart', (e) => { const a = e.target.closest('.rail-item[data-route]'); if (!a || !editing) return; dragged = a; e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', a.dataset.route); a.classList.add('dragging'); });
  const target = (y) => items().find((a) => { const r = a.getBoundingClientRect(); return y < r.top + r.height / 2 && a !== dragged; });
  rail.addEventListener('dragover', (e) => {
    if (!dragged) return; e.preventDefault(); rail.classList.add('drop');
    items().forEach((a) => a.classList.remove('drop-before')); const t = target(e.clientY); if (t) t.classList.add('drop-before');
  });
  rail.addEventListener('dragleave', (e) => { if (!rail.contains(e.relatedTarget)) { rail.classList.remove('drop'); items().forEach((a) => a.classList.remove('drop-before')); } });
  rail.addEventListener('drop', (e) => {
    e.preventDefault(); rail.classList.remove('drop'); items().forEach((a) => a.classList.remove('drop-before'));
    if (!dragged) return;
    const before = target(e.clientY) || document.getElementById('rail-more');
    if (dragged.classList.contains('rail-tool')) addTool(dragged, before); else rail.insertBefore(dragged, before);
    dragged = null;
  });
  // Drag a menu item back into the panel to take it off the menu (like the Mac Dock).
  const takeOff = (a) => { const t = fly.querySelector('.rail-tool[data-route="' + a.dataset.route + '"]'); if (t) t.hidden = false; a.remove(); };
  fly.addEventListener('dragover', (e) => { if (dragged && dragged.classList.contains('rail-item')) { e.preventDefault(); fly.classList.add('drop-remove'); } });
  fly.addEventListener('dragleave', (e) => { if (!fly.contains(e.relatedTarget)) fly.classList.remove('drop-remove'); });
  fly.addEventListener('drop', (e) => { fly.classList.remove('drop-remove'); if (dragged && dragged.classList.contains('rail-item')) { e.preventDefault(); takeOff(dragged); dragged = null; } });
  document.addEventListener('dragend', () => { items().forEach((a) => a.classList.remove('dragging')); fly.classList.remove('drop-remove'); dragged = null; });
})();
