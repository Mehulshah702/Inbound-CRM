/* Live work: polls the office every few seconds and animates what changed. */
(function () {
  const root = document.getElementById('lv'); if (!root) return;
  const $ = (s) => document.querySelector(s);
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const seen = new Set(); let first = true, nexts = [];
  const empty = (t) => `<p class="lv-empty">${esc(t)}</p>`;
  const set = (el, html) => { if (el.dataset.h !== html) { el.innerHTML = html; el.dataset.h = html; } };
  const ST = { read: 'Read', place: 'Place', google: 'Google', map: 'OSM', web: 'Web', dir: 'Directories', gov: 'Govt', pin: 'Pins' };
  const draw = (d) => {
    $('#lv-beat').className = 'fx-live' + (d.engine.alive ? '' : ' warn');
    $('#lv-engine').textContent = d.engine.alive ? 'Running' : 'Not running';
    $('#lv-engine-sub').textContent = d.engine.alive ? 'Background engine · last round ' + d.engine.ago + 's ago' : 'Open "Restart Pilot" on the Mac';
    $('#lv-ai').textContent = d.ai_on ? 'On' : 'Off'; $('#lv-ai').className = d.ai_on ? 'ok' : 'warn';
    $('#lv-hours').textContent = d.hours ? 'Open' : 'Closed'; $('#lv-hours').className = d.hours ? 'ok' : 'warn'; $('#lv-work').textContent = 'Working hours ' + d.work;
    if (window.pilotFx) pilotFx.countUp($('#lv-due'), d.replies_due); else $('#lv-due').textContent = d.replies_due;
    $('#lv-now').textContent = d.now;
    set($('#lv-working'), d.working.length ? d.working.map((a) => `<div class="lv-row"><span class="lv-av">${esc(a.name[0] || '?')}</span><div><b>${esc(a.name)}</b><small>${esc(a.text)}</small></div></div>`).join('') : empty('Nobody is busy right now.'));
    set($('#lv-searches'), d.searches.length ? d.searches.map((s) => `<a class="lv-row lv-search ${esc(s.status)}" href="${esc(s.url)}"><div class="grow"><b>${esc(s.text)}</b>
        <div class="lv-steps">${s.steps.filter((x) => x.state !== 'skip').map((x) => `<span class="lv-step ${esc(x.state)}" title="${esc(x.note)}">${esc(ST[x.k] || x.k)}</span>`).join('')}</div></div>
        <div class="lv-num"><b>${s.found}</b><small>${s.status === 'running' ? 'finding…' : esc(s.when)}</small></div></a>`).join('') : empty('No search in the last 30 minutes.'));
    nexts = [];
    set($('#lv-outreach'), d.outreach.length ? d.outreach.map((l) => { if (l.next) nexts.push(l.next); const pct = l.total ? Math.round(l.sent / l.total * 100) : 0;
      return `<a class="lv-row lv-out" href="${esc(l.url)}"><div class="grow"><b>${esc(l.name)}</b><small>${esc(l.agent || 'AI')} · ${l.today}/${l.per_day} today · ${l.queued} waiting</small>
        <div class="lv-bar"><i style="width:${pct}%"></i></div><small class="lv-wait">${esc(l.waiting || '')}${l.next ? ` <span class="lv-cd" data-next="${esc(l.next)}"></span>` : ''}</small></div>
        <div class="lv-num"><b>${l.sent}</b><small>of ${l.total}</small></div></a>`; }).join('') : empty('No list is sending right now.'));
    $('#lv-kick-n').textContent = d.startai.count ? d.startai.count + ' waiting' : '';
    set($('#lv-kick'), d.startai.next.length ? d.startai.next.map((k, i) => `<a class="lv-row" href="${esc(k.url)}"><span class="lv-av ${i === 0 ? 'now' : ''}">${i + 1}</span><div><b>${esc(k.name)}</b><small>${esc(k.agent || 'AI')}${k.goal ? ' · ' + esc(k.goal) : ''}</small></div></a>`).join('') : empty('Nobody waiting. Choose leads in the pipeline and press "Start AI".'));
    set($('#lv-tasks'), d.tasks.length ? d.tasks.map((t) => `<div class="lv-row"><span class="lv-dot ${esc(t.status)}"></span><div><b>${esc(t.title)}</b><small>${esc(t.agent || '')}${t.due ? ' · due ' + esc(t.due) : ''} · ${esc(t.status)}</small></div></div>`).join('') : empty('No open tasks.'));
    const feed = $('#lv-feed');
    d.feed.slice().reverse().forEach((a) => {
      if (seen.has(a.id)) return; seen.add(a.id);
      const li = document.createElement('li'); li.className = 'lv-ev t-' + (a.type || 'x') + (first ? '' : ' fresh');
      li.innerHTML = `<time>${esc(a.at)}</time><div><b>${esc(a.who)}</b> ${a.url ? `<a href="${esc(a.url)}">${esc(a.text)}</a>` : esc(a.text)}</div>`;
      feed.prepend(li);
    });
    while (feed.children.length > 80) feed.lastElementChild.remove();
    first = false; tick();
  };
  const tick = () => {
    document.querySelectorAll('.lv-cd').forEach((el) => {
      const s = Math.round((new Date(el.dataset.next) - Date.now()) / 1000);
      el.textContent = s <= 0 ? '(now)' : s >= 3600 ? `(starts in ${Math.floor(s / 3600)}h ${Math.floor(s % 3600 / 60)}m)` : `(${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')})`;
    });
  };
  setInterval(tick, 1000);
  let timer = null;
  const load = async () => {
    clearTimeout(timer);
    try { const r = await pilot.get(root.dataset.url); if (r.ok) draw(await r.json()); } catch (_) { /* try again */ }
    timer = setTimeout(load, document.hidden ? 15000 : 3000);
  };
  document.addEventListener('visibilitychange', () => { if (!document.hidden) load(); });
  load();
})();
