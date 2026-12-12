/* Pilot Business Suite – small vanilla JS helpers. No libraries, works offline. */
(function () {
  const $ = (s, r) => (r || document).querySelector(s);
  const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
  const csrf = $('meta[name=csrf-token]')?.content;

  window.pilot = {
    post(url, data) {
      return fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, Accept: 'application/json' }, body: JSON.stringify(data || {}) });
    },
    get(url) { return fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } }); },
    toast(text, err) {
      const t = document.createElement('div'); t.className = 'toast' + (err ? ' err' : ''); t.textContent = text; document.body.appendChild(t);
      setTimeout(() => t.remove(), 4200);
    },
  };

  // ---- Side menu: "All tools" stays open or closed as you left it (and opens by itself on one of its screens) ----
  const more = $('#nav-more');
  if (more) {
    try { if (!more.hasAttribute('data-auto') && localStorage.getItem('pilot-nav-more') === '1') more.open = true; } catch (e) {}
    more.addEventListener('toggle', () => { try { localStorage.setItem('pilot-nav-more', more.open ? '1' : '0'); } catch (e) {} });
    // Narrow menu: "All tools" opens as a floating panel with names, next to the rail (the rail itself clips).
    let fly = null;
    const closeFly = () => { if (fly) { fly.remove(); fly = null; more.querySelector('summary').setAttribute('aria-expanded', 'false'); } };
    more.querySelector('summary').addEventListener('click', (e) => {
      if (document.documentElement.dataset.side !== 'mini') return;
      e.preventDefault();
      if (fly) return closeFly();
      const z = (window.pilotMotion && pilotMotion.zoomOf) ? pilotMotion.zoomOf(document.body) : 1;
      const r = e.currentTarget.getBoundingClientRect();
      fly = document.createElement('div');
      fly.className = 'nav-fly'; fly.setAttribute('role', 'menu');
      fly.innerHTML = more.querySelector('.nav-more-body').innerHTML;
      document.body.appendChild(fly);
      const top = Math.max(12, Math.min(r.top, window.innerHeight - fly.offsetHeight * z - 12));
      fly.style.left = (r.right + 14) / z + 'px'; fly.style.top = top / z + 'px';
      e.currentTarget.setAttribute('aria-expanded', 'true');
      fly.querySelector('a')?.focus({ preventScroll: true });
    });
    document.addEventListener('pointerdown', (e) => { if (fly && !fly.contains(e.target) && !more.contains(e.target)) closeFly(); });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeFly(); });
    new MutationObserver(closeFly).observe(document.documentElement, { attributes: true, attributeFilter: ['data-side'] });
  }

  // ---- Personal preferences (saved to your login, so they follow you to any computer) ----
  const html = document.documentElement;
  const prefs = JSON.parse(document.body.dataset.prefs || '{}');
  pilot.prefs = prefs;
  pilot.pref = (change) => {
    Object.assign(prefs, change);
    if (document.body.dataset.prefsUrl) pilot.post(document.body.dataset.prefsUrl, change).catch(() => {});
    document.dispatchEvent(new CustomEvent('pilot:prefs', { detail: prefs }));
  };
  pilot.setTheme = (t) => {
    html.dataset.themePref = t;
    html.dataset.theme = t === 'system' ? (window.matchMedia && matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark') : t;
    pilot.pref({ theme: t });
    document.dispatchEvent(new CustomEvent('pilot:theme', { detail: html.dataset.theme }));
    console.info('pilot:theme:' + html.dataset.theme); // the desktop app matches its window buttons to the theme
  };
  pilot.setAccent = (a) => { html.dataset.accent = a; pilot.pref({ accent: a }); document.dispatchEvent(new CustomEvent('pilot:theme', { detail: html.dataset.theme })); };
  pilot.setDensity = (d) => { html.dataset.density = d; pilot.pref({ density: d }); window.dispatchEvent(new Event('resize')); };
  const SIZES = [80, 90, 100, 110, 125];
  pilot.setScale = (n) => {
    n = SIZES.includes(Number(n)) ? Number(n) : 100;
    html.style.setProperty('--z', n / 100);
    pilot.pref({ scale: n });
    window.dispatchEvent(new Event('resize'));
    return n;
  };
  pilot.setSide = (mini) => {
    if (mini) html.dataset.side = 'mini'; else delete html.dataset.side;
    pilot.pref({ side: mini ? 'mini' : 'full' });
    setTimeout(() => window.dispatchEvent(new Event('resize')), 220);
  };
  const stepSize = (d) => { const i = SIZES.indexOf(Number(prefs.scale) || 100); const n = pilot.setScale(SIZES[Math.max(0, Math.min(SIZES.length - 1, i + d))]); pilot.toast('Screen size ' + n + '%'); };
  $('#size-down')?.addEventListener('click', () => stepSize(-1));
  $('#size-up')?.addEventListener('click', () => stepSize(1));
  $('#theme-toggle')?.addEventListener('click', () => pilot.setTheme(html.dataset.theme === 'light' ? 'dark' : 'light'));
  $('#side-collapse')?.addEventListener('click', () => pilot.setSide(html.dataset.side !== 'mini'));
  $('#brand-toggle')?.addEventListener('click', () => pilot.setSide(html.dataset.side !== 'mini'));
  pilot.fullscreen = (el) => {
    if (document.fullscreenElement) document.exitFullscreen(); else (el || html).requestFullscreen?.().catch(() => pilot.toast('Full screen is blocked by this browser.', true));
  };
  $('#fullscreen')?.addEventListener('click', () => pilot.fullscreen());
  document.addEventListener('keydown', (e) => {
    if (e.target.closest('input, textarea, select, [contenteditable]') || e.metaKey || e.ctrlKey || e.altKey) return;
    if (e.key === '[') $('#side-collapse')?.click();
    if (e.key === 'f' || e.key === 'F') $('#fullscreen')?.click();
  });

  // Tell your team: one sentence, sent to the right employee.
  $('#cmd')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const input = e.target.querySelector('input'); const text = input.value.trim(); if (!text) return;
    input.disabled = true;
    try {
      const res = await pilot.post(document.body.dataset.command, { text });
      const d = await res.json().catch(() => ({}));
      if (!res.ok) { pilot.toast(d.error || d.message || 'Could not give the instruction.', true); return; }
      input.value = '';
      if (d.go) { location.href = d.go; return; } // e.g. "find dealers in Vadodara" opens the lead map
      const t = document.createElement('div'); t.className = 'toast' + (d.long ? ' long' : ''); t.textContent = d.text;
      if (d.url) { const a = document.createElement('a'); a.href = d.url; a.textContent = 'Watch it'; t.appendChild(a); }
      if (d.presence) pilot.presence?.(d.presence);
      t.addEventListener('click', () => t.remove());
      document.body.appendChild(t); setTimeout(() => t.remove(), d.long ? 12000 : 7000);
    } finally { input.disabled = false; input.focus(); }
  });

  // Buttons that ask first: <button data-ask="Question?">
  document.addEventListener('click', (e) => {
    const b = e.target.closest('[data-ask]');
    if (b && !window.confirm(b.dataset.ask)) e.preventDefault();
  }, true);

  // Confirm before removing things: <form data-confirm="Question?">
  document.addEventListener('submit', (e) => {
    const q = e.target.dataset && e.target.dataset.confirm;
    if (q && !window.confirm(q)) e.preventDefault();
  });

  // ---- Voice: say it instead of typing ----
  // Browsers with speech recognition (Chrome, Safari) write as you speak. The desktop app has none, so it
  // records and Pilot turns the recording into text with your AI key (OpenAI or Gemini).
  const Rec = window.SpeechRecognition || window.webkitSpeechRecognition;
  let nativeSpeech = !!Rec;
  let listening = null;
  pilot.listen = (btn, { onText, onLive, onState } = {}) => {
    if (listening) { listening.stop(); return; }
    const state = (s) => { btn.classList.toggle('on', s === 'listening'); btn.classList.toggle('busy', s === 'working'); onState && onState(s); };
    // The desktop app's built-in browser has no speech service: record there (decided now, after the page loaded).
    if (nativeSpeech && !document.documentElement.classList.contains('desktop-app')) {
      const r = new Rec(); r.lang = document.documentElement.lang === 'hi' ? 'hi-IN' : (navigator.language || 'en-IN'); r.interimResults = true; r.continuous = false;
      let finalText = '', live = '';
      r.onresult = (e) => { live = ''; for (const res of e.results) { live += res[0].transcript; if (res.isFinal) finalText = live; } onLive && onLive(live); };
      r.onerror = (e) => {
        if (['network', 'service-not-allowed', 'language-not-supported'].includes(e.error)) { nativeSpeech = false; finalText = live = ''; pilot.toast('Switching to recorded voice. Tap the microphone again.'); return; }
        pilot.toast(e.error === 'not-allowed' ? 'Allow the microphone for Pilot.' : e.error === 'no-speech' ? 'Did not hear anything. Tap and speak again.' : 'Could not hear you (' + e.error + ').', true);
      };
      r.onend = () => { listening = null; state('idle'); const t = (finalText || live).trim(); if (t) onText && onText(t); };
      listening = r; state('listening'); r.start();
      return;
    }
    if (!navigator.mediaDevices || !window.MediaRecorder) { pilot.toast('This computer cannot record your voice here.', true); return; }
    navigator.mediaDevices.getUserMedia({ audio: true }).then((stream) => {
      const rec = new MediaRecorder(stream), parts = [];
      rec.ondataavailable = (e) => parts.push(e.data);
      rec.onstop = async () => {
        stream.getTracks().forEach((t) => t.stop()); listening = null; state('working'); onLive && onLive('Writing down what you said…');
        try {
          const fd = new FormData(); fd.append('audio', new Blob(parts, { type: rec.mimeType || 'audio/webm' }), 'voice.webm');
          const url = (document.querySelector('meta[name=pilot-transcribe]') || {}).content;
          const res = await fetch(url, { method: 'POST', body: fd, headers: { 'X-CSRF-TOKEN': (document.querySelector('meta[name=csrf-token]') || {}).content, Accept: 'application/json' } });
          const d = await res.json().catch(() => ({}));
          state('idle');
          if (!res.ok || !d.text) { onLive && onLive(''); pilot.toast(d.error || 'Could not turn your voice into text. Voice needs an OpenAI or Gemini key in Settings.', true); return; }
          onText && onText(d.text);
        } catch (e) { state('idle'); pilot.toast('Could not turn your voice into text.', true); }
      };
      listening = rec; state('listening'); onLive && onLive('Listening… tap again when you are done.'); rec.start();
      setTimeout(() => { if (listening === rec && rec.state === 'recording') rec.stop(); }, 60000);
    }).catch(() => pilot.toast('Allow the microphone for Pilot (Windows: Settings → Privacy → Microphone).', true));
  };

  // A microphone next to a text box: data-dictate="#selector" (data-dictate-send sends the form when done).
  $$('[data-dictate]').forEach((btn) => btn.addEventListener('click', (e) => {
    e.preventDefault();
    const field = document.querySelector(btn.dataset.dictate); if (!field) return;
    const before = field.value;
    pilot.listen(btn, {
      onLive: (t) => { if (t && !/…$/.test(t)) field.value = (before ? before + ' ' : '') + t; },
      onText: (t) => { field.value = (before ? before + ' ' : '') + t; field.focus(); if (btn.hasAttribute('data-dictate-send') && field.form) field.form.requestSubmit ? field.form.requestSubmit() : field.form.submit(); },
    });
  }));

  // Assign a task by voice: what you say fills the task, picks the people you name and the kind of work.
  const vt = document.querySelector('[data-voice-task]');
  if (vt) {
    const dlg = vt.closest('dialog'), box = vt.closest('.voice-task');
    const stateEl = box.querySelector('[data-voice-state]'), live = box.querySelector('[data-voice-live]');
    const hint = live.textContent;
    const fill = (text) => {
      const f = dlg.querySelector('form'), low = text.toLowerCase();
      // Title: the first sentence (short); details: everything that was said.
      let first = (text.split(/(?<=[.!?।])\s+/)[0] || text).trim();
      // "Anaya, find 10 shops…" → "Find 10 shops…": the person goes in "Who should do it?", not the title.
      const team = [...dlg.querySelectorAll('#task-who b')].map((b) => b.textContent.trim().split(/\s+/)[0]).filter(Boolean);
      const lead = first.match(/^([\p{L}]+)\s*(?:ji)?[,:\-–]\s*(.+)$/u);
      if (lead && team.some((n) => n.toLowerCase() === lead[1].toLowerCase())) first = lead[2].charAt(0).toUpperCase() + lead[2].slice(1);
      f.title.value = first.length > 160 ? first.slice(0, 157).replace(/\s+\S*$/, '') + '…' : first;
      if (text.length > f.title.value.length + 5) f.details.value = text;
      // People you named.
      let named = 0;
      dlg.querySelectorAll('#task-who label').forEach((l) => {
        const name = (l.querySelector('b') || {}).textContent || '';
        const firstName = name.trim().split(/\s+/)[0].toLowerCase();
        const hit = firstName.length > 1 && new RegExp('(^|[^\\p{L}])' + firstName.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '($|[^\\p{L}])', 'u').test(low);
        if (hit) { l.querySelector('input').checked = true; named++; }
      });
      // Kind of work, priority and repeat from everyday words (English, Hindi, Hinglish, Gujarati).
      const pick = (name, value) => { const el = f.querySelector(`[name="${name}"][value="${value}"]`) || f.querySelector(`select[name="${name}"]`); if (!el) return; if (el.tagName === 'SELECT') el.value = value; else el.checked = true; };
      if (/\b(find|search|look up|research|list of)\b|ढूंढ|ढूँढ|खोज|dhoond|dhund|khoj|શોધ/.test(low)) pick('kind', 'research');
      else if (/\b(write|draft|message|post|caption)\b|लिख|likh|લખ/.test(low)) pick('kind', 'write');
      else if (/\b(analy[sz]e|report|numbers|sales data)\b|रिपोर्ट|विश्लेषण/.test(low)) pick('kind', 'analyse');
      if (/\b(urgent|asap|right now|immediately|jaldi|abhi)\b|जल्दी|अभी|તરત/.test(low)) f.priority.value = 'high';
      if (/\b(every day|daily|roz|rozana)\b|रोज़|रोज|દરરોજ/.test(low)) f.repeat.value = 'daily';
      else if (/\b(every week|weekly|har hafte)\b|हर हफ्ते|हर हफ़्ते|દર અઠવાડિયે/.test(low)) f.repeat.value = 'weekly';
      stateEl.textContent = named ? 'Got it. Check and press Assign task.' : 'Got it. Pick who should do it, then press Assign task.';
      live.textContent = '“' + text + '”';
      (named ? dlg.querySelector('.df .primary') : dlg.querySelector('#task-who input'))?.focus();
    };
    vt.addEventListener('click', () => pilot.listen(vt, {
      onState: (s) => { box.classList.toggle('on', s === 'listening'); stateEl.textContent = s === 'listening' ? 'Listening…' : s === 'working' ? 'Writing it down…' : stateEl.textContent; },
      onLive: (t) => { if (t) live.textContent = t; },
      onText: fill,
    }));
    dlg.addEventListener('close', () => { if (listening) listening.stop(); stateEl.textContent = 'Say the task'; live.textContent = hint; box.classList.remove('on'); });
  }

  // ---- Workspace tabs: every screen you open stays one click away ----
  const tabList = $('#tab-list');
  if (tabList) {
    const KEY = 'pilot-tabs';
    const here = { u: location.pathname, t: document.body.dataset.title || document.title };
    let tabs = [];
    try { tabs = JSON.parse(localStorage.getItem(KEY) || '[]').filter((t) => t && t.u && t.t); } catch (e) { tabs = []; }
    const found = tabs.find((t) => t.u === here.u);
    if (found) found.t = here.t; else tabs.push(here);
    while (tabs.length > 9) tabs.splice(tabs.findIndex((t) => t.u !== here.u), 1);
    const save = () => { try { localStorage.setItem(KEY, JSON.stringify(tabs)); } catch (e) { /* tabs last for this page only */ } };
    const draw = () => {
      tabList.textContent = '';
      tabs.forEach((t) => {
        const a = document.createElement('a'); a.className = 'tab' + (t.u === here.u ? ' on' : ''); a.href = t.u; a.title = t.t;
        // The same icon as the page has in the sidebar, so a tab is recognised at a glance.
        const navIcon = [...document.querySelectorAll('.side .nav a')].find((n) => { try { return new URL(n.href).pathname === t.u; } catch (e) { return false; } })?.querySelector('svg');
        if (navIcon) a.appendChild(navIcon.cloneNode(true));
        if (t.u === here.u) a.setAttribute('aria-current', 'page');
        const label = document.createElement('span'); label.textContent = t.t; a.appendChild(label);
        if (tabs.length > 1) {
          const x = document.createElement('button'); x.type = 'button'; x.setAttribute('aria-label', 'Close ' + t.t); x.textContent = '×';
          x.addEventListener('click', (e) => {
            e.preventDefault(); e.stopPropagation();
            const i = tabs.indexOf(t); tabs.splice(i, 1); save();
            if (t.u === here.u) location.href = (tabs[Math.max(0, i - 1)] || tabs[0]).u; else draw();
          });
          a.appendChild(x);
        }
        a.addEventListener('auxclick', (e) => { if (e.button === 1 && tabs.length > 1) { e.preventDefault(); a.querySelector('button')?.click(); } });
        tabList.appendChild(a);
      });
    };
    save(); draw();
  }

  // ---- Split view: a second screen beside the first, with a divider you can drag ----
  const paneSide = $('#pane-side');
  if (paneSide && $('#split-open')) {
    const SKEY = 'pilot-split', frame = $('#split-frame'), splitter = $('#splitter'), pick = $('#split-pick'), menu = $('#split-menu'), work = $('#work');
    const screens = $$('.nav a[data-nav]').map((a) => ({ u: new URL(a.href).pathname, t: a.dataset.nav }));
    let state = null;
    try { state = JSON.parse(localStorage.getItem(SKEY) || 'null'); } catch (e) { state = null; }
    const store = () => { try { state ? localStorage.setItem(SKEY, JSON.stringify(state)) : localStorage.removeItem(SKEY); } catch (e) { /* this page only */ } };
    const apply = () => {
      const open = !!state && screens.some((s) => s.u === state.u);
      paneSide.hidden = splitter.hidden = !open;
      document.body.classList.toggle('split', open);
      if (open) {
        work.style.setProperty('--split', (state.w || 42) + '%');
        if (frame.dataset.u !== state.u) { frame.src = state.u; frame.dataset.u = state.u; }
        pick.value = state.u;
      } else { frame.removeAttribute('src'); delete frame.dataset.u; }
      window.dispatchEvent(new Event('resize'));
    };
    screens.forEach((s) => {
      const o = document.createElement('option'); o.value = s.u; o.textContent = s.t; pick.appendChild(o);
      const b = document.createElement('button'); b.type = 'button'; b.textContent = s.t;
      b.addEventListener('click', () => { state = { u: s.u, w: (state && state.w) || 42 }; store(); apply(); closeMenu(); });
      menu.appendChild(b);
    });
    const closeMenu = () => { menu.hidden = true; $('#split-open').setAttribute('aria-expanded', 'false'); };
    $('#split-open').addEventListener('click', (e) => { e.stopPropagation(); menu.hidden = !menu.hidden; $('#split-open').setAttribute('aria-expanded', String(!menu.hidden)); });
    document.addEventListener('click', (e) => { if (!menu.hidden && !menu.contains(e.target)) closeMenu(); });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeMenu(); });
    pick.addEventListener('change', () => { state.u = pick.value; store(); apply(); });
    $('#split-close').addEventListener('click', () => { state = null; store(); apply(); });
    $('#split-swap').addEventListener('click', () => { const u = state.u; state = null; store(); location.href = u; });
    splitter.addEventListener('pointerdown', (e) => {
      e.preventDefault(); splitter.setPointerCapture(e.pointerId); document.body.classList.add('dragging');
      // Past the limits the divider resists (rubber band) and springs back when you let go.
      let raw = state.w;
      const move = (ev) => {
        const r = work.getBoundingClientRect();
        raw = ((r.right - ev.clientX) / r.width) * 100;
        const rb = window.pilotMotion ? pilotMotion.rubberband : (o) => o * 0.3;
        const shown = raw < 22 ? 22 + rb(raw - 22, 20) : raw > 70 ? 70 + rb(raw - 70, 20) : raw;
        state.w = Math.round(Math.max(22, Math.min(70, raw)));
        work.style.setProperty('--split', shown.toFixed(2) + '%');
      };
      const up = () => {
        splitter.removeEventListener('pointermove', move); document.body.classList.remove('dragging'); store();
        const cur = parseFloat(work.style.getPropertyValue('--split')) || state.w;
        if (window.pilotMotion && Math.abs(cur - state.w) > 0.2) pilotMotion.value(cur, state.w, { damping: 0.8, response: 0.3 }, (v) => work.style.setProperty('--split', v.toFixed(2) + '%')).then(() => window.dispatchEvent(new Event('resize')));
        else { work.style.setProperty('--split', state.w + '%'); window.dispatchEvent(new Event('resize')); }
      };
      splitter.addEventListener('pointermove', move);
      splitter.addEventListener('pointerup', up, { once: true });
      splitter.addEventListener('pointercancel', up, { once: true });
    });
    apply();
  }

  // Toasts from the server
  $$('[data-toast]').forEach((t) => setTimeout(() => t.remove(), 4500));

  // Dialogs: <button data-open="dlg-id" data-fill='{"field":"value"}'>
  document.addEventListener('click', (e) => {
    const opener = e.target.closest('[data-open]');
    if (opener) {
      const dlg = document.getElementById(opener.dataset.open);
      if (!dlg) return;
      const form = $('form', dlg);
      if (form) {
        form.reset();
        const fill = opener.dataset.fill ? JSON.parse(opener.dataset.fill) : {};
        $$('[name]', form).forEach((el) => {
          if (el.name === '_token' || el.name === '_method') return;
          const v = fill[el.name];
          if (el.type === 'radio') { if (v !== undefined && v !== null) el.checked = String(v).toLowerCase() === el.value.toLowerCase(); }
          else if (el.type === 'checkbox') el.checked = v === undefined ? el.defaultChecked : !!Number(v) || v === true;
          else if (v !== undefined && v !== null) el.value = v;
          else if (el.type === 'hidden') el.value = el.dataset.default || '';
        });
        if (opener.dataset.action) form.action = opener.dataset.action;
      }
      $$('[data-title]', dlg).forEach((el) => { el.textContent = opener.dataset.title || el.dataset.title; });
      dlg.showModal();
    }
    const closer = e.target.closest('[data-close]');
    if (closer) closer.closest('dialog')?.close();
    const copy = e.target.closest('[data-copy]');
    if (copy) { navigator.clipboard?.writeText(copy.dataset.copy).then(() => pilot.toast('Copied')); }
  });
  $$('dialog').forEach((d) => d.addEventListener('click', (e) => { if (e.target === d) d.close(); }));

  // Confirm before destructive forms
  document.addEventListener('submit', (e) => {
    const msg = e.target.dataset.confirm;
    if (msg && !window.confirm(msg)) e.preventDefault();
  });

  // Heartbeat: keeps the AI team working while a Pilot screen is open, and refreshes counters.
  const body = document.body;
  if (body.dataset.pulse) {
    const page = body.dataset.page;
    const wantsFeed = page === 'office' || page === 'overview';
    let busy = false, lastActivity = null, fails = 0;
    const beat = async () => {
      if (busy || document.hidden) return;
      busy = true;
      try {
        const res = await pilot.get(body.dataset.pulse + (wantsFeed ? '?feed=1' : ''));
        if (res.status === 401 || res.status === 419) { location.href = '/login'; return; }
        const d = await res.json();
        fails = 0;
        $('#live-dot')?.classList.remove('off'); if ($('#live-text')) $('#live-text').textContent = 'Office live';
        for (const key of ['unread', 'approvals', 'questions']) {
          if (d[key] === undefined) continue;
          $$('[data-badge="' + key + '"]').forEach((b) => { b.textContent = d[key] > 99 ? '99+' : d[key]; b.hidden = !d[key]; });
        }
        if (wantsFeed && d.feed && $('#feed')) {
          if (lastActivity !== d.last_activity) $('#feed').innerHTML = d.feed;
          (d.agents || []).forEach((a) => {
            const desk = $('[data-agent="' + a.id + '"]'); if (!desk) return;
            $('.orb', desk)?.classList.toggle('live', !!a.live);
            if ($('.status', desk) && a.status) $('.status', desk).textContent = a.status;
            if ($('[data-actions]', desk)) $('[data-actions]', desk).textContent = a.actions;
            if ($('[data-queued]', desk)) $('[data-queued]', desk).textContent = a.queued;
          });
        }
        lastActivity = d.last_activity;
        if (d.finished) { // an employee has just finished (or could not do) a task: say so once, with the way to the result
          let seen = null; try { seen = sessionStorage.getItem('pilot-finished'); } catch (e) { seen = pilot._finished; }
          if (String(seen) !== String(d.finished.id)) {
            try { sessionStorage.setItem('pilot-finished', d.finished.id); } catch (e) { /* this page only */ } pilot._finished = d.finished.id;
            if (seen !== null || !pilot._firstBeatDone) {
              const t = document.createElement('div'); t.className = 'toast' + (d.finished.ok ? '' : ' err');
              t.textContent = (d.finished.who || 'Your team') + (d.finished.ok ? ' finished: ' : ' could not do: ') + d.finished.title;
              const a = document.createElement('a'); a.href = d.finished.url; a.textContent = d.finished.ok ? 'Open result' : 'See why'; t.appendChild(a);
              document.body.appendChild(t); setTimeout(() => t.remove(), 9000);
            }
          }
        }
        pilot._firstBeatDone = true;
        document.dispatchEvent(new CustomEvent('pilot:pulse', { detail: d }));
      } catch (err) {
        if (++fails > 2) { $('#live-dot')?.classList.add('off'); if ($('#live-text')) $('#live-text').textContent = 'Reconnecting'; }
      } finally { busy = false; }
    };
    const fast = ['simulator', 'inbox', 'office', 'overview'].includes(page);
    setInterval(beat, fast ? 3000 : 6000);
    setTimeout(beat, 600);
  }

  // Live chat threads (inbox and test phone): <div data-thread="url">
  $$('[data-thread]').forEach((box) => {
    let last = '';
    const load = async () => {
      if (!box.dataset.thread) return;
      try {
        const html = await (await pilot.get(box.dataset.thread)).text();
        if (html !== last) {
          const nearBottom = box.scrollHeight - box.scrollTop - box.clientHeight < 140 || last === '';
          box.innerHTML = html; last = html;
          if (nearBottom) box.scrollTop = box.scrollHeight;
        }
      } catch (e) { /* retry on next tick */ }
    };
    box._reload = load; load(); setInterval(load, 2500);
  });

  // Chat send forms: <form data-send="url" data-target="#thread">
  $$('form[data-send]').forEach((form) => {
    const input = $('textarea, input[name=text]', form);
    const submit = async () => {
      const text = input.value.trim(); if (!text) return;
      const data = Object.fromEntries(new FormData(form).entries()); data.text = text;
      input.value = '';
      const res = await pilot.post(form.dataset.send, data);
      if (!res.ok) { pilot.toast('Could not send. Please check the details and try again.', true); input.value = text; return; }
      const box = $(form.dataset.target); box?._reload && box._reload();
    };
    form.addEventListener('submit', (e) => { e.preventDefault(); submit(); });
    input.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); submit(); } });
  });

  // Lead board: cards are picked up and thrown between columns by motion.js (pointer-based, 1:1, with momentum).

  // ---- Reports from the team: everyone reports when they finish work ----
  const repBtn = $('#rep-btn');
  if (repBtn) {
    const pop = $('#rep-pop'), list = $('#rep-list'), badge = $('#rep-n');
    let seen = Number(sessionStorage.getItem('pilot-rep-seen') || 0), first = true;
    const esc2 = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    async function loadReports() {
      try {
        const d = await (await pilot.get(repBtn.dataset.url)).json();
        if (d.presence) pilot.presence?.(d.presence);
        document.dispatchEvent(new CustomEvent('pilot:reports', { detail: d.reports }));
        badge.hidden = !d.unread; badge.textContent = d.unread > 9 ? '9+' : d.unread;
        list.innerHTML = d.reports.length ? d.reports.map((r) => `<a class="rep-item ${r.read ? '' : 'new'}" href="${r.url || '#'}" data-id="${r.id}">
            <span class="rep-av" style="--c:${esc2(r.color || '#54C8FF')}">${esc2((r.who || '?')[0])}</span>
            <span class="rep-body"><b>${esc2(r.who || 'Someone')}</b> <span class="muted small">${esc2(r.ago)} ago</span><span class="rep-t ${r.kind === 'failed' ? 'bad' : ''}">${esc2(r.title)}</span>${r.summary ? `<span class="rep-s">${esc2(r.summary)}</span>` : ''}</span></a>`).join('')
          : '<p class="muted small">No reports yet. When someone finishes a task, their report appears here.</p>';
        const newest = d.reports[0]?.id || 0;
        if (!first && newest > seen && !d.reports[0].read) pilot.toast(`${d.reports[0].who}: ${d.reports[0].title}`);
        first = false; seen = Math.max(seen, newest); sessionStorage.setItem('pilot-rep-seen', seen);
      } catch (e) { /* next round */ }
    }
    repBtn.addEventListener('click', (e) => { e.stopPropagation(); pop.hidden = !pop.hidden; repBtn.setAttribute('aria-expanded', String(!pop.hidden)); if (!pop.hidden) loadReports(); });
    document.addEventListener('click', (e) => { if (!pop.hidden && !e.target.closest('.rep-wrap')) { pop.hidden = true; repBtn.setAttribute('aria-expanded', 'false'); } });
    list.addEventListener('click', (e) => { const a = e.target.closest('[data-id]'); if (a) pilot.post(repBtn.dataset.read, { id: Number(a.dataset.id) }); });
    $('#rep-all').addEventListener('click', async () => { await pilot.post(repBtn.dataset.read, {}); loadReports(); });
    loadReports(); setInterval(() => { if (!document.hidden) loadReports(); }, 30000);
  }

  // ---- View options (text size, full screen, theme, sign out) in one small popover ----
  const viewBtn = $('#view-btn');
  if (viewBtn) {
    const pop = $('#view-pop');
    viewBtn.addEventListener('click', (e) => { e.stopPropagation(); pop.hidden = !pop.hidden; viewBtn.setAttribute('aria-expanded', String(!pop.hidden)); });
    document.addEventListener('click', (e) => { if (!pop.hidden && !e.target.closest('.view-wrap')) { pop.hidden = true; viewBtn.setAttribute('aria-expanded', 'false'); } });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !pop.hidden) { pop.hidden = true; viewBtn.setAttribute('aria-expanded', 'false'); viewBtn.focus(); } });
  }

  // ---- AI replies switch: off = the AI team stops replying and following up by itself ----
  const aiSw = $('#ai-sw button[role=switch]');
  if (aiSw) {
    aiSw.addEventListener('click', async () => {
      const on = aiSw.getAttribute('aria-checked') !== 'true';
      aiSw.disabled = true;
      try {
        const res = await pilot.post(aiSw.dataset.url, { on });
        if (!res.ok) throw new Error((await res.json().catch(() => ({}))).message || 'Could not switch AI replies.');
        const d = await res.json();
        aiSw.setAttribute('aria-checked', String(d.on));
        aiSw.closest('.ai-sw').classList.toggle('on', d.on);
        aiSw.title = d.on ? 'AI replies are on: the AI team answers chats and follows up by itself. Click to stop.' : 'AI replies are off: no automatic replies or follow-ups. Click to turn on.';
        pilot.toast(d.on ? 'AI replies on. The AI team answers new messages again.' : 'AI replies off. The AI will not reply or follow up by itself until you switch it on.' + (d.cancelled ? ` ${d.cancelled} queued AI message${d.cancelled > 1 ? 's were' : ' was'} stopped.` : ''));
      } catch (e) { pilot.toast(e.message, true); }
      aiSw.disabled = false;
    });
  }

  // ---- In office / away ----
  const presBtn = $('#pres-btn');
  pilot.presence = (p) => {
    if (!p) return;
    document.dispatchEvent(new CustomEvent('pilot:presence', { detail: p }));
    if (!presBtn) return;
    presBtn.classList.toggle('away', !!p.away);
    $('#pres-text').innerHTML = p.away ? 'Away<span class="pill-x"> · back ' + String(p.back).replace(/[&<>"]/g, '') + '</span>' : 'In office';
    $('#pres-out').hidden = !!p.away; $('#pres-in').hidden = !p.away;
    if (p.away) $('#pres-info').textContent = `Away for ${p.since}. The AI is covering ${p.covered} chat(s); ${p.waiting} message(s) waiting for you.`;
  };
  if (presBtn) {
    const pop = $('#pres-pop');
    const show = (text) => { const t = document.createElement('div'); t.className = 'toast long'; t.textContent = text; document.body.appendChild(t); setTimeout(() => t.remove(), 12000); t.addEventListener('click', () => t.remove()); };
    async function set(body) {
      const res = await pilot.post(presBtn.dataset.url, body); const d = await res.json().catch(() => ({}));
      if (!res.ok) { pilot.toast(d.error || d.message || 'Could not update.', true); return; }
      pop.hidden = true; presBtn.setAttribute('aria-expanded', 'false'); pilot.presence(d.presence); show(d.text);
    }
    presBtn.addEventListener('click', (e) => { e.stopPropagation(); pop.hidden = !pop.hidden; presBtn.setAttribute('aria-expanded', String(!pop.hidden)); });
    document.addEventListener('click', (e) => { if (!pop.hidden && !e.target.closest('.pres-wrap')) { pop.hidden = true; presBtn.setAttribute('aria-expanded', 'false'); } });
    $$('.pres-quick [data-note]').forEach((b) => b.addEventListener('click', () => {
      $('#pres-note').value = b.dataset.note;
      if (b.dataset.day) { $('#pres-day').value = 'tomorrow'; $('#pres-time').value = (document.body.dataset.workStart || '09:00'); }
      else { const d = new Date(Date.now() + Number(b.dataset.in) * 60000); $('#pres-day').value = d.getDate() !== new Date().getDate() ? 'tomorrow' : 'today'; $('#pres-time').value = String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0'); }
    }));
    $('#pres-leave').addEventListener('click', () => set({ state: 'away', back_at: $('#pres-time').value || null, back_day: $('#pres-day').value, note: $('#pres-note').value }));
    $('#pres-back').addEventListener('click', () => set({ state: 'in' }));
  }

  // ---- Strips that scroll sideways (tabs, chat filters): mouse wheel scrolls them, edges fade when there is more ----
  function hscroll(el) {
    if (el.dataset.hscrollOn) return; el.dataset.hscrollOn = '1'; el.setAttribute('data-hscroll', '');
    const mark = () => { const max = el.scrollWidth - el.clientWidth; el.classList.toggle('more-l', el.scrollLeft > 2); el.classList.toggle('more-r', max - el.scrollLeft > 2); };
    el.addEventListener('wheel', (e) => { if (el.scrollWidth <= el.clientWidth || Math.abs(e.deltaX) > Math.abs(e.deltaY)) return; e.preventDefault(); el.scrollLeft += e.deltaY; }, { passive: false });
    el.addEventListener('scroll', mark, { passive: true });
    new ResizeObserver(mark).observe(el); new MutationObserver(mark).observe(el, { childList: true, subtree: true });
    const on = el.querySelector('.on'); if (on) on.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    mark();
  }
  const scanStrips = () => $$('.tab-list, .wa-filters, [data-hscroll]').forEach(hscroll);
  scanStrips(); new MutationObserver(scanStrips).observe(document.body, { childList: true, subtree: false });
  window.addEventListener('load', scanStrips);
})();

// Shift + O anywhere: straight into the 3D office, full view.
document.addEventListener('keydown', (e) => {
  if (!e.shiftKey || e.metaKey || e.ctrlKey || e.altKey || (e.key !== 'O' && e.key !== 'o')) return;
  if (e.target.closest && e.target.closest('input, textarea, select, [contenteditable]')) return;
  const a = document.querySelector('.office-pill'); if (a) { e.preventDefault(); location.href = a.href; }
});
