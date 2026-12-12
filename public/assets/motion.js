/* Pilot Business Suite 11.8 — motion.
   A small spring engine and the interactions built on it. Springs use Apple's two parameters:
   damping ratio (1 = no overshoot) and response (seconds). Every animation starts from the value
   on screen and keeps its velocity when it is redirected, so anything can be grabbed or reversed
   mid-flight. Gestures track 1:1, hand their release velocity to the spring, and use momentum
   projection to decide where things land. With "reduce motion" on, movement becomes a short fade. */
(function () {
  'use strict';
  const reduce = window.matchMedia ? matchMedia('(prefers-reduced-motion: reduce)') : { matches: false };
  const TAU = Math.PI * 2;

  // ---------- Spring ----------
  class Spring {
    constructor(value, o) { this.value = value; this.velocity = 0; this.target = value; this.configure(o || {}); }
    configure(o) { if (o.damping != null) this.damping = o.damping; else if (this.damping == null) this.damping = 1; if (o.response != null) this.response = o.response; else if (this.response == null) this.response = 0.35; }
    step(dt) {
      const k = (TAU / this.response) ** 2, c = (4 * Math.PI * this.damping) / this.response;
      this.velocity += (-k * (this.value - this.target) - c * this.velocity) * dt;
      this.value += this.velocity * dt;
    }
    settled(eps) { return Math.abs(this.value - this.target) < eps && Math.abs(this.velocity) < eps * 12; }
  }
  const EPS = { x: 0.1, y: 0.1, w: 0.1, h: 0.1, scale: 0.0005, opacity: 0.002, blur: 0.02, v: 0.01 };
  const REST = { x: 0, y: 0, scale: 1, opacity: 1, blur: 0 };

  // Apple's momentum projection (exponential deceleration), velocity in px/s.
  const project = (v, rate = 0.998) => ((v / 1000) * rate) / (1 - rate);
  // Rubber-banding: the further past the edge, the less it follows.
  const rubberband = (over, dim, c = 0.55) => { const r = (Math.abs(over) * dim * c) / (dim + c * Math.abs(over)); return over < 0 ? -r : r; };

  // ---------- Animator: one set of springs per element ----------
  const states = new Map();
  const memo = new WeakMap(); // last values shown, so the next animation starts from the screen
  let raf = 0, last = 0;
  function applyDefault(el, v) {
    const t = [];
    if (v.x || v.y) t.push(`translate3d(${v.x.toFixed(2)}px,${v.y.toFixed(2)}px,0)`);
    if (v.scale !== 1) t.push(`scale(${v.scale.toFixed(4)})`);
    el.style.transform = t.join(' ');
    el.style.opacity = v.opacity >= 0.999 ? '' : Math.max(0, v.opacity).toFixed(3);
    el.style.filter = v.blur > 0.05 ? `blur(${v.blur.toFixed(2)}px)` : '';
  }
  function state(el, apply) {
    let s = states.get(el);
    if (!s) {
      s = { springs: {}, apply: apply || applyDefault, waiters: [] };
      states.set(el, s);
    }
    if (apply) s.apply = apply;
    return s;
  }
  function values(s, el) { const v = Object.assign({}, REST); for (const k in s.springs) v[k] = s.springs[k].value; return v; }
  function tick(now) {
    const dt = Math.min(0.064, (now - (last || now)) / 1000) || 1 / 60; last = now;
    const steps = Math.max(1, Math.ceil(dt / (1 / 240))), h = dt / steps;
    for (const [el, s] of states) {
      let moving = false;
      for (const k in s.springs) {
        const sp = s.springs[k];
        if (sp.held) continue;
        for (let i = 0; i < steps; i++) sp.step(h);
        if (sp.settled(EPS[k] || 0.01)) { sp.value = sp.target; sp.velocity = 0; } else moving = true;
      }
      const shown = values(s); s.apply(el, shown); memo.set(el, shown);
      if (!moving && !Object.values(s.springs).some((sp) => sp.held)) {
        states.delete(el);
        if (s.restoreTransition !== undefined) el.style.transition = s.restoreTransition;
        const w = s.waiters; s.waiters = [];
        w.forEach((f) => f());
      }
    }
    raf = states.size ? requestAnimationFrame(tick) : 0;
    if (!raf) last = 0;
  }
  const kick = () => { if (!raf) raf = requestAnimationFrame(tick); };

  /** Spring element properties to targets. opts: { damping, response, from, velocity, apply }.
      Returns a promise that resolves when the element comes to rest. */
  function animate(el, to, opts) {
    opts = opts || {};
    const s = state(el, opts.apply);
    if (s.restoreTransition === undefined && !opts.apply) { s.restoreTransition = el.style.transition; el.style.transition = 'none'; }
    const quick = reduce.matches && !opts.force;
    for (const k in s.springs) s.springs[k].held = false; // a new animation takes over from any drag
    for (const k in to) {
      let sp = s.springs[k];
      const seen = memo.get(el);
      const start = opts.from && opts.from[k] != null ? opts.from[k] : (sp ? sp.value : (seen && seen[k] != null ? seen[k] : (REST[k] != null ? REST[k] : to[k])));
      if (!sp) sp = s.springs[k] = new Spring(start, opts);
      else { sp.configure(opts); if (opts.from && opts.from[k] != null) { sp.value = opts.from[k]; sp.velocity = 0; } }
      sp.held = false;
      sp.target = to[k];
      if (opts.velocity && opts.velocity[k] != null) sp.velocity = opts.velocity[k];
      if (quick && k !== 'opacity') { sp.value = sp.target; sp.velocity = 0; }
      if (quick && k === 'opacity') sp.configure({ damping: 1, response: 0.2 });
    }
    kick();
    return new Promise((res) => s.waiters.push(res));
  }
  /** Set values immediately (1:1 tracking during a drag). The springs stay put until animate() is called. */
  function set(el, vals, apply) {
    const s = state(el, apply);
    if (s.restoreTransition === undefined && !apply) { s.restoreTransition = el.style.transition; el.style.transition = 'none'; }
    for (const k in vals) {
      const sp = s.springs[k] || (s.springs[k] = new Spring(vals[k]));
      sp.value = sp.target = vals[k]; sp.velocity = 0; sp.held = true;
    }
    const shown = values(s); s.apply(el, shown); memo.set(el, shown);
    kick();
  }
  function current(el) { const s = states.get(el); return s ? values(s) : null; }
  function stop(el, clear) {
    const s = states.get(el); states.delete(el);
    if (s && s.restoreTransition !== undefined) el.style.transition = s.restoreTransition;
    if (clear) { el.style.transform = ''; el.style.opacity = ''; el.style.filter = ''; }
  }
  /** Spring a plain number; onUpdate(value) every frame. */
  function value(from, to, opts, onUpdate) {
    const holder = {};
    return animate(holder, { v: to }, Object.assign({}, opts, { from: { v: from }, apply: (_, v) => onUpdate(v.v), force: true }));
  }
  /** Measure, mutate, then spring each element from where it was to where it is (FLIP). */
  function flip(els, mutate, opts) {
    const before = new Map(els.map((e) => [e, e.getBoundingClientRect()]));
    mutate();
    els.forEach((e) => {
      if (!e.isConnected) return;
      const a = before.get(e), b = e.getBoundingClientRect();
      const cur = current(e) || { x: 0, y: 0 };
      const z = zoomOf(e), dx = (a.left - b.left) / z + (cur.x || 0), dy = (a.top - b.top) / z + (cur.y || 0);
      if (Math.abs(dx) < 0.5 && Math.abs(dy) < 0.5) return;
      animate(e, { x: 0, y: 0 }, Object.assign({ damping: 1, response: 0.35 }, opts, { from: { x: dx, y: dy } }));
    });
  }
  const velocityOf = (hist) => {
    const now = performance.now(); const recent = hist.filter((p) => now - p.t < 100);
    if (recent.length < 2) return { x: 0, y: 0 };
    const a = recent[0], b = recent[recent.length - 1], dt = Math.max(0.008, (b.t - a.t) / 1000);
    return { x: (b.x - a.x) / dt, y: (b.y - a.y) / dt };
  };

  // Effective CSS zoom of an element (the app's size setting is `zoom` on <body>).
  const zoomOf = (el) => (el && el.currentCSSZoom) || parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--z')) || 1;

  window.pilotMotion = { Spring, animate, set, stop, current, value, flip, project, rubberband, velocityOf, reduce, zoomOf };
  const M = window.pilotMotion;

  // ---------- Selection indicators that glide (sidebar, tabs, settings, segmented controls) ----------
  function inkGroup(box, itemSel, key) {
    if (!box || box.dataset.ink) return; box.dataset.ink = '1';
    box.classList.add('has-ink');
    const ink = document.createElement('span'); ink.className = 'ink'; ink.setAttribute('aria-hidden', 'true'); box.prepend(ink);
    const apply = (el, v) => { el.style.transform = `translate3d(${v.x.toFixed(2)}px,${v.y.toFixed(2)}px,0)`; el.style.width = Math.max(0, v.w).toFixed(2) + 'px'; el.style.height = Math.max(0, v.h).toFixed(2) + 'px'; };
    // Layout positions (offsetLeft/Top), not screen rectangles: the app's size setting uses CSS zoom, and screen
    // rectangles are zoomed while the indicator's own pixels are zoomed again (it drifted further down the list).
    const rectOf = (item) => {
      if (item.offsetParent === box) return { x: item.offsetLeft, y: item.offsetTop, w: item.offsetWidth, h: item.offsetHeight };
      const z = zoomOf(box), b = box.getBoundingClientRect(), r = item.getBoundingClientRect();
      return { x: (r.left - b.left) / z + box.scrollLeft, y: (r.top - b.top) / z + box.scrollTop, w: r.width / z, h: r.height / z };
    };
    const active = () => Array.from(box.querySelectorAll(itemSel)).find((i) => i.classList.contains('on') && i.offsetParent !== null);
    let shown = null;
    const place = (anim) => {
      const on = active();
      ink.style.opacity = on ? '' : '0';
      if (!on) { shown = null; return; }
      const r = rectOf(on);
      if (anim && shown) M.animate(ink, r, { damping: 1, response: 0.32, apply, force: false });
      else M.set(ink, r, apply), M.stop(ink);
      shown = on;
    };
    // Continuity across page loads: start from where the selection was on the previous screen.
    const on = active();
    let prevKey = null;
    if (key) { try { prevKey = sessionStorage.getItem('pilot-ink-' + key); sessionStorage.setItem('pilot-ink-' + key, on ? (on.getAttribute('href') || on.textContent.trim()) : ''); } catch (e) { /* this page only */ } }
    const prev = prevKey && Array.from(box.querySelectorAll(itemSel)).find((i) => (i.getAttribute('href') || i.textContent.trim()) === prevKey);
    if (on && prev && prev !== on && !reduce.matches) {
      M.set(ink, rectOf(prev), apply); M.stop(ink); shown = prev;
      requestAnimationFrame(() => place(true));
    } else place(false);
    new MutationObserver((ms) => { if (ms.some((m) => m.target !== ink)) place(true); }).observe(box, { attributes: true, attributeFilter: ['class'], subtree: true, childList: true });
    let size = box.offsetWidth + 'x' + box.offsetHeight;
    if (window.ResizeObserver) new ResizeObserver(() => { const n = box.offsetWidth + 'x' + box.offsetHeight; if (n !== size) { size = n; place(false); } }).observe(box);
    window.addEventListener('resize', () => place(false));
  }
  function scanInk() {
    inkGroup(document.querySelector('.side .nav'), 'a', 'nav');
    // (tabs: the open page is drawn as part of the page itself, no gliding indicator)
    document.querySelectorAll('.set-nav').forEach((b) => inkGroup(b, 'button'));
    document.querySelectorAll('.seg').forEach((b) => { if (b.querySelector(':scope > a, :scope > button')) inkGroup(b, ':scope > a, :scope > button'); });
  }

  // ---------- Popovers and menus: spring out of their button, back into it ----------
  const POP = '.menu, .rep-pop';
  function popOrigin(el) {
    const wrap = el.parentElement; const btn = wrap && wrap.querySelector('button, .btn, .pill');
    if (!btn || btn === el) return;
    const z = zoomOf(el), b = btn.getBoundingClientRect(), r = el.getBoundingClientRect();
    el.style.transformOrigin = `${Math.max(0, Math.min(r.width, b.left + b.width / 2 - r.left)) / z}px ${b.top < r.top ? 0 : r.height / z}px`;
  }
  function popOpen(el) {
    el.classList.remove('leaving'); el.style.removeProperty('display');
    el._disp = getComputedStyle(el).display;
    const wasLeaving = el._pop === 'closing';
    el._pop = 'open';
    popOrigin(el);
    M.animate(el, { scale: 1, opacity: 1, y: 0 }, wasLeaving ? { damping: 1, response: 0.3 } : { damping: 1, response: 0.3, from: { scale: 0.92, opacity: 0, y: -6 } })
      .then(() => { if (el._pop === 'open') { el.style.transform = ''; el.style.opacity = ''; } });
  }
  function popClose(el) {
    if (el._pop !== 'open') return;
    el._pop = 'closing';
    el.style.setProperty('display', el._disp || 'block', 'important'); el.classList.add('leaving');
    M.animate(el, { scale: 0.95, opacity: 0, y: -4 }, { damping: 1, response: 0.24 }).then(() => {
      if (el._pop !== 'closing') return;
      el._pop = 'closed'; el.classList.remove('leaving'); el.style.removeProperty('display'); el.style.transform = ''; el.style.opacity = '';
    });
  }
  new MutationObserver((ms) => {
    for (const m of ms) {
      const el = m.target;
      if (!(el instanceof HTMLElement) || !el.matches(POP)) continue;
      if (!el.hidden && el._pop !== 'open') popOpen(el);
      else if (el.hidden && el._pop === 'open') popClose(el);
    }
  }).observe(document.documentElement, { attributes: true, attributeFilter: ['hidden'], subtree: true });

  // ---------- Dialogs: materialise from what was pressed, return to it ----------
  let lastPress = null;
  document.addEventListener('pointerdown', (e) => { lastPress = { x: e.clientX, y: e.clientY, t: performance.now() }; }, true);
  if (window.HTMLDialogElement) {
    const P = HTMLDialogElement.prototype, nativeShow = P.showModal, nativeClose = P.close;
    const clear = (d) => { d.style.transform = ''; d.style.opacity = ''; d.style.filter = ''; d.style.transformOrigin = ''; };
    P.showModal = function () {
      if (this.open) {
        if (this._closing) { this._closing = false; this.classList.remove('closing'); M.animate(this, { x: 0, y: 0, scale: 1, opacity: 1, blur: 0 }, { damping: 1, response: 0.35 }).then(() => { if (!this._closing) clear(this); }); }
        return;
      }
      nativeShow.call(this);
      this._closing = false; this.classList.remove('closing');
      const r = this.getBoundingClientRect();
      let dx = 0, dy = 18;
      if (lastPress && performance.now() - lastPress.t < 1200) {
        const z = zoomOf(this);
        dx = ((lastPress.x - (r.left + r.width / 2)) * 0.3) / z; dy = ((lastPress.y - (r.top + r.height / 2)) * 0.3) / z;
        this.style.transformOrigin = `${(lastPress.x - r.left) / z}px ${(lastPress.y - r.top) / z}px`;
        this._from = { x: dx, y: dy };
      } else this._from = null;
      M.animate(this, { x: 0, y: 0, scale: 1, opacity: 1, blur: 0 }, { damping: 1, response: 0.38, from: { x: dx, y: dy, scale: 0.88, opacity: 0, blur: 6 } })
        .then(() => { if (!this._closing && this.open) clear(this); });
    };
    P.close = function (rv) {
      if (!this.open || this._closing) return;
      this._closing = true; this.classList.add('closing');
      const f = this._from || { x: 0, y: 12 };
      M.animate(this, { x: f.x * 0.6, y: f.y * 0.6, scale: 0.9, opacity: 0, blur: 4 }, { damping: 1, response: 0.26 }).then(() => {
        if (!this._closing) return;
        this._closing = false; this.classList.remove('closing'); M.stop(this); clear(this);
        nativeClose.call(this, rv);
      });
    };
    document.addEventListener('cancel', (e) => { if (e.target instanceof HTMLDialogElement && !e.target._closing) { e.preventDefault(); e.target.close(); } }, true);
  }

  // ---------- Toasts: a stack in the corner, enter from the right, swipe right to dismiss ----------
  let stack = null;
  const ensureStack = () => { if (!stack || !stack.isConnected) { stack = document.createElement('div'); stack.id = 'toast-stack'; stack.setAttribute('role', 'status'); stack.setAttribute('aria-live', 'polite'); document.body.appendChild(stack); } return stack; };
  const others = (t) => Array.from(ensureStack().children).filter((x) => x !== t && !x._gone);
  const nativeRemove = Element.prototype.remove;
  function dismiss(t, vx) {
    if (t._gone) return; t._gone = true;
    const w = t.getBoundingClientRect().width;
    const cur = M.current(t) || { x: 0 };
    M.animate(t, { x: w + 48, opacity: 0 }, { damping: 1, response: 0.3, velocity: { x: Math.max(vx || 0, 0) }, from: { x: cur.x || 0 } }).then(() => {
      M.flip(others(t), () => nativeRemove.call(t));
    });
  }
  function enhanceToast(t) {
    if (t._enh) return; t._enh = true;
    const box = ensureStack();
    M.flip(others(t), () => box.prepend(t));
    M.animate(t, { x: 0, opacity: 1, scale: 1 }, { damping: 1, response: 0.38, from: { x: 56, opacity: 0, scale: 0.98 } });
    // Anyone's t.remove() now dismisses with motion; it waits while the pointer is on it.
    t.remove = () => { if (t._held) t._pending = true; else dismiss(t, 0); };
    t.addEventListener('pointerenter', () => { t._held = true; });
    t.addEventListener('pointerleave', () => { t._held = false; if (t._pending && !t._drag) setTimeout(() => { if (!t._held) dismiss(t, 0); }, 1200); });
    t.addEventListener('pointerdown', (e) => {
      if (e.button !== 0 || e.target.closest('a, button')) return;
      const w = t.getBoundingClientRect().width, x0 = e.clientX, hist = [{ x: e.clientX, y: 0, t: performance.now() }];
      let moved = false;
      t.setPointerCapture(e.pointerId); t._drag = true;
      const move = (ev) => {
        const dx = ev.clientX - x0; hist.push({ x: ev.clientX, y: 0, t: performance.now() }); if (hist.length > 8) hist.shift();
        if (Math.abs(dx) > 5) moved = true;
        if (!moved) return;
        t.classList.add('dragging');
        M.set(t, { x: dx > 0 ? dx : M.rubberband(dx, w, 0.4), opacity: 1 });
      };
      const up = () => {
        t.removeEventListener('pointermove', move); t._drag = false; t.classList.remove('dragging');
        if (!moved) return;
        const vx = M.velocityOf(hist).x, x = (M.current(t) || { x: 0 }).x;
        if (x + M.project(vx) > w * 0.5) dismiss(t, vx);
        else M.animate(t, { x: 0 }, { damping: 0.8, response: 0.32, velocity: { x: vx } });
        const stopClick = (ce) => { ce.stopImmediatePropagation(); ce.preventDefault(); };
        t.addEventListener('click', stopClick, { capture: true, once: true }); setTimeout(() => t.removeEventListener('click', stopClick, true), 0);
      };
      t.addEventListener('pointermove', move);
      t.addEventListener('pointerup', up, { once: true }); t.addEventListener('pointercancel', up, { once: true });
    });
  }
  const scanToasts = (root) => (root.matches && root.matches('.toast') ? [root] : Array.from(root.querySelectorAll ? root.querySelectorAll('.toast') : [])).forEach(enhanceToast);

  // ---------- Lead board: pick a card up, throw it to a column ----------
  function leadBoard() {
    const board = document.querySelector('.board'); if (!board) return;
    const cols = () => Array.from(board.querySelectorAll('.col[data-stage]'));
    board.querySelectorAll('.lead[draggable]').forEach((c) => { c.setAttribute('draggable', 'false'); c.addEventListener('dragstart', (e) => e.preventDefault()); });
    const recount = () => cols().forEach((c) => { const n = c.querySelector('[data-count]'); if (n) n.textContent = c.querySelectorAll('.lead:not(.lifted), .lead-slot').length; });
    const leadsIn = () => Array.from(board.querySelectorAll('.lead:not(.lifted), .lead-slot'));
    const placeSlot = (slot, col, py) => {
      const box = col.querySelector('.cards'); if (!box) return;
      const items = Array.from(box.children).filter((x) => x !== slot && x.classList.contains('lead') && !x.classList.contains('lifted'));
      const before = items.find((x) => { const r = x.getBoundingClientRect(); return py < r.top + r.height / 2; });
      if (before ? slot.nextElementSibling === before : slot.parentElement === box && !slot.nextElementSibling) return;
      M.flip(leadsIn(), () => { if (before) box.insertBefore(slot, before); else box.appendChild(slot); });
    };
    board.addEventListener('pointerdown', (e) => {
      const card = e.target.closest('.lead'); if (!card || e.button !== 0 || e.target.closest('button, input, select')) return;
      const Z = zoomOf(card); // screen pixels → the card's own (zoomed) pixels
      const r0 = card.getBoundingClientRect(), grab = { x: e.clientX - r0.left, y: e.clientY - r0.top }, start = { x: e.clientX, y: e.clientY };
      const home = { parent: card.parentElement, next: card.nextElementSibling, col: card.closest('.col') };
      const hist = [{ x: e.clientX, y: e.clientY, t: performance.now() }];
      let slot = null, over = null, dropZone = null;
      const lift = () => {
        slot = document.createElement('div'); slot.className = 'lead-slot'; slot.style.height = r0.height / Z + 'px';
        card.before(slot);
        card.classList.add('lifted'); card.style.width = r0.width / Z + 'px'; card.style.left = '0px'; card.style.top = '0px'; card.style.pointerEvents = 'none';
        M.set(card, { x: r0.left / Z, y: r0.top / Z, scale: 1 }); M.animate(card, { scale: 1.04 }, { damping: 1, response: 0.25 });
        document.body.style.cursor = 'grabbing';
      };
      const move = (ev) => {
        hist.push({ x: ev.clientX, y: ev.clientY, t: performance.now() }); if (hist.length > 10) hist.shift();
        if (!slot) { if (Math.hypot(ev.clientX - start.x, ev.clientY - start.y) < 6) return; lift(); }
        ev.preventDefault();
        const s = M.current(card) || { scale: 1.04 };
        M.set(card, { x: (ev.clientX - grab.x) / Z, y: (ev.clientY - grab.y) / Z }); if (s.scale < 1.04) M.animate(card, { scale: 1.04 }, { response: 0.25 });
        const under = document.elementFromPoint(ev.clientX, ev.clientY);
        // Dropping a lead on a menu item that accepts leads (Accounts → make a PI).
        const dz = under?.closest('[data-drop-lead]');
        if (dz !== dropZone) { dropZone?.classList.remove('drop-lead'); dropZone = dz; dropZone?.classList.add('drop-lead'); }
        const col = dz ? null : under?.closest('.col[data-stage]');
        if (col !== over) { over?.classList.remove('over'); over = col; over?.classList.add('over'); }
        if (col) placeSlot(slot, col, ev.clientY);
        const br = board.getBoundingClientRect();
        if (ev.clientX < br.left + 40) board.scrollLeft -= 14; else if (ev.clientX > br.right - 40) board.scrollLeft += 14;
      };
      const finish = (cancel) => {
        if (!cancel && dropZone && slot) {
          const z = dropZone; dropZone.classList.remove('drop-lead'); dropZone = null;
          document.dispatchEvent(new CustomEvent('pilot:lead-drop', { detail: { card, target: z } }));
          cancel = true;
        }
        dropZone?.classList.remove('drop-lead'); dropZone = null;
        window.removeEventListener('pointermove', move); window.removeEventListener('pointerup', onUp); window.removeEventListener('pointercancel', onCancel); window.removeEventListener('keydown', onKey);
        document.body.style.cursor = '';
        over?.classList.remove('over');
        if (!slot) return;
        const v = M.velocityOf(hist);
        if (cancel) M.flip(leadsIn(), () => { if (home.next && home.next.parentElement === home.parent) home.parent.insertBefore(slot, home.next); else home.parent.appendChild(slot); });
        else {
          // Momentum projection: a flick carries the card to the column it is heading for.
          const px = hist[hist.length - 1].x + M.project(v.x);
          const target = cols().reduce((best, c) => { const r = c.getBoundingClientRect(), d = Math.abs(r.left + r.width / 2 - px); return !best || d < best.d ? { c, d } : best; }, null)?.c;
          const slotCol = slot.closest('.col');
          if (target && target !== slotCol && Math.abs(v.x) > 350) {
            const box = target.querySelector('.cards');
            M.flip(leadsIn(), () => box.prepend(slot));
          }
        }
        const to = slot.getBoundingClientRect();
        M.animate(card, { x: to.left / Z, y: to.top / Z, scale: 1 }, { damping: cancel ? 1 : 0.82, response: 0.36, velocity: cancel ? {} : { x: v.x / Z, y: v.y / Z } }).then(() => {
          if (!slot.isConnected) return;
          M.stop(card, true);
          card.classList.remove('lifted'); card.style.width = card.style.left = card.style.top = card.style.pointerEvents = '';
          slot.replaceWith(card);
          recount();
          const col = card.closest('.col');
          if (col !== home.col && card.dataset.move && window.pilot) {
            const from = home.col.dataset.stage, fromCol = home.col;
            pilot.post(card.dataset.move, { stage: col.dataset.stage }).then((res) => {
              if (!res.ok) return pilot.toast('Could not move the lead.', true);
              document.dispatchEvent(new CustomEvent('pilot:lead-moved', { detail: { card, from, to: col.dataset.stage, fromCol } }));
            });
          }
        });
        const stopClick = (ce) => { ce.preventDefault(); ce.stopImmediatePropagation(); };
        card.addEventListener('click', stopClick, { capture: true, once: true }); setTimeout(() => card.removeEventListener('click', stopClick, true), 400);
      };
      const onUp = () => finish(false), onCancel = () => finish(true), onKey = (ke) => { if (ke.key === 'Escape') finish(true); };
      window.addEventListener('pointermove', move, { passive: false });
      window.addEventListener('pointerup', onUp); window.addEventListener('pointercancel', onCancel); window.addEventListener('keydown', onKey);
    });
  }

  // ---------- Top bar: show its material only when content scrolls under it ----------
  const onScroll = () => document.body.classList.toggle('scrolled', window.scrollY > 4);

  function init() {
    scanInk();
    scanToasts(document.body);
    new MutationObserver((ms) => ms.forEach((m) => m.addedNodes.forEach((n) => { if (n.nodeType === 1 && n.id !== 'toast-stack') scanToasts(n); }))).observe(document.body, { childList: true });
    leadBoard();
    window.addEventListener('scroll', onScroll, { passive: true }); onScroll();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
