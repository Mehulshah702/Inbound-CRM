/* Pilot lock screen: animated themes, passcode keypad, fingerprint / face (passkeys) and password. */
(function () {
  const $ = (s, r) => (r || document).querySelector(s);
  const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
  const html = document.documentElement;
  const lock = $('#lock');
  const reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  const csrf = $('meta[name=csrf-token]').content;

  // ---------- Pilot info: the highlights take turns ----------
  const feats = $$('#feats li'); let fi = 0;
  const lightUp = () => { feats.forEach((li, i) => li.classList.toggle('on', i === fi)); fi = (fi + 1) % feats.length; };
  if (feats.length) { lightUp(); if (!reduce) setInterval(lightUp, 3200); }
  const note = (s) => { const n = $('#note'); n.textContent = s; n.classList.add('show'); clearTimeout(n._t); n._t = setTimeout(() => n.classList.remove('show'), 4800); };
  $('#forgot').addEventListener('click', () => note('Ask your Director to set a new password (Settings → Team). The Director can reset theirs from the Mac with the Pilot folder.'));
  const oc = $('#other-co');
  if (oc) oc.addEventListener('click', () => { show('password'); const r = $('#co-row'); r.hidden = false; $('#company').focus(); $('#company').select(); });

  // ---------- Live backgrounds ----------
  const cv = $('#bg'), ctx = cv.getContext('2d');
  let W = 0, H = 0, DPR = 1, raf = 0, t0 = performance.now(), parts = [];
  const resize = () => { DPR = Math.min(1.5, window.devicePixelRatio || 1); W = innerWidth; H = innerHeight; cv.width = W * DPR; cv.height = H * DPR; ctx.setTransform(DPR, 0, 0, DPR, 0, 0); seed(); };
  const seed = () => { const n = Math.round(Math.min(110, W * H / 14000)); parts = Array.from({ length: n }, () => ({ x: Math.random() * W, y: Math.random() * H, vx: (Math.random() - .5) * .35, vy: (Math.random() - .5) * .35, r: Math.random() * 1.6 + .6 })); };
  const css = (v) => getComputedStyle(html).getPropertyValue(v).trim();
  const DRAW = {
    // NVIDIA-like: a glowing green mesh rolling towards you over black, with a scan line
    neon(s) {
      const acc = css('--acc') || '#76b900';
      ctx.fillStyle = '#020403'; ctx.fillRect(0, 0, W, H);
      const g = ctx.createRadialGradient(W / 2, H * .62, 0, W / 2, H * .62, Math.max(W, H) * .7);
      g.addColorStop(0, 'rgba(118,185,0,.16)'); g.addColorStop(1, 'rgba(0,0,0,0)'); ctx.fillStyle = g; ctx.fillRect(0, 0, W, H);
      const rows = 26, cols = 46, hor = H * .42;
      ctx.lineWidth = 1;
      for (let r = 0; r < rows; r++) {
        const z = (r + (s * .35) % 1) / rows; const p = z * z; const y0 = hor + p * (H - hor) * 1.25;
        ctx.beginPath();
        for (let c = 0; c <= cols; c++) {
          const u = c / cols - .5; const x = W / 2 + u * W * (0.25 + p * 2.2);
          const y = y0 - Math.sin(u * 7 + s * 1.3 + r * .45) * 26 * p - Math.cos(u * 3 - s * .8) * 14 * p;
          c ? ctx.lineTo(x, y) : ctx.moveTo(x, y);
        }
        ctx.strokeStyle = `rgba(118,185,0,${0.08 + p * .55})`; ctx.shadowColor = acc; ctx.shadowBlur = p * 10; ctx.stroke();
      }
      ctx.shadowBlur = 0;
      for (let c = 0; c <= cols; c += 2) {
        const u = c / cols - .5; ctx.beginPath(); ctx.moveTo(W / 2 + u * W * .25, hor); ctx.lineTo(W / 2 + u * W * 2.45, H * 1.3);
        ctx.strokeStyle = 'rgba(118,185,0,.07)'; ctx.stroke();
      }
      const sy = hor + ((s * .12) % 1) * (H - hor);
      const sg = ctx.createLinearGradient(0, sy - 60, 0, sy + 30); sg.addColorStop(0, 'rgba(181,242,61,0)'); sg.addColorStop(.7, 'rgba(181,242,61,.10)'); sg.addColorStop(.75, 'rgba(181,242,61,.16)'); sg.addColorStop(1, 'rgba(181,242,61,0)');
      ctx.fillStyle = sg; ctx.fillRect(0, sy - 60, W, 90);
      for (const p of parts.slice(0, 40)) { p.y -= .25; if (p.y < 0) p.y = H; ctx.fillStyle = `rgba(181,242,61,${.15 + p.r * .12})`; ctx.fillRect(p.x, p.y, 1.2, 1.2); }
    },
    // Soft moving northern lights
    aurora(s) {
      ctx.fillStyle = '#05060f'; ctx.fillRect(0, 0, W, H);
      ctx.globalCompositeOperation = 'lighter';
      const blobs = [['124,92,255', .32, .3, .9], ['62,230,193', .7, .55, 1.3], ['255,92,180', .5, .2, .7], ['60,140,255', .2, .75, 1.1]];
      blobs.forEach(([c, bx, by, sp], i) => {
        const x = W * (bx + Math.sin(s * .15 * sp + i) * .18), y = H * (by + Math.cos(s * .12 * sp + i * 2) * .14), r = Math.max(W, H) * (.38 + Math.sin(s * .2 + i) * .05);
        const g = ctx.createRadialGradient(x, y, 0, x, y, r); g.addColorStop(0, `rgba(${c},.42)`); g.addColorStop(1, `rgba(${c},0)`); ctx.fillStyle = g; ctx.fillRect(0, 0, W, H);
      });
      for (let k = 0; k < 3; k++) {
        ctx.beginPath();
        for (let x = 0; x <= W; x += 12) { const y = H * (.3 + k * .08) + Math.sin(x / 180 + s * .6 + k) * 40 + Math.sin(x / 70 - s * .9) * 10; x ? ctx.lineTo(x, y) : ctx.moveTo(x, y); }
        ctx.strokeStyle = `rgba(${k ? '62,230,193' : '124,92,255'},.18)`; ctx.lineWidth = 18 - k * 4; ctx.stroke();
      }
      ctx.globalCompositeOperation = 'source-over';
    },
    // A living network of points
    particles() {
      ctx.fillStyle = '#040a16'; ctx.fillRect(0, 0, W, H);
      const maxD = 130;
      for (const p of parts) { p.x += p.vx; p.y += p.vy; if (p.x < 0 || p.x > W) p.vx *= -1; if (p.y < 0 || p.y > H) p.vy *= -1; }
      for (let i = 0; i < parts.length; i++) for (let j = i + 1; j < parts.length; j++) {
        const a = parts[i], b = parts[j], dx = a.x - b.x, dy = a.y - b.y, dd = dx * dx + dy * dy;
        if (dd < maxD * maxD) { ctx.strokeStyle = `rgba(61,155,255,${(1 - Math.sqrt(dd) / maxD) * .35})`; ctx.lineWidth = 1; ctx.beginPath(); ctx.moveTo(a.x, a.y); ctx.lineTo(b.x, b.y); ctx.stroke(); }
      }
      for (const p of parts) { ctx.fillStyle = 'rgba(143,211,255,.85)'; ctx.beginPath(); ctx.arc(p.x, p.y, p.r, 0, Math.PI * 2); ctx.fill(); }
    },
    // Layered light ribbons
    waves(s) {
      const g = ctx.createLinearGradient(0, 0, 0, H); g.addColorStop(0, '#021018'); g.addColorStop(1, '#03263a'); ctx.fillStyle = g; ctx.fillRect(0, 0, W, H);
      for (let k = 0; k < 7; k++) {
        ctx.beginPath(); const base = H * (.45 + k * .07), amp = 30 + k * 9, sp = .4 + k * .07;
        for (let x = 0; x <= W; x += 10) { const y = base + Math.sin(x / (220 - k * 12) + s * sp + k) * amp + Math.sin(x / 90 - s * sp * 1.6) * 6; x ? ctx.lineTo(x, y) : ctx.moveTo(x, y); }
        ctx.lineTo(W, H); ctx.lineTo(0, H); ctx.closePath();
        ctx.fillStyle = `rgba(0,194,255,${.035 + k * .012})`; ctx.fill();
        ctx.strokeStyle = `rgba(124,240,255,${.12 + k * .03})`; ctx.lineWidth = 1.2; ctx.stroke();
      }
    },
  };
  const frame = (now) => {
    const th = html.dataset.lock; const fn = DRAW[th];
    if (fn) fn((now - t0) / 1000);
    if (!reduce && fn && !document.hidden) raf = requestAnimationFrame(frame);
  };
  const start = () => { cancelAnimationFrame(raf); if (html.dataset.lock === 'classic') return; raf = requestAnimationFrame(frame); };
  addEventListener('resize', () => { resize(); start(); });
  document.addEventListener('visibilitychange', () => { if (!document.hidden) start(); });
  resize(); start();
  const markTheme = () => $$('.themes button').forEach((b) => b.setAttribute('aria-checked', String(b.dataset.theme === html.dataset.lock)));
  $$('.themes button').forEach((b) => b.addEventListener('click', () => { html.dataset.lock = b.dataset.theme; try { localStorage.setItem('pilot-lock-theme', b.dataset.theme); } catch (_) { /* this visit only */ } markTheme(); start(); }));
  markTheme();

  // ---------- Ways to sign in ----------
  const show = (way) => {
    $$('.way').forEach((p) => { p.hidden = p.dataset.pane !== way; });
    $$('.ways button').forEach((b) => { b.classList.toggle('on', b.dataset.way === way); b.setAttribute('aria-selected', String(b.dataset.way === way)); });
    if (way === 'password') setTimeout(() => ($('#f input[name=email]:not([type=hidden])') || $('#f input[name=password]'))?.focus(), 50);
  };
  $$('.ways button').forEach((b) => b.addEventListener('click', () => show(b.dataset.way)));
  show(lock.dataset.start);

  const shake = () => { const w = $('#who'); w.classList.remove('shake'); void w.offsetWidth; w.classList.add('shake'); if (navigator.vibrate) navigator.vibrate(120); };
  const success = (url) => { lock.classList.remove('busy'); lock.classList.add('ok'); setTimeout(() => { location.href = url; }, reduce ? 50 : 650); };
  const post = async (url, body) => {
    const r = await fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify(body) });
    const j = await r.json().catch(() => ({})); if (!r.ok) { const e = new Error(j.error || j.message || 'Something went wrong.'); e.data = j; throw e; } return j;
  };

  // ---------- Passcode: only dots are shown, never the digits. Type it, or open the keypad (its keys show no trace). ----------
  const len = Number(lock.dataset.pinLen) || 0;
  if (len) {
    let busy = false;
    const inp = $('#pin-in'), dots = $$('#dots i'), msg = $('#pin-msg'), pad = $('#pad');
    const paint = () => dots.forEach((dot, i) => dot.classList.toggle('on', i < inp.value.length));
    const focus = () => { if (!$('[data-pane=pin]').hidden) inp.focus({ preventScroll: true }); };
    const submit = async () => {
      if (busy || inp.value.length !== len) return;
      busy = true; lock.classList.add('busy'); inp.blur();
      try { const j = await post(lock.dataset.pinUrl, { email: lock.dataset.email, pin: inp.value }); $('#dots').classList.add('ok'); success(j.url); }
      catch (err) { lock.classList.remove('busy'); shake(); msg.textContent = err.message; inp.value = ''; setTimeout(paint, 250); busy = false; if (err.data && err.data.locked) setTimeout(() => show('password'), 1600); else focus(); }
    };
    inp.addEventListener('input', () => { inp.value = inp.value.replace(/\D/g, '').slice(0, len); msg.textContent = ''; paint(); if (inp.value.length === len) submit(); });
    const press = (k) => { if (busy) return; if (k === 'del') inp.value = inp.value.slice(0, -1); else if (inp.value.length < len) inp.value += k; inp.dispatchEvent(new Event('input')); };
    pad.addEventListener('click', (e) => { const b = e.target.closest('[data-k]'); if (b) press(b.dataset.k); });
    const setPad = (on) => { pad.hidden = !on; $('#pad-toggle').textContent = on ? 'Hide keypad' : 'Show keypad'; $('#pin-hint').hidden = on; try { localStorage.setItem('pilot-lock-pad', on ? '1' : '0'); } catch (_) { /* this visit only */ } };
    $('#pad-toggle').addEventListener('click', () => setPad(pad.hidden));
    let padPref = null; try { padPref = localStorage.getItem('pilot-lock-pad'); } catch (_) { /* default */ }
    setPad(padPref === '1' || (padPref === null && matchMedia('(pointer: coarse)').matches));
    document.addEventListener('keydown', (e) => { if (!$('[data-pane=pin]').hidden && document.activeElement !== inp && /^\d$/.test(e.key) && !e.target.matches('input, textarea')) focus(); });
    $$('.ways button').forEach((b) => b.addEventListener('click', () => { if (b.dataset.way === 'pin') setTimeout(focus, 60); }));
    setTimeout(focus, 300);
  }

  // ---------- Fingerprint / face (passkeys) ----------
  const b64u = (buf) => btoa(String.fromCharCode(...new Uint8Array(buf))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  const unb64u = (s) => Uint8Array.from(atob(s.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((s.length + 3) % 4)), (c) => c.charCodeAt(0));
  let keyBusy = false;
  async function passkey(anyone, kind) {
    const m = $(`[data-msg="${kind || 'finger'}"]`);
    if (lock.dataset.secure !== '1') { if (m) m.textContent = 'Fingerprint and face need a secure address.'; if (lock.dataset.alt) note('Open ' + lock.dataset.alt.replace(/\/login$/, '') + ' to use fingerprint or face.'); return; }
    if (!window.PublicKeyCredential) { if (m) m.textContent = 'This browser cannot use fingerprint or face.'; return; }
    if (keyBusy) return; keyBusy = true; lock.classList.add('busy'); if (m) { m.className = 'msg soft'; m.textContent = kind === 'face' ? 'Look at the camera…' : 'Touch the sensor…'; }
    try {
      const o = await post(lock.dataset.keyOpts, { email: anyone ? '' : lock.dataset.email });
      const cred = await navigator.credentials.get({ publicKey: { challenge: unb64u(o.challenge), rpId: o.rpId, timeout: o.timeout, userVerification: 'required',
        allowCredentials: (o.allow || []).map((c) => ({ type: 'public-key', id: unb64u(c.id) })) } });
      const r = cred.response;
      const j = await post(lock.dataset.keyUrl, { id: b64u(cred.rawId), clientDataJSON: b64u(r.clientDataJSON), authenticatorData: b64u(r.authenticatorData), signature: b64u(r.signature) });
      if (m) m.textContent = 'Welcome back.'; success(j.url);
    } catch (err) {
      lock.classList.remove('busy');
      const txt = err.name === 'NotAllowedError' ? 'Cancelled or timed out. Tap the icon to try again.' : err.message;
      if (m) { m.className = 'msg'; m.textContent = txt; } else note(txt);
      if (err.name !== 'NotAllowedError') shake();
    }
    keyBusy = false;
  }
  $$('[data-scan]').forEach((b) => b.addEventListener('click', () => passkey(false, b.dataset.scan)));
  $('#key-any')?.addEventListener('click', () => { show('finger'); passkey(true, 'finger'); });
})();
