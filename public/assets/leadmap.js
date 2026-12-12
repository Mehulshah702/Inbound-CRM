// Lead map: one sentence in, an animated search of the real map out, every business pinned.
// Any script error on this page is reported to the server log (storage/logs/laravel.log), so problems seen only on one computer can be found.
(function () {
  const send = (msg) => { try { const f = new FormData(); f.append('_token', document.querySelector('meta[name=csrf-token]')?.content || ''); f.append('page', location.pathname + location.search); f.append('msg', String(msg).slice(0, 600) + ' | ' + navigator.userAgent.slice(0, 120)); navigator.sendBeacon('/client-error', f); } catch (_) { /* never break the page */ } };
  window.addEventListener('error', (e) => send((e.message || 'error') + ' @' + (e.filename || '').split('/').pop() + ':' + e.lineno + ':' + e.colno));
  window.addEventListener('unhandledrejection', (e) => send('promise: ' + (e.reason && (e.reason.stack || e.reason.message) || e.reason)));
})();
(function () {
  const root = document.getElementById('lm'); if (!root || !window.L) return;
  const $ = (s, el = document) => el.querySelector(s), $$ = (s, el = document) => [...el.querySelectorAll(s)];
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const reduced = matchMedia('(prefers-reduced-motion: reduce)').matches;
  const sleep = (ms) => new Promise((r) => setTimeout(r, reduced ? 0 : ms));
  const dark = () => document.documentElement.dataset.theme === 'dark';
  const post = async (url, body) => { const r = await pilot.post(url, body); const j = await r.json().catch(() => ({})); if (!r.ok && !j.items) throw new Error(j.error || j.message || 'Something went wrong.'); return j; };

  // ---- Map ----
  const map = L.map('lm-map', { zoomControl: false, attributionControl: true, worldCopyJump: true }).setView([22.6, 78.9], 5);
  L.control.zoom({ position: 'bottomright' }).addTo(map);
  // The search panel floats over the map: keep fitted results clear of it.
  const pad = (n) => { const side = root.classList.contains('min') ? 0 : (document.querySelector('.lm-side')?.offsetWidth || 0) + 14; return { paddingTopLeft: [side + n, n], paddingBottomRight: [n, n] }; };
  // Map look: OpenStreetMap, light, satellite (all free) or Google (with a key in Settings). Your choice is remembered.
  const STYLES = JSON.parse(document.getElementById('lm-styles').textContent || '{}');
  let styleKey = (() => { try { const k = localStorage.getItem('pilot-map-style'); return k && STYLES[k] ? k : root.dataset.style; } catch (_) { return root.dataset.style; } })();
  if (!STYLES[styleKey]) styleKey = 'osm';
  const tiles = (k) => { const st = STYLES[k]; return L.tileLayer(st.url, { maxZoom: st.max || 19, subdomains: st.sub || 'abc', attribution: st.attr, crossOrigin: true }); };
  const markStyle = (k) => $$('.lm-styles [data-style]').forEach((x) => x.setAttribute('aria-checked', String(x.dataset.style === k)));
  let base = null;
  // Swap the base map. If a non-free style (Google) can't load its tiles, fall back to the free OpenStreetMap map
  // automatically so the map is never left blank — and remember the fallback so it keeps working next time.
  const setBase = (k, { remember = true } = {}) => {
    if (!STYLES[k]) k = 'osm';
    if (base) map.removeLayer(base);
    styleKey = k;
    base = tiles(k).addTo(map); base.bringToBack();
    base._bad = 0;
    base.on('tileerror', () => {
      if (styleKey === 'osm') return;            // the free map itself failing is a network problem, not ours to reroute
      if (++base._bad < 4) return;               // ignore the odd missing tile; only act on a real failure
      const was = styleKey;
      pilot.toast((was === 'google' ? 'Google map could not load' : 'That map could not load') + ' — switched to the free map. You can pick it again from the map styles.', true);
      setBase('osm', { remember: true });        // this also updates localStorage, so it sticks until they re-pick
    });
    markStyle(k);
    if (remember) { try { localStorage.setItem('pilot-map-style', k); } catch (_) { /* this page only */ } }
  };
  setBase(styleKey, { remember: false });
  $$('.lm-styles [data-style]').forEach((b) => b.addEventListener('click', () => setBase(b.dataset.style)));
  const pinLayer = L.layerGroup().addTo(map);
  let bound = null, place = null, query = null;

  // Radar sweep that sits on the searched place and follows the map when it moves.
  const radar = $('#lm-radar');
  const placeRadar = () => {
    if (!place || radar.hidden) return;
    const c = map.latLngToContainerPoint([place.lat, place.lon]);
    const ne = map.latLngToContainerPoint([place.box[1], place.box[3]]), sw = map.latLngToContainerPoint([place.box[0], place.box[2]]);
    const r = Math.max(120, Math.min(900, Math.hypot(ne.x - sw.x, ne.y - sw.y) / 2));
    radar.style.cssText = `left:${c.x - r}px;top:${c.y - r}px;width:${2 * r}px;height:${2 * r}px`;
  };
  map.on('move zoom', placeRadar);
  const hud = (text) => { $('#lm-hud').hidden = !text; if (text) $('#lm-hud-text').textContent = text; };

  // ---- Steps ----
  const steps = $('#lm-steps');
  const step = (key, state, note = '') => {
    const li = $(`[data-step="${key}"]`, steps); if (!li) return;
    li.className = state; $('em', li).textContent = note;
  };

  // ---- Results ----
  let items = [], filter = 'all', seq = 0;
  const list = $('#lm-list');
  const SRC = { map: 'OSM', google: 'Google', web: 'Web', dir: 'Directory', gov: 'Govt' };
  const kindOf = (it) => (it.known ? 'known' : it.approx ? 'approx' : it.source);
  let matches = (it) => filter === 'all' || (filter === 'phone' ? !!it.phone : filter === 'known' ? !!it.known : it.source === filter);
  const stats = () => {
    $('[data-stat=all]').textContent = items.length;
    $('[data-stat=phone]').textContent = items.filter((i) => i.phone).length;
    $('[data-stat=known]').textContent = items.filter((i) => i.known).length;
    const n = items.filter((i) => i.pick).length;
    $('#lm-selcount').textContent = n + ' chosen'; $('#lm-save').disabled = !n;
    $('#lm-all').checked = n && n === items.length; $('#lm-all').indeterminate = n > 0 && n < items.length;
    $('#lm-start').disabled = !n;
  };
  const card = (it) => `<article class="lm-card k-${kindOf(it)}" data-id="${it.id}">
      <label class="lm-pick"><input type="checkbox" ${it.pick ? 'checked' : ''} aria-label="Choose ${esc(it.company)}"></label>
      <div class="grow"><b>${esc(it.company || it.name || 'Business')}</b>
        <div class="lm-sub">${esc([it.category, it.address || it.city].filter(Boolean).join(' · ') || 'Address not listed')}</div>
        <div class="lm-meta">${it.phone ? `<a href="tel:${esc(it.phone.replace(/[^\d+]/g, ''))}" class="lm-ph">${esc(it.phone)}</a>` : '<span class="muted">No phone listed</span>'}
          <span class="lm-src ${esc(it.source)}">${SRC[it.source] || 'Web'}</span>${it.rating ? `<span class="lm-rate" title="${Number(it.reviews || 0)} reviews on Google">★ ${Number(it.rating).toFixed(1)}</span>` : ''}${it.known ? `<span class="lm-src known">Yours: ${esc(it.known)}</span>` : ''}${it.fit ? `<span class="lm-fit" title="${esc(it.fit_reason || '')}">Fit ${Number(it.fit)}</span>` : ''}${it.approx ? '<span class="lm-src approx">Area only</span>' : ''}${it.bank ? `<span class="lm-src bank" title="Saved in the Lead Bank list &quot;${esc(it.bank)}&quot;">In Lead Bank</span>` : ''}</div>
      </div></article>`;
  const drawList = () => {
    const shown = items.filter(matches);
    if (!root.classList.contains('searched')) return; // nothing searched yet: keep the panel clean
    list.innerHTML = shown.length ? shown.map(card).join('') : '<p class="lm-none">' + (items.length ? 'None match these filters.' : 'No businesses yet.') + '</p>';
  };
  const addCard = (it) => {
    if (!matches(it)) return;
    $('.lm-hello', list)?.remove(); $('.lm-none', list)?.remove();
    list.insertAdjacentHTML('beforeend', card(it));
    const el = list.lastElementChild; el.classList.add('fresh');
  };

  const icon = (it, delay) => L.divIcon({ className: '', iconSize: [26, 34], iconAnchor: [13, 32], popupAnchor: [0, -28],
    html: `<div class="lm-pin k-${kindOf(it)}" style="animation-delay:${delay}ms"><i></i><s></s></div>` });
  const popup = (it) => `<div class="lm-pop"><b>${esc(it.company || it.name)}</b>${it.category ? `<span>${esc(it.category)}</span>` : ''}
      ${it.address ? `<p>${esc(it.address)}</p>` : ''}${it.phone ? `<a class="lm-pop-ph" href="tel:${esc(it.phone.replace(/[^\d+]/g, ''))}">${esc(it.phone)}</a>` : ''}
      <div class="lm-pop-l">${it.source_url ? `<a href="${esc(it.source_url)}" target="_blank" rel="noopener">Where we found it</a>` : ''}<a href="https://www.google.com/maps?q=${it.lat},${it.lon}" target="_blank" rel="noopener">Google Maps</a></div>
      ${it.approx ? '<small>The exact street was not on the map; the pin shows the area.</small>' : ''}</div>`;
  const pin = (it, delay = 0) => {
    if (it.lat == null) return;
    it.marker = L.marker([it.lat, it.lon], { icon: icon(it, delay), riseOnHover: true }).bindPopup(popup(it)).addTo(pinLayer);
    it.marker.on('click', () => focusCard(it.id));
  };
  const focusCard = (id) => { const el = $(`.lm-card[data-id="${id}"]`, list); if (!el) return; $$('.lm-card.on', list).forEach((x) => x.classList.remove('on')); el.classList.add('on'); el.scrollIntoView({ block: 'nearest', behavior: reduced ? 'auto' : 'smooth' }); };
  const dupe = (it) => items.some((x) => (it.phone && x.phone && x.phone.replace(/\D/g, '').slice(-10) === it.phone.replace(/\D/g, '').slice(-10)) || (x.company && it.company && x.company.toLowerCase() === it.company.toLowerCase()));
  const add = (it, delay) => {
    if (dupe(it)) return false;
    it.id = ++seq; it.pick = !!it.phone && !it.known && !it.bank && passes(it); items.push(it); addCard(it); pin(it, delay);
    if (it.marker && !passes(it)) pinLayer.removeLayer(it.marker);
    return true;
  };

  list.addEventListener('click', (e) => {
    const c = e.target.closest('.lm-card'); if (!c) return;
    const it = items.find((x) => x.id === Number(c.dataset.id)); if (!it) return;
    if (e.target.closest('.lm-pick, a')) { if (e.target.matches('input')) { it.pick = e.target.checked; stats(); } return; }
    $$('.lm-card.on', list).forEach((x) => x.classList.remove('on')); c.classList.add('on');
    if (it.marker) { map.flyTo([it.lat, it.lon], Math.max(map.getZoom(), 16), { duration: reduced ? 0 : 0.9 }); setTimeout(() => it.marker.openPopup(), reduced ? 0 : 900); }
    else pilot.toast('This one has no address we could put on the map.');
  });
  $$('#lm-tabs button').forEach((b) => b.addEventListener('click', () => { $$('#lm-tabs button').forEach((x) => x.classList.toggle('on', x === b)); filter = b.dataset.f; drawList(); }));
  $('#lm-all').addEventListener('change', (e) => { items.forEach((i) => { i.pick = e.target.checked; }); drawList(); stats(); });
  $$('[data-ex]').forEach((b) => b.addEventListener('click', () => { $('#lm-q').value = b.dataset.ex; $('#lm-form').requestSubmit(); }));

  // Compact panel: the sources live inside "Sources and options", with a short summary of what is switched on.
  const optsBox = $('.lm-opts'), moreBody = $('.lm-more-b');
  if (optsBox && moreBody) moreBody.prepend(optsBox);
  const moreOn = () => { const el = $('#lm-more-on'); if (!el) return; el.textContent = $$('.lm-opts label').filter((l) => l.querySelector('input:checked:not(:disabled)')).map((l) => l.firstChild && l.childNodes[1] ? l.childNodes[1].textContent.trim() : '').filter(Boolean).join(' · '); };
  $$('.lm-opts input').forEach((i) => i.addEventListener('change', moreOn));

  // ---- The search: runs on the server, so it keeps going if you open another page ----
  let running = false, current = null, pollT = null, shown = 0;
  const OPTS = ['lm-gcount', 'lm-count', 'lm-f-phone', 'lm-f-known', 'lm-f-bank', 'lm-f-rating', 'lm-src-web', 'lm-src-dir', 'lm-src-gov'];
  try { const o = JSON.parse(localStorage.getItem('pilot-map-opts') || '{}'); OPTS.forEach((k) => { const el = $('#' + k); if (el && o[k] !== undefined) { if (el.type === 'checkbox') el.checked = o[k]; else el.value = o[k]; } }); } catch (_) { /* defaults */ }
  // Keep saved numbers inside their limits. An out-of-range saved value used to make the browser refuse the form
  // silently (the field sits in the closed options box), so Find looked dead.
  const clampNum = (el) => { if (!el || el.type !== 'number') return; const mn = Number(el.min) || 0, mx = Number(el.max) || 1e9, st = Number(el.step) || 1; let v = Math.round(Number(el.value)); if (!isFinite(v)) v = Number(el.defaultValue) || mn; v = Math.min(mx, Math.max(mn, v)); v = mn + Math.round((v - mn) / st) * st; el.value = String(Math.min(mx, v)); };
  ['lm-gcount', 'lm-count'].forEach((k) => { const el = $('#' + k); clampNum(el); el?.addEventListener('change', () => clampNum(el)); });
  const saveOpts = () => { try { localStorage.setItem('pilot-map-opts', JSON.stringify(Object.fromEntries(OPTS.map((k) => { const el = $('#' + k); return [k, el ? (el.type === 'checkbox' ? el.checked : el.value) : null]; })))); } catch (_) { /* this page only */ } };
  OPTS.forEach((k) => $('#' + k)?.addEventListener('change', () => { saveOpts(); if (k.startsWith('lm-f-')) refilter(); }));
  moreOn();
  // Filters hide businesses (list and pins) without searching again.
  const passes = (it) => (!$('#lm-f-phone')?.checked || !!it.phone) && (!$('#lm-f-known')?.checked || !it.known) && (!$('#lm-f-bank')?.checked || !it.bank) && (Number(it.rating || 0) >= Number($('#lm-f-rating')?.value || 0) || (!it.rating && Number($('#lm-f-rating')?.value || 0) === 0));
  function refilter() {
    items.forEach((it) => { const ok = passes(it); if (it.marker) { if (ok && !pinLayer.hasLayer(it.marker)) pinLayer.addLayer(it.marker); if (!ok && pinLayer.hasLayer(it.marker)) pinLayer.removeLayer(it.marker); } if (!ok) it.pick = false; });
    drawList(); stats();
  }
  const baseMatches = matches;
  matches = (it) => baseMatches(it) && passes(it); // eslint-disable-line no-func-assign

  const resetView = () => {
    items = []; seq = 0; shown = 0; pinLayer.clearLayers(); if (bound) { map.removeLayer(bound); bound = null; }
    if (routeLine) { map.removeLayer(routeLine); routeLine = null; routeMarks.clearLayers(); $('#lm-routebox').hidden = true; $('#lm-route').classList.remove('on'); }
    $('#lm-here').hidden = true; $('#lm-wx').hidden = true;
    list.innerHTML = ''; steps.hidden = false; root.classList.add('searched'); if (typeof clearGrid === 'function') clearGrid(); if (feed) { feed.hidden = true; feed.innerHTML = ''; } $('#lm-sum').hidden = true; steps.classList.remove('shut');
    $$('li', steps).forEach((li) => { li.className = ''; li.hidden = false; $('em', li).textContent = ''; });
    $('#lm-stats').hidden = false; $('#lm-tabs').hidden = false; $('#lm-foot').hidden = false; $('#lm-saved').hidden = true; $('#lm-new').hidden = false; stats();
  };
  // ---- New search: clears the results and the map, back to the start (the old search stays in the history) ----
  const hello = list.innerHTML;
  const newSearch = () => {
    clearTimeout(pollT); running = false; current = null; query = null; place = null;
    resetView();
    list.innerHTML = hello; root.classList.remove('searched');
    ['#lm-steps', '#lm-stats', '#lm-tabs', '#lm-foot', '#lm-sum', '#lm-place', '#lm-saved', '#lm-new', '#lm-hist'].forEach((sel) => { const el = $(sel); if (el) el.hidden = true; });
    radar.hidden = true; hud(''); $('#lm-go').disabled = false; $('#lm-go').textContent = 'Find';
    $$('#lm-tabs button').forEach((x) => x.classList.toggle('on', x.dataset.f === 'all')); filter = 'all';
    history.replaceState(null, '', location.pathname);
    map.flyTo([22.6, 78.9], 5, { duration: reduced ? 0 : 1.2 });
    const q = $('#lm-q'); q.value = ''; $('#lm-qx').hidden = true; q.focus();
  };
  $('#lm-new').addEventListener('click', newSearch);
  const qIn = $('#lm-q');
  qIn.addEventListener('input', () => { $('#lm-qx').hidden = !qIn.value; });
  $('#lm-qx').addEventListener('click', () => { qIn.value = ''; $('#lm-qx').hidden = true; qIn.focus(); });
  qIn.addEventListener('keydown', (e) => { if (e.key === 'Escape' && qIn.value) { e.preventDefault(); qIn.value = ''; $('#lm-qx').hidden = true; } });
  const showPlace = async (animate) => {
    map.flyToBounds([[place.box[0], place.box[2]], [place.box[1], place.box[3]]], { duration: reduced || !animate ? 0 : 2.4, ...pad(30) });
    $('#lm-place').hidden = false; $('#lm-place').innerHTML = `<b>${esc(place.short)}</b><span>${esc(place.name)}</span>`;
    if (animate) await sleep(2300);
    if (place.shape) bound = L.geoJSON(place.shape, { className: 'lm-bound', style: { color: getComputedStyle(document.documentElement).getPropertyValue('--mint').trim() || '#2f6fed', weight: 2.5, fillOpacity: 0.06 }, interactive: false }).addTo(map);
    here();
  };
  const HUD = { google: 'Searching Google Maps in ', map: 'Scanning OpenStreetMap in ', web: 'Searching the web for ', dir: 'Reading IndiaMART, JustDial and TradeIndia for ', gov: 'Reading government and official lists for ', pin: 'Pinning the businesses found in ' };
  // One look at the saved search: new steps and new businesses are drawn, then look again shortly.
  // ---- Live feed of finds, and the area squares Google searches one by one ----
  const feed = $('#lm-feed');
  const feedAdd = (it) => {
    if (!feed || reduced) return;
    feed.hidden = false;
    const el = document.createElement('div'); el.className = 'lm-feed-row';
    el.innerHTML = `<i class="lm-dot ${esc(kindOf(it))}"></i><b>${esc(it.company || it.name || 'Business')}</b><span>${esc(SRC[it.source] || 'Web')}${it.phone ? ' · phone' : ''}</span>`;
    feed.prepend(el); while (feed.children.length > 4) feed.lastElementChild.remove();
  };
  let grid = null;
  const drawGrid = (done, all) => {
    if (!place || !place.box || all < 2) return;
    const n = Math.round(Math.sqrt(all)); if (n * n !== all) return;
    const [s1, n1, w1, e1] = place.box, dy = (n1 - s1) / n, dx = (e1 - w1) / n;
    if (!grid || grid.all !== all) {
      if (grid) map.removeLayer(grid.layer);
      const cells = [];
      for (let r = 0; r < n; r++) for (let c = 0; c < n; c++) cells.push({ r, c, d: Math.hypot(r - (n - 1) / 2, c - (n - 1) / 2) });
      cells.sort((a, b) => a.d - b.d);
      const layer = L.layerGroup().addTo(map);
      cells.forEach((cl) => { cl.rect = L.rectangle([[s1 + cl.r * dy, w1 + cl.c * dx], [s1 + (cl.r + 1) * dy, w1 + (cl.c + 1) * dx]], { className: 'lm-cell', weight: 1, interactive: false }).addTo(layer); });
      grid = { all, cells, layer };
    }
    grid.cells.forEach((cl, i) => { const el = cl.rect.getElement(); if (!el) return; el.classList.toggle('done', i < done); el.classList.toggle('now', i === done && done < all); });
  };
  const clearGrid = () => { if (grid) { map.removeLayer(grid.layer); grid = null; } };
  const apply = (d, animate) => {
    Object.entries(d.steps || {}).forEach(([k, v]) => step(k, v[0], v[1] || ''));
    const g = (d.steps || {}).google; const m = g && /area (\d+) of (\d+)/.exec(g[1] || '');
    if (m && g[0] === 'run') drawGrid(Number(m[1]), Number(m[2])); else if (g && g[0] !== 'run' && grid) setTimeout(clearGrid, animate ? 1500 : 0);
    const fresh = (d.items || []).slice(shown); shown = (d.items || []).length;
    fresh.forEach((it, i) => add(it, animate ? Math.min(i * 60, 2400) : 0));
    if (animate) fresh.slice(-4).forEach(feedAdd);
    stats();
    const runK = Object.entries(d.steps || {}).find(([, v]) => v[0] === 'run');
    hud(d.status === 'running' ? ((runK && HUD[runK[0]]) ? HUD[runK[0]] + place.short + '…' : 'Working…') : '');
    radar.hidden = d.status !== 'running'; placeRadar();
  };
  const finish = (d) => {
    running = false; clearTimeout(pollT); radar.hidden = true; hud(''); clearGrid(); if (feed) { feed.hidden = true; feed.innerHTML = ''; } $('#lm-go').disabled = false; $('#lm-go').textContent = 'Find';
    $$('li', steps).forEach((li) => { if (!li.className) li.hidden = true; });
    const bad = $$('li.warn', steps).length, sum = $('#lm-sum');
    sum.querySelector('.lm-sum-t').innerHTML = `<b>${esc(query.what)}</b> in <b>${esc(place.short)}</b> · ${items.length} found${bad ? ` · <span class="warn">${bad} source${bad === 1 ? '' : 's'} had a problem</span>` : ''}${d.status === 'failed' ? ' · <span class="warn">stopped</span>' : ''}`;
    sum.hidden = false; sum.setAttribute('aria-expanded', 'false'); steps.classList.add('shut');
    if (!items.length) list.innerHTML = `<div class="lm-none"><b>No businesses found.</b><p>${esc(d.error || 'Try other words (e.g. "agro shops" instead of "agri input retailers") or a bigger area.')}</p></div>`;
    else { const pts = items.filter((i) => i.lat != null).map((i) => [i.lat, i.lon]); if (pts.length > 1) map.flyToBounds(pts, { ...pad(50), maxZoom: 15, duration: reduced ? 0 : 1.2 }); }
    stats();
  };
  const poll = async (id, animate) => {
    try {
      const d = await (await pilot.get(root.dataset.searches + '/' + id)).json();
      if (!current || current.id !== id) return;
      apply(d, animate);
      if (d.status === 'running') pollT = setTimeout(() => poll(id, true), 1300);
      else { finish(d); if (animate) pilot.toast(items.length + ' businesses found in ' + place.short + '.'); }
    } catch (_) { pollT = setTimeout(() => poll(id, animate), 3000); }
  };
  const openSearch = async (id, opts = {}) => {
    clearTimeout(pollT);
    let d; try { const r = await pilot.get(root.dataset.searches + '/' + id); d = await r.json(); if (!r.ok || !d.q) throw new Error(); } catch (_) { history.replaceState(null, '', location.pathname); return pilot.toast('That search is no longer saved.', true); }
    current = d; query = d.q; place = d.place; resetView();
    $('#lm-q').value = d.text; $('#lm-qx').hidden = false;
    step('read', 'done', query.what); step('place', 'done', place.short);
    await showPlace(!!opts.animate);
    history.replaceState(null, '', location.pathname + '?s=' + d.id);
    if (d.status === 'running') {
      running = true; $('#lm-go').disabled = true; $('#lm-go').textContent = 'Finding…';
      apply(d, false); poll(d.id, true);
      if (opts.resumed) pilot.toast('Your search is still running. Picking up where it is.');
    } else { apply(d, false); finish(d); }
  };

  $('#lm-form').addEventListener('submit', async (e) => {
    e.preventDefault(); if (running) { pilot.toast('A search is still running. Press New search to start another.'); return; }
    const text = $('#lm-q').value.trim(); if (!text) return;
    running = true; $('#lm-go').disabled = true; $('#lm-go').textContent = 'Finding…';
    resetView(); step('read', 'run'); $('#lm-hist').hidden = true;
    try {
      const d = await post(root.dataset.run, {
        text, google: !!root.dataset.google && !!$('#lm-src-google')?.checked, osm: !!$('#lm-src-map')?.checked,
        web: !!$('#lm-src-web')?.checked && root.dataset.ai === '1', dir: !!$('#lm-src-dir')?.checked && root.dataset.ai === '1', gov: !!$('#lm-src-gov')?.checked && root.dataset.ai === '1', count: Number($('#lm-count')?.value || 20), gcount: Number($('#lm-gcount')?.value || 60),
      });
      current = d; query = d.q; place = d.place;
      step('read', 'done', query.what); step('place', 'run', query.where);
      // Start the work on the server. It keeps running even if this page is closed.
      fetch(root.dataset.searches + '/' + d.id + '/work', { method: 'POST', keepalive: true, headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, Accept: 'application/json' } }).catch(() => {});
      history.replaceState(null, '', location.pathname + '?s=' + d.id);
      await showPlace(true);
      step('place', 'done', place.short);
      radar.hidden = false; placeRadar();
      poll(d.id, true);
    } catch (err) {
      running = false; $('#lm-go').disabled = false; $('#lm-go').textContent = 'Find';
      $$('li.run', steps).forEach((li) => { li.className = 'warn'; $('em', li).textContent = err.message; });
      pilot.toast(err.message, true);
    }
  });

  // ---- History ----
  const hist = $('#lm-hist');
  const drawHistory = async () => {
    const box = $('#lm-hist-list'); box.innerHTML = '<p class="lm-none">Loading…</p>';
    let j; try { j = await (await pilot.get(root.dataset.history)).json(); } catch (_) { box.innerHTML = '<p class="lm-none">Could not load.</p>'; return; }
    box.innerHTML = j.searches.length ? j.searches.map((h) => `<div class="lm-h" data-id="${h.id}"><button type="button" class="lm-h-open"><b>${esc(h.what)}</b><span>${esc(h.where)} · ${h.n} found${h.phones ? ', ' + h.phones + ' with phone' : ''} · ${esc(h.when)}${h.status === 'running' ? ' · <em>running</em>' : h.status === 'failed' ? ' · <em class="bad">stopped</em>' : ''}</span></button>${h.list ? `<a class="lm-h-l" href="${esc(h.list)}" title="Open the lead list">List</a>` : ''}<button type="button" class="lm-h-x" title="Delete" aria-label="Delete">✕</button></div>`).join('')
      : '<p class="lm-none">No searches yet.</p>';
  };
  $('#lm-hist-btn').addEventListener('click', () => { hist.hidden = !hist.hidden; if (!hist.hidden) drawHistory(); });
  $('#lm-hist-x').addEventListener('click', () => { hist.hidden = true; });
  $('#lm-hist-list').addEventListener('click', async (e) => {
    const row = e.target.closest('.lm-h'); if (!row) return;
    if (e.target.closest('.lm-h-x')) {
      if (!confirm('Delete this search from the history?')) return;
      const r = await fetch(root.dataset.searches + '/' + row.dataset.id, { method: 'DELETE', headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, Accept: 'application/json' } });
      if (r.ok) row.remove(); return;
    }
    if (e.target.closest('.lm-h-open')) { hist.hidden = true; openSearch(Number(row.dataset.id)); }
  });

  // ---- Hide the panel to see the whole map ----
  const setMin = (on) => { root.classList.toggle('min', on); $('#lm-show').hidden = !on; setTimeout(() => map.invalidateSize(), 320); try { localStorage.setItem('pilot-map-min', on ? '1' : '0'); } catch (_) { /* this page only */ } };
  $('#lm-min').addEventListener('click', () => setMin(true));
  $('#lm-show').addEventListener('click', () => setMin(false));
  try { if (localStorage.getItem('pilot-map-min') === '1') setMin(true); } catch (_) { /* default open */ }

  // ---- Save to the Lead Bank: a new list or one you have. Stays on the map. ----
  const saved = (html) => { const b = $('#lm-saved'); b.innerHTML = html; b.hidden = false; };
  const svDlg = $('#lm-savedlg');
  const picked = () => items.filter((i) => i.pick).map(({ marker, ...rest }) => rest);
  $('#lm-save').addEventListener('click', () => {
    const n = picked().length;
    if (!n) return pilot.toast('Choose some businesses first.', true);
    $('#lm-sv-n').textContent = n;
    $('#lm-sv-name').value = query ? (query.what.charAt(0).toUpperCase() + query.what.slice(1)) + ' in ' + (place?.short || query.where) : 'Lead map ' + new Date().toLocaleDateString();
    svDlg.showModal();
  });
  $('#lm-sv-name').addEventListener('focus', () => { $('input[name=lm-sv-mode][value=new]', svDlg).checked = true; });
  $('#lm-sv-list').addEventListener('change', () => { $('input[name=lm-sv-mode][value=old]', svDlg).checked = true; });
  $('#lm-sv-go').addEventListener('click', async () => {
    const old = $('input[name=lm-sv-mode]:checked', svDlg).value === 'old';
    const chosen = picked(), b = $('#lm-sv-go'); b.disabled = true;
    try {
      const j = await post(root.dataset.save, { items: chosen, name: old ? null : $('#lm-sv-name').value.trim(), list_id: old ? Number($('#lm-sv-list').value) || null : null,
        query: query ? query.what + ' in ' + (place?.short || query.where) : 'Lead map', search_id: current?.id || null, bank_dupes: $('#lm-sv-dupes').checked });
      svDlg.close();
      const keys = new Set(chosen.map((c) => c.id));
      items.forEach((i) => { if (keys.has(i.id)) { i.bank = j.list; i.pick = false; } });
      drawList(); stats();
      const skipped = (j.duplicates || 0) + (j.in_bank || 0);
      saved(`<b>Saved ${j.added} in "${esc(j.list)}"</b>${skipped ? `<span>${skipped} were already saved</span>` : ''}<span class="grow"></span><a class="btn sm" href="${esc(j.url)}">Open Lead Bank</a><a class="btn sm" href="${esc(j.talk)}">Start talking</a>`);
      pilot.toast(`Saved ${j.added} leads in the Lead Bank.`);
    } catch (err) { pilot.toast(err.message, true); }
    b.disabled = false;
  });

  // ---- Add leads: only into the pipeline, or start talking (who talks, from which number, about what) ----
  const dlg = $('#lm-dlg');
  const chosen = () => items.filter((i) => i.pick && i.phone).map(({ marker, ...rest }) => rest);
  const modeOf = () => $('input[name=lm-mode]:checked', dlg).value;
  const syncDlg = () => {
    $('#lm-talk').hidden = modeOf() !== 'talk';
    const tpl = $('#lm-msgmode').value === 'template'; $('#lm-template').hidden = !tpl; $('#lm-tpl-hint').hidden = !tpl;
    $('#lm-go2').textContent = modeOf() === 'talk' ? 'Add and start talking' : 'Add to pipeline';
  };
  $$('input[name=lm-mode]', dlg).forEach((r) => r.addEventListener('change', syncDlg));
  $('#lm-msgmode').addEventListener('change', syncDlg);
  $$('[data-goal]', dlg).forEach((b) => b.addEventListener('click', () => { $('#lm-goal').value = b.dataset.goal; }));
  $('#lm-start').addEventListener('click', () => {
    const n = chosen().length;
    if (!n) return pilot.toast('Choose businesses that have a phone number.', true);
    $('#lm-dlg-n').textContent = n; $('#lm-prev-text').hidden = true; syncDlg(); dlg.showModal();
  });
  const launchBody = () => ({ agent_id: Number($('#lm-agent').value) || null, channel_id: Number($('#lm-channel').value) || null, message_mode: $('#lm-msgmode').value,
    template: $('#lm-template').value, goal: $('#lm-goal').value.trim(), per_day: Number($('#lm-perday').value) || 30 });
  $('#lm-prev-btn').addEventListener('click', async () => {
    const p = $('#lm-prev-text'); p.hidden = false; p.textContent = 'Writing…';
    try { const j = await post(root.dataset.preview, { item: chosen()[0], ...launchBody() }); p.textContent = j.text || j.error || ''; } catch (err) { p.textContent = err.message; }
  });
  $('#lm-go2').addEventListener('click', async () => {
    const b = $('#lm-go2'); b.disabled = true;
    try {
      const j = await post(root.dataset.launch, { items: chosen(), search_id: current?.id || null, mode: modeOf(), ...launchBody() });
      dlg.close();
      const keys = new Set(chosen().map((c) => c.id));
      if (modeOf() === 'pipeline') {
        pilot.toast(`${j.made} new lead${j.made === 1 ? '' : 's'} added to the pipeline, tagged "lead map".`);
        saved(`<b>${j.made} added to the pipeline</b><span class="grow"></span><a class="btn sm" href="${esc(j.url)}">Open pipeline</a><a class="btn sm" href="${esc(j.list)}">Lead Bank</a>`);
      } else {
        pilot.toast(`${j.agent || 'Your AI employee'} will message ${j.queued} businesses${j.sent_now ? ` (${j.sent_now} sent now)` : ''}.`);
        saved(`<b>${esc(j.agent || 'Your AI employee')} is messaging ${j.queued} businesses</b><span>${j.sent_now ? j.sent_now + ' sent now. ' : ''}${esc(j.waiting || 'One every few minutes, in working hours.')}</span><span class="grow"></span><a class="btn sm" href="${esc(j.list)}">See progress</a><a class="btn sm" href="${esc(j.bank)}">Lead Bank</a>`);
      }
      items.forEach((i) => { if (keys.has(i.id)) { i.bank = i.bank || 'Lead map'; i.pick = false; } }); drawList(); stats();
    } catch (err) { pilot.toast(err.message, true); }
    b.disabled = false;
  });

  // ---- What you already have here + the weather ----
  const here = async () => {
    const box = $('#lm-here');
    try {
      const j = await post(root.dataset.here, { place: place.short });
      box.hidden = false;
      box.innerHTML = j.contacts
        ? `<b>You already have ${j.contacts} contact${j.contacts === 1 ? '' : 's'} here</b><span>${j.open} open lead${j.open === 1 ? '' : 's'} · ${j.won} won · ${j.orders} order${j.orders === 1 ? '' : 's'}</span>`
        : `<b class="new">New market for you</b><span>No customer in ${esc(place.short)} yet. Every business found here is a fresh lead.</span>`;
      root.dataset.agro = j.agro ? '1' : '';
    } catch (_) { box.hidden = true; }
    weather();
  };
  const wxBtn = $('#lm-l-wx');
  wxBtn.addEventListener('click', () => { const on = wxBtn.getAttribute('aria-pressed') !== 'true'; wxBtn.setAttribute('aria-pressed', String(on)); if (on) weather(); else $('#lm-wx').hidden = true; });
  async function weather() {
    const box = $('#lm-wx');
    if (!place || wxBtn.getAttribute('aria-pressed') !== 'true') return;
    try {
      const u = `https://api.open-meteo.com/v1/forecast?latitude=${place.lat}&longitude=${place.lon}&daily=precipitation_sum,temperature_2m_max&past_days=7&forecast_days=7&timezone=Asia%2FKolkata`;
      const d = await (await fetch(u)).json();
      const rain = d.daily.precipitation_sum, temp = d.daily.temperature_2m_max;
      const past = rain.slice(0, 7).reduce((a, b) => a + (b || 0), 0), next = rain.slice(7).reduce((a, b) => a + (b || 0), 0);
      const today = Math.round(temp[7] ?? temp[temp.length - 1]);
      const bars = rain.map((r, i) => `<i class="${i < 7 ? 'p' : 'f'}" style="height:${Math.min(100, 8 + (r || 0) * 4)}%" title="${d.daily.time[i]}: ${r || 0} mm"></i>`).join('');
      let tip = '';
      if (root.dataset.agro) tip = past > 25 ? 'Good rain this week: farmers will be buying for sowing and spraying. A good time to call.' : next > 25 ? 'Rain is coming: dealers stock up before it. Call them this week.' : 'Dry week: water-saving products are an easy talk.';
      box.hidden = false;
      box.innerHTML = `<div class="lm-wx-h"><b>${today}°C</b><span>Rain: ${Math.round(past)} mm last week · ${Math.round(next)} mm expected</span></div><div class="lm-wx-bars" aria-hidden="true">${bars}</div>${tip ? `<p>${tip}</p>` : ''}<small>Weather: Open-Meteo</small>`;
    } catch (_) { box.hidden = true; }
  }

  // ---- My customers layer: a circle per city, bigger for more customers ----
  const custLayer = L.layerGroup(); let custLoaded = false;
  const custBtn = $('#lm-l-cust');
  custBtn.addEventListener('click', async () => {
    const on = custBtn.getAttribute('aria-pressed') !== 'true'; custBtn.setAttribute('aria-pressed', String(on));
    if (!on) { map.removeLayer(custLayer); return; }
    custLayer.addTo(map);
    if (custLoaded) return; custLoaded = true;
    let j; try { j = await (await pilot.get(root.dataset.customers)).json(); } catch (_) { return; }
    if (!j.cities || !j.cities.length) { pilot.toast('Your contacts have no city yet. Add cities on the lead cards to see them here.'); return; }
    hud('Placing your customers on the map…');
    const pts = [];
    for (const c of j.cities) {
      let p = null; try { p = (await post(root.dataset.city, { city: c.city })).point; } catch (_) { p = null; }
      if (!p) continue;
      pts.push([p.lat, p.lon]);
      const r = 6 + Math.sqrt(c.n) * 5;
      L.circleMarker([p.lat, p.lon], { radius: r, color: '#f59e0b', weight: 2, fillColor: '#f59e0b', fillOpacity: 0.25, className: 'lm-cust' })
        .bindTooltip(`<b>${esc(c.city)}</b><br>${c.n} contact${c.n === 1 ? '' : 's'}${c.won ? ' · ' + c.won + ' won' : ''}`, { direction: 'top' }).addTo(custLayer);
    }
    hud('');
    if (pts.length && !place) map.flyToBounds(pts, { ...pad(60), maxZoom: 9, duration: reduced ? 0 : 1.4 });
  });

  // ---- Visit route: shortest round through the chosen businesses (up to 10) ----
  let routeLine = null, routeMarks = L.layerGroup().addTo(map);
  $('#lm-route').addEventListener('click', () => {
    if (routeLine) { map.removeLayer(routeLine); routeLine = null; routeMarks.clearLayers(); $('#lm-routebox').hidden = true; $('#lm-route').classList.remove('on'); return; }
    const pool = items.filter((i) => i.pick && i.lat != null && !i.approx);
    if (pool.length < 2) return pilot.toast('Choose at least 2 businesses that are on the map.', true);
    const stops = pool.sort((a, b) => (b.fit || 0) - (a.fit || 0) || (b.phone ? 1 : 0) - (a.phone ? 1 : 0)).slice(0, 10);
    // nearest neighbour from the stop closest to the city centre, then 2-opt to untangle crossings
    const d = (a, b) => Math.hypot(a.lat - b.lat, (a.lon - b.lon) * Math.cos(a.lat * Math.PI / 180));
    const c0 = { lat: place?.lat ?? stops[0].lat, lon: place?.lon ?? stops[0].lon };
    let order = [stops.reduce((m, s) => (d(s, c0) < d(m, c0) ? s : m), stops[0])];
    const left = new Set(stops.filter((s) => s !== order[0]));
    while (left.size) { const last = order[order.length - 1]; let best = null; left.forEach((s) => { if (!best || d(last, s) < d(last, best)) best = s; }); order.push(best); left.delete(best); }
    for (let imp = true, n = 0; imp && n < 50; n++) { imp = false; for (let i = 1; i < order.length - 2; i++) for (let k = i + 1; k < order.length - 1; k++) { if (d(order[i - 1], order[i]) + d(order[k], order[k + 1]) > d(order[i - 1], order[k]) + d(order[i], order[k + 1])) { order = [...order.slice(0, i), ...order.slice(i, k + 1).reverse(), ...order.slice(k + 1)]; imp = true; } } }
    const km = order.slice(1).reduce((a, s, i) => a + d(order[i], s) * 111, 0);
    routeLine = L.polyline(order.map((s) => [s.lat, s.lon]), { color: '#2f6fed', weight: 4, opacity: 0.85, className: 'lm-route-line' }).addTo(map);
    order.forEach((s, i) => L.marker([s.lat, s.lon], { icon: L.divIcon({ className: '', html: `<div class="lm-stop">${i + 1}</div>`, iconSize: [24, 24], iconAnchor: [12, 30] }), interactive: false }).addTo(routeMarks));
    map.flyToBounds(routeLine.getBounds(), { ...pad(70), duration: reduced ? 0 : 1 });
    const gm = 'https://www.google.com/maps/dir/' + order.map((s) => s.lat.toFixed(5) + ',' + s.lon.toFixed(5)).join('/');
    const box = $('#lm-routebox'); box.hidden = false;
    box.innerHTML = `<b>Visit route · ${order.length} stops · about ${Math.round(km * 1.3)} km</b><ol>${order.map((s) => `<li>${esc(s.company || s.name)}${s.phone ? ` <a href="tel:${esc(s.phone.replace(/[^\d+]/g, ''))}">call</a>` : ''}</li>`).join('')}</ol><a class="btn sm primary" href="${gm}" target="_blank" rel="noopener">Open in Google Maps</a>`;
    $('#lm-route').classList.add('on');
  });

  // A search still running (or ?s=ID from the history): pick it up.
  if (root.dataset.resume) openSearch(Number(root.dataset.resume), { resumed: true });
  // Start from a link like /leadmap?q=pesticide+dealers+in+Vadodara
  const q0 = new URLSearchParams(location.search).get('q');
  if (q0 && !root.dataset.resume) { $('#lm-q').value = q0; setTimeout(() => $('#lm-form').requestSubmit(), 400); }
})();
