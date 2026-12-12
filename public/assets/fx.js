/* Pilot – small motion helpers on every screen: button ripple, count-up numbers. Off with "reduce motion". */
(function () {
  const html = document.documentElement;
  const calm = () => html.dataset.motion === 'off' || (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches);
  document.addEventListener('pointerdown', (e) => {
    if (calm() || e.button !== 0) return;
    const b = e.target.closest('.btn, .kbb-btn'); if (!b || b.disabled) return;
    const r = b.getBoundingClientRect(), size = Math.max(r.width, r.height) * 2.2;
    const z = (window.pilotMotion && pilotMotion.zoomOf) ? pilotMotion.zoomOf(b) : 1;
    const s = getComputedStyle(b); if (s.position === 'static') b.style.position = 'relative'; if (s.overflow !== 'hidden') b.style.overflow = 'hidden';
    const dot = document.createElement('span'); dot.className = 'fx-ripple';
    dot.style.width = dot.style.height = size / z + 'px';
    dot.style.left = ((e.clientX - r.left) - size / 2) / z + 'px'; dot.style.top = ((e.clientY - r.top) - size / 2) / z + 'px';
    b.appendChild(dot); setTimeout(() => dot.remove(), 600);
  }, { passive: true });
  window.pilotFx = {
    /** Counts a number up from what is shown to n. */
    countUp(el, n, ms = 700) {
      if (!el) return; const from = Number(String(el.textContent).replace(/[^\d.-]/g, '')) || 0;
      if (calm() || from === n) { el.textContent = Number(n).toLocaleString('en-IN'); return; }
      const t0 = performance.now();
      const tick = (t) => { const k = Math.min(1, (t - t0) / ms), e = 1 - Math.pow(1 - k, 3); el.textContent = Math.round(from + (n - from) * e).toLocaleString('en-IN'); if (k < 1) requestAnimationFrame(tick); };
      requestAnimationFrame(tick);
    },
  };
})();
