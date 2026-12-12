// Knowledge screen: tabs, filter, drag-and-drop upload with progress, live reading status, switches, preview, test.
(function () {
  const root = document.getElementById('kb');
  if (!root) return;
  const $ = (s, el = document) => el.querySelector(s);
  const $$ = (s, el = document) => Array.from(el.querySelectorAll(s));
  const csrf = $('meta[name=csrf-token]')?.content;
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  // Message from the previous action (after an upload the page reloads).
  const flash = sessionStorage.getItem('kb-flash');
  if (flash) { sessionStorage.removeItem('kb-flash'); const f = JSON.parse(flash); pilot.toast(f.message, !f.ok); }

  // ── tabs ──
  function showTab(tab) {
    $$('[data-kb-panel]').forEach((p) => { p.hidden = p.dataset.kbPanel !== tab; });
    $$('.tasks-tabs [data-kb-tab]').forEach((a) => a.classList.toggle('on', a.dataset.kbTab === tab));
    const url = new URL(location.href); url.searchParams.set('tab', tab); history.replaceState(null, '', url);
    if (tab === 'test') setTimeout(() => $('#kb-q')?.focus(), 30);
  }
  document.addEventListener('click', (e) => {
    const t = e.target.closest('[data-kb-tab]');
    if (!t) return;
    e.preventDefault();
    showTab(t.dataset.kbTab);
  });

  // ── filter what is listed ──
  $('#kb-filter')?.addEventListener('input', (e) => {
    const q = e.target.value.trim().toLowerCase();
    $$('[data-kb-item]').forEach((el) => { el.hidden = q !== '' && !el.textContent.toLowerCase().includes(q); });
  });

  // ── long text: click to expand ──
  document.addEventListener('click', (e) => { const c = e.target.closest('.kb-clamp'); if (c) c.classList.toggle('open'); });

  // ── character counters ──
  const count = (ta) => { const out = $(`[data-kb-count-for="${ta.id}"]`); if (out) out.textContent = ta.value.length.toLocaleString(); };
  $$('textarea[data-kb-count]').forEach((ta) => { ta.addEventListener('input', () => count(ta)); });
  document.addEventListener('click', (e) => { if (e.target.closest('[data-open]')) setTimeout(() => $$('textarea[data-kb-count]').forEach(count), 0); });

  // ── upload: drag and drop, progress ──
  const form = $('#kb-drop');
  const input = $('#kb-files');
  const zone = $('#kb-zone');
  const picked = $('#kb-picked');
  const btn = $('#kb-up-btn');
  let files = [];
  function setFiles(list) {
    files = Array.from(list || []).slice(0, 20);
    picked.textContent = files.length ? `${files.length} file${files.length > 1 ? 's' : ''}: ${files.map((f) => f.name).join(', ')}` : '';
    btn.disabled = !files.length;
  }
  if (form) {
    zone.addEventListener('click', () => input.click());
    zone.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); input.click(); } });
    input.addEventListener('change', () => setFiles(input.files));
    ['dragenter', 'dragover'].forEach((ev) => zone.addEventListener(ev, (e) => { e.preventDefault(); zone.classList.add('over'); }));
    ['dragleave', 'drop'].forEach((ev) => zone.addEventListener(ev, (e) => { e.preventDefault(); zone.classList.remove('over'); }));
    zone.addEventListener('drop', (e) => setFiles(e.dataTransfer.files));
    // Dropping anywhere on the Files tab works too.
    root.addEventListener('dragover', (e) => { if (!$('[data-kb-panel="files"]').hidden) e.preventDefault(); });
    root.addEventListener('drop', (e) => { if (!$('[data-kb-panel="files"]').hidden && !zone.contains(e.target)) { e.preventDefault(); setFiles(e.dataTransfer.files); } });

    form.addEventListener('submit', (e) => {
      e.preventDefault();
      if (!files.length) return;
      const data = new FormData(form);
      data.delete('files[]');
      files.forEach((f) => data.append('files[]', f));
      const bar = $('#kb-progress');
      bar.hidden = false; btn.disabled = true;
      // The page may have been open for hours: get a fresh security token first (prevents "419 Page Expired").
      const token = () => document.querySelector('meta[name=csrf-token]')?.content || csrf;
      const fresh = window.pilotSession ? pilotSession.refresh() : Promise.resolve(null);
      const send = (again) => {
        const xhr = new XMLHttpRequest();
        xhr.open('POST', form.action);
        xhr.setRequestHeader('X-CSRF-TOKEN', token());
        xhr.setRequestHeader('Accept', 'application/json');
        if (data.has('_token')) data.set('_token', token());
        xhr.upload.onprogress = (ev) => {
          if (!ev.lengthComputable) return;
          const p = Math.round((ev.loaded / ev.total) * 100);
          $('i', bar).style.width = p + '%';
          $('span', bar).textContent = p < 100 ? `Uploading… ${p}%` : 'Reading the files…';
        };
        xhr.onload = () => {
          let res = {};
          try { res = JSON.parse(xhr.responseText); } catch (_) { /* not JSON */ }
          if (xhr.status === 419 && !again) {
            if (res.token && window.pilotSession) pilotSession.setToken(res.token);
            return send(true);
          }
          const msg = res.message || (res.errors ? Object.values(res.errors).flat()[0] : null)
            || (xhr.status === 413 ? 'The files are too big to upload at once.'
              : xhr.status === 503 || xhr.status === 504 ? 'Pilot was busy and the upload timed out. Try again, or upload big files one at a time.'
                : `Upload failed (error ${xhr.status || 'no answer'}). Try again.`);
          sessionStorage.setItem('kb-flash', JSON.stringify({ ok: xhr.status < 300 && res.ok !== false, message: msg }));
          const url = new URL(location.href); url.searchParams.set('tab', 'files'); location.href = url;
        };
        xhr.onerror = () => { bar.hidden = true; btn.disabled = false; pilot.toast('Upload failed. Check that Pilot is running.', true); };
        xhr.send(data);
      };
      fresh.then(() => send(false), () => send(false));
    });
  }

  // ── company processes: Markdown editor with preview, template and opening .md files ──
  const mdEsc = (t) => t.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  const inline = (t) => mdEsc(t)
    .replace(/`([^`]+)`/g, '<code>$1</code>')
    .replace(/\*\*([^*]+)\*\*/g, '<b>$1</b>')
    .replace(/(^|[^*])\*([^*\s][^*]*)\*/g, '$1<i>$2</i>');
  // A small, safe Markdown renderer (headings, lists, tables, quotes, code, paragraphs). Everything is escaped first.
  function md(src) {
    const lines = String(src || '').replace(/\r/g, '').split('\n');
    let html = '', list = null, para = [];
    const flush = () => { if (para.length) { html += `<p>${inline(para.join(' '))}</p>`; para = []; } };
    const close = () => { if (list) { html += `</${list}>`; list = null; } };
    for (let i = 0; i < lines.length; i++) {
      const l = lines[i];
      let m;
      if (/^\s*```/.test(l)) { flush(); close(); const code = []; while (++i < lines.length && !/^\s*```/.test(lines[i])) code.push(lines[i]); html += `<pre><code>${mdEsc(code.join('\n'))}</code></pre>`; continue; }
      if (/^\s*\|.*\|\s*$/.test(l) && i + 1 < lines.length && /^\s*\|?\s*:?-{2,}/.test(lines[i + 1])) {
        flush(); close();
        const cells = (r) => r.trim().replace(/^\||\|$/g, '').split('|').map((c) => inline(c.trim()));
        html += '<table><thead><tr>' + cells(l).map((c) => `<th>${c}</th>`).join('') + '</tr></thead><tbody>';
        i++;
        while (i + 1 < lines.length && /^\s*\|.*\|\s*$/.test(lines[i + 1])) { i++; html += '<tr>' + cells(lines[i]).map((c) => `<td>${c}</td>`).join('') + '</tr>'; }
        html += '</tbody></table>';
        continue;
      }
      if ((m = l.match(/^(#{1,4})\s+(.*)$/))) { flush(); close(); const n = m[1].length + 1; html += `<h${n}>${inline(m[2])}</h${n}>`; continue; }
      if ((m = l.match(/^\s*[-*+]\s+(?:\[( |x)\]\s+)?(.*)$/i))) { flush(); if (list !== 'ul') { close(); html += '<ul>'; list = 'ul'; } html += `<li>${m[1] ? (m[1].toLowerCase() === 'x' ? '☑ ' : '☐ ') : ''}${inline(m[2])}</li>`; continue; }
      if ((m = l.match(/^\s*\d+[.)]\s+(.*)$/))) { flush(); if (list !== 'ol') { close(); html += '<ol>'; list = 'ol'; } html += `<li>${inline(m[1])}</li>`; continue; }
      if ((m = l.match(/^>\s?(.*)$/))) { flush(); close(); html += `<blockquote>${inline(m[1])}</blockquote>`; continue; }
      if (/^\s*(-{3,}|\*{3,})\s*$/.test(l)) { flush(); close(); html += '<hr>'; continue; }
      if (!l.trim()) { flush(); close(); continue; }
      close(); para.push(l.trim());
    }
    flush(); close();
    return html;
  }
  document.querySelectorAll('[data-md]').forEach((el) => {
    el.innerHTML = md(el.textContent);
    // The card already shows the title: drop a first heading that repeats it.
    const first = el.firstElementChild, card = el.closest('.card');
    const title = card && card.querySelector(':scope > h3');
    if (first && /^H[2-5]$/.test(first.tagName) && title && first.textContent.trim().toLowerCase() === title.textContent.trim().toLowerCase()) first.remove();
  });

  const proc = document.getElementById('dlg-kb-process');
  if (proc) {
    const area = proc.querySelector('textarea[name=body]');
    const view = proc.querySelector('[data-md-preview]');
    const title = proc.querySelector('input[name=title]');
    const setMode = (mode) => {
      proc.querySelectorAll('[data-md-mode]').forEach((b) => b.classList.toggle('on', b.dataset.mdMode === mode));
      const pre = mode === 'preview';
      if (pre) view.innerHTML = md(area.value) || '<p class="muted">Nothing written yet.</p>';
      view.hidden = !pre; area.hidden = pre;
    };
    proc.querySelectorAll('[data-md-mode]').forEach((b) => b.addEventListener('click', () => setMode(b.dataset.mdMode)));
    proc.addEventListener('close', () => setMode('write'));
    const TEMPLATE = (name) => `# ${name || 'Process name'}

**What it is for:** one line on why this process exists.
**Who does it:** the person or team (for example: sales team, dispatch, accounts).
**When:** what starts it (for example: a customer confirms an order).

## Steps
1. First step.
2. Second step.
3. Third step.

## Rules
- Something that must always happen.
- Something that must never happen.

## Approvals
- Orders over a certain amount need the Director's OK.

## If something goes wrong
- What to do, and who to tell.

## What to tell the customer
- What the customer should hear at each stage.
`;
    proc.querySelector('[data-md-template]').addEventListener('click', () => {
      if (area.value.trim() && !confirm('Replace what is written with the template?')) return;
      area.value = TEMPLATE(title.value.trim()); area.dispatchEvent(new Event('input')); setMode('write'); area.focus();
    });
    proc.querySelector('[data-md-open]').addEventListener('change', (e) => {
      const f = e.target.files && e.target.files[0];
      if (!f) return;
      const r = new FileReader();
      r.onload = () => {
        area.value = String(r.result || ''); area.dispatchEvent(new Event('input'));
        if (!title.value.trim()) {
          const h = area.value.match(/^#\s+(.+)$/m);
          title.value = (h ? h[1] : f.name.replace(/\.(md|markdown|txt)$/i, '')).slice(0, 200);
        }
        setMode('preview');
      };
      r.readAsText(f);
      e.target.value = '';
    });
  }

  // ── switches (sendable, in use) ──
  document.addEventListener('change', async (e) => {
    const sw = e.target.closest('[data-kb-flag]');
    if (!sw) return;
    const body = { [sw.dataset.kbFlag]: sw.checked ? 1 : 0 };
    const res = await pilot.post(sw.dataset.url, body).catch(() => null);
    if (!res || !res.ok) { sw.checked = !sw.checked; pilot.toast('Could not save. Try again.', true); return; }
    const row = sw.closest('.kb-row, .card');
    if (sw.dataset.kbFlag === 'is_active') row?.classList.toggle('off', !sw.checked);
    pilot.toast(sw.dataset.kbFlag === 'shareable' ? (sw.checked ? 'Your AI team may now send this file.' : 'This file will not be sent to customers.') : (sw.checked ? 'Switched on.' : 'Switched off: not used in replies.'));
  });

  // ── preview what was read ──
  document.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-kb-preview]');
    if (!b) return;
    const dlg = $('#dlg-kb-preview');
    const body = $('#kbp-body');
    body.innerHTML = '<p class="muted">Loading…</p>';
    dlg.showModal();
    const res = await pilot.get(b.dataset.kbPreview).then((r) => r.json()).catch(() => null);
    if (!res) { body.innerHTML = '<p class="muted">Could not load.</p>'; return; }
    $('#kbp-title').textContent = res.title;
    let html = '';
    if (res.error) html += `<div class="chip rose" style="white-space:normal;padding:8px 12px">${esc(res.error)}</div>`;
    if (res.pages && res.pages.length) {
      html += `<div><b>${res.pages.length} pages read</b><div class="kb-pages" style="margin-top:8px">${res.pages.map((u) => `<a class="chip" href="${esc(u)}" target="_blank" rel="noopener">${esc(u.replace(/^https?:\/\/(www\.)?/, ''))}</a>`).join('')}</div></div>`;
    }
    if (!res.passages.length) html += '<p class="muted">Nothing has been read yet.</p>';
    html += res.passages.map((p, i) => `<div class="kb-pass"><h4>${i + 1}. ${esc(p.title || '')}${p.url ? `<a href="${esc(p.url)}" target="_blank" rel="noopener">open page</a>` : ''}</h4><p>${esc(p.text)}</p></div>`).join('');
    if (res.more) html += '<p class="muted small">Showing the first 400 passages.</p>';
    body.innerHTML = html;
  });

  // ── test ──
  $('#kb-test')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const q = $('#kb-q').value.trim();
    if (!q) return;
    const out = $('#kb-test-out');
    out.innerHTML = '<div class="card muted">Looking…</div>';
    const res = await pilot.post(root.dataset.testUrl, { q }).then((r) => r.json()).catch(() => null);
    if (!res) { out.innerHTML = '<div class="card muted">Could not test. Try again.</div>'; return; }
    const common = ['you', 'your', 'the', 'and', 'for', 'are', 'can', 'what', 'how', 'kya', 'hai', 'milega', 'with', 'this', 'that', 'have'];
    const words = q.toLowerCase().split(/[^\p{L}\p{N}]+/u).filter((w) => w.length > 2 && !common.includes(w));
    const mark = (t) => { let s = esc(t); words.forEach((w) => { s = s.replace(new RegExp(`(${w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')})`, 'giu'), '<mark>$1</mark>'); }); return s; };
    const how = { ai: 'The reply your AI team would write', offline: 'The written answer the offline assistant would send', ai_failed: 'The AI service did not answer; this is the offline answer', none: 'No reply' }[res.how];
    let html = `<div class="card stack" style="gap:10px"><div class="small muted">${how}</div>`
      + (res.reply ? `<div class="kb-bubble">${esc(res.reply)}</div>` : '<p class="muted">Nothing in your knowledge answers this yet. Add an answer or a note about it.</p>')
      + (res.web ? `<div class="small" style="margin-top:4px"><b>🌐 Looked up on the internet</b> (Knowledge had nothing on this): ${esc(res.web.answer)} ${(res.web.sources || []).map((u) => `<a href="${esc(u)}" target="_blank" rel="noopener" style="color:var(--mint)">source</a>`).join(' ')}<br><span class="muted">Saved under Answers as a suggestion: check it and press "Correct: use it".</span></div>` : '') + '</div>';
    const max = Math.max(1, ...res.results.map((r) => r.score));
    html += `<div class="card"><h3 style="margin-bottom:6px">Knowledge found (${res.results.length})</h3>`
      + (res.results.length ? res.results.map((r) => `<div class="kb-hit"><div class="kb-score small muted">${Math.round((100 * r.score) / max)}%<i><b style="width:${Math.round((100 * r.score) / max)}%"></b></i></div>
        <div style="min-width:0"><div class="row" style="gap:8px;flex-wrap:wrap"><span class="chip">${esc({ answer: 'Answer', file: 'File', website: 'Website', note: 'Note' }[r.kind] || r.kind)}</span><b>${esc(r.title || r.source)}</b>${r.url ? `<a class="small" style="color:var(--mint)" href="${esc(r.url)}" target="_blank" rel="noopener">open page</a>` : ''}</div>
        <p class="small muted" style="margin-top:4px">${mark(r.snippet)}</p></div></div>`).join('') : '<p class="muted">No matching knowledge.</p>')
      + '</div>';
    out.innerHTML = html;
  });

  // ── live status while files and websites are being read ──
  if ($$('[data-kb-live]').length) {
    const timer = setInterval(async () => {
      const list = await pilot.get(root.dataset.statusUrl).then((r) => r.json()).catch(() => null);
      if (!list) return;
      let busy = false;
      list.forEach((s) => {
        const row = $(`[data-kb-source="${s.id}"]`);
        if (!row) return;
        const p = $('[data-kb-pages]', row);
        if (p) p.textContent = s.pages;
        if (s.status === 'queued' || s.status === 'reading') busy = true;
        else if ($('[data-kb-live]', row)) { clearInterval(timer); location.reload(); }
      });
      if (!busy) { clearInterval(timer); location.reload(); }
    }, 3000);
  }
})();
