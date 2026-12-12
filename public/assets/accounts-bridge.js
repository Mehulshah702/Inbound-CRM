/* Connects the Ledger Books app (Accounts) to Pilot:
   - its data lives on the Pilot server (one copy per company), saved a moment after each change;
   - it opens unlocked (the Pilot sign-in already protects it; the Lock button still works);
   - "Make PI / Make invoice" from a lead or order opens a filled-in document;
   - a document can be sent to the party on WhatsApp as a PDF. */
(function () {
  'use strict';
  const P = window.PILOT; if (!P) return;
  let version = P.version || 0, timer = null, saving = false, again = false, dirty = false;

  // ---------- Save to the server ----------
  const badge = document.createElement('div');
  badge.id = 'pilotSave';
  badge.style.cssText = 'position:fixed;right:14px;bottom:12px;z-index:9999;font:500 12px/1 Inter,system-ui,sans-serif;padding:7px 11px;border-radius:999px;background:rgba(15,23,42,.82);color:#fff;opacity:0;transition:opacity .25s;pointer-events:none';
  document.body.appendChild(badge);
  const show = (t, keep) => { badge.textContent = t; badge.style.opacity = '1'; clearTimeout(badge._t); if (!keep) badge._t = setTimeout(() => { badge.style.opacity = '0'; }, 1600); };

  let ownLook = null;
  const forSave = () => { if (!ownLook) return DB; const c = JSON.parse(JSON.stringify(DB)); Object.assign(c.settings, ownLook); return c; };
  async function push() {
    if (saving) { again = true; return; }
    saving = true; again = false;
    try {
      const res = await fetch(P.urls.save, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': P.csrf }, body: JSON.stringify({ db: forSave(), base: version, tenant: P.tenant }) });
      const j = await res.json().catch(() => ({}));
      if (res.ok) { version = j.version; dirty = false; show('Saved'); }
      else if (res.status === 409 && j.tenant) { show(j.error, true); alert(j.error); }
      else if (res.status === 409) { conflict(j); }
      else if (res.status === 419 || res.status === 401) { show('Signed out — sign in to Pilot again', true); }
      else { show('Could not save — will retry', true); setTimeout(push, 5000); }
    } catch (e) { show('Offline — will retry', true); setTimeout(push, 5000); }
    saving = false;
    if (again) push();
  }
  function conflict(j) {
    const el = document.getElementById('overlay');
    if (!el || typeof openModal !== 'function') { if (confirm('These books were changed in another window. Load the latest copy? Your last change here will be lost.')) useRemote(j); return; }
    window.__pilotRemote = j;
    openModal({ title: 'Changed in another window', body: '<p style="margin:0 0 6px">Someone saved these books from another window or computer after you opened them.</p><p style="margin:0;color:var(--muted)">Load the latest copy to continue. The change you just made here is not saved; make it again after loading.</p>',
      footer: '<button class="btn btn-primary" onclick="pilotUseRemote()">Load latest copy</button>' });
  }
  window.pilotUseRemote = () => useRemote(window.__pilotRemote);
  function useRemote(j) {
    try { localStorage.setItem('ledgerbooks_db_v2', JSON.stringify(j.db)); } catch (e) {}
    location.reload();
  }
  const _save = window.save;
  window.save = function () { _save.apply(this, arguments); dirty = true; clearTimeout(timer); timer = setTimeout(push, 500); };
  addEventListener('beforeunload', (e) => { if (dirty || saving) { push(); e.preventDefault(); e.returnValue = ''; } });

  // ---------- Inside Pilot: Pilot's colours and type ----------
  if (P.embedded && P.look && DB.settings) {
    const map = { clean: ['blue', 'light'], graphite: ['green', 'dark'], green: ['green', 'light'], kommo: ['blue', 'light'], midnight: ['indigo', 'dark'] };
    const m = P.look.ui === 'studio' ? (map[P.look.style] || ['blue', 'light']) : [null, P.look.theme === 'dark' ? 'dark' : 'light'];
    ownLook = { theme: DB.settings.theme, accent: DB.settings.accent, sidebar: DB.settings.sidebar };
    if (m[0]) DB.settings.accent = m[0];
    DB.settings.theme = m[1];
    const css = document.createElement('style');
    css.textContent = 'html.pilot-embedded body,html.pilot-embedded input,html.pilot-embedded select,html.pilot-embedded textarea,html.pilot-embedded button{font-family:-apple-system,BlinkMacSystemFont,"SF Pro Text","Segoe UI",system-ui,sans-serif}'
      + 'html.pilot-embedded .sb-brand{display:none}html.pilot-embedded #lockBtn,html.pilot-embedded #topLockBtn{display:none}'
      + 'html.pilot-embedded h1,html.pilot-embedded h2,html.pilot-embedded h3,html.pilot-embedded .page-title,html.pilot-embedded #pageTitle{font-family:-apple-system,BlinkMacSystemFont,"SF Pro Display","Segoe UI",system-ui,sans-serif;letter-spacing:-.01em}';
    document.head.appendChild(css);
  }

  // ---------- Open unlocked, with a way back to Pilot ----------
  const lock = document.getElementById('lock');
  if (lock && getComputedStyle(lock).display !== 'none' && typeof unlock === 'function') unlock();
  const top = document.querySelector('.topbar');
  if (top && !P.embedded) {
    const a = document.createElement('a');
    a.href = P.urls.home; a.title = 'Back to Pilot'; a.className = 'top-lock'; a.id = 'pilotBack';
    a.style.cssText = 'display:inline-flex;align-items:center;gap:6px;width:auto;padding:0 12px;text-decoration:none;font-weight:600;font-size:13px';
    a.innerHTML = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M15 18l-6-6 6-6"/></svg>Pilot';
    top.insertBefore(a, top.firstChild);
  }
  if (P.embedded) document.documentElement.classList.add('pilot-embedded');

  // ---------- Helpers ----------
  const key10 = (p) => { const d = String(p || '').replace(/\D+/g, ''); return d.length >= 10 ? d.slice(-10) : d; };
  function ensureParty(pp) {
    const d = activeData(); if (!d) return null;
    const k = key10(pp.phone);
    let p = (k.length >= 10 && d.parties.find((x) => key10(x.phone) === k)) || d.parties.find((x) => (x.name || '').trim().toLowerCase() === (pp.name || '').trim().toLowerCase());
    if (!p) {
      p = { id: uid('pty'), name: pp.name || pp.phone || 'Customer', type: 'customer', phone: pp.phone || '', email: '', gstin: '', pan: '', state: '', placeOfSupply: '', address: pp.address || '', shipping: '', destination: pp.city || '', openingBalance: 0, creditLimit: 0 };
      d.parties.push(p); save();
    } else if (!p.phone && pp.phone) { p.phone = pp.phone; save(); }
    return p;
  }
  function ensureProduct(it) {
    const d = activeData();
    let p = d.products.find((x) => (x.name || '').trim().toLowerCase() === (it.name || '').trim().toLowerCase());
    if (!p) {
      p = { id: uid('prd'), name: it.name, hsn: it.hsn || '', unit: it.unit || 'Nos', salePrice: +it.rate || 0, purchasePrice: 0, taxRate: it.taxRate == null ? (+DB.settings.defaultGst || 0) : +it.taxRate, openingStock: 0 };
      d.products.push(p); save();
    }
    return p;
  }

  // ---------- Make PI / invoice from Pilot ----------
  function openPrefill(f) {
    if (!activeCompany()) return;
    const party = ensureParty(f.party);
    LI = (f.items || []).map((it) => { const p = ensureProduct(it); return { productId: p.id, name: p.name, qty: +it.qty || 1, rate: +it.rate || +p.salePrice || 0, taxRate: it.taxRate == null ? (+p.taxRate || 0) : +it.taxRate, disc: 0, unit: p.unit }; });
    if (!LI.length) LI = [blankLine()];
    const rec = { partyId: party ? party.id : '', date: todayISO(), notes: f.notes || '', items: LI };
    DOC = { kind: f.kind, id: null, rec, pilot: f.link };
    currentView = 'docedit';
    document.querySelectorAll('.nav-item').forEach((b) => b.classList.toggle('active', b.dataset.view === docParent(f.kind)));
    document.getElementById('pageTitle').textContent = 'New ' + docTitle(f.kind);
    document.getElementById('pageSub').textContent = 'For ' + (party ? party.name : '') + (f.notes ? ' · ' + f.notes : '');
    render(); liTotals(docPriceKey(f.kind));
    if (party && typeof docPartyChosen === 'function') docPartyChosen(party.id);
    history.replaceState(null, '', P.urls.self);
  }
  // A prefilled document is new: show "New … / Next number" instead of "Edit … / undefined".
  const _ed = window.viewDocEditor;
  window.viewDocEditor = function () {
    let h = _ed.apply(this, arguments);
    if (DOC && !DOC.id && DOC.rec && !DOC.rec.number) {
      h = h.replace('<h3>Edit ' + docTitle(DOC.kind) + '</h3><div class="sub">undefined</div>', '<h3>New ' + docTitle(DOC.kind) + '</h3><div class="sub">Next number: ' + peekNo(DOC.kind, pfx(DOC.kind)) + '</div>');
    }
    return h;
  };
  // Remember which lead / order a document was made for.
  const _saveDoc = window.saveDocEditor;
  window.saveDocEditor = function () {
    const link = DOC && DOC.pilot, k = DOC && DOC.kind, editing = DOC && DOC.id;
    const arr = k ? docArr(k) : null, before = arr ? arr.length : 0;
    _saveDoc.apply(this, arguments);
    if (link && !editing && arr && arr.length > before) { arr[arr.length - 1].pilot = link; save(); }
  };

  // ---------- Send on WhatsApp ----------
  async function pdfBlob(kind, id) {
    await ensureJsPDF();
    const api = window.jspdf.jsPDF.API, orig = api.save; let out = null;
    api.save = function (name) { out = { blob: this.output('blob'), name }; return this; };
    const t = window.toast; window.toast = () => {};
    try { await savePDF(kind, id); } finally { api.save = orig; window.toast = t; }
    return out;
  }
  window.pilotSendWA = async function (kind, id) {
    const rec = docArr(kind).find((x) => x.id === id); if (!rec) return;
    const party = activeData().parties.find((x) => x.id === rec.partyId) || {};
    if (key10(party.phone).length < 10) { toast('Add the party\'s mobile number first (Parties → edit)'); return; }
    const c = activeCompany() || {};
    const words = { pi: 'Proforma invoice', invoice: 'Invoice', creditnote: 'Credit note', debitnote: 'Debit note', purchase: 'Purchase bill' }[kind] || 'Document';
    const first = (party.name || '').split(' ')[0];
    const caption = prompt('Message with the PDF', (first ? 'Namaste ' + first + ' ji, ' : '') + words.toLowerCase() + ' ' + rec.number + ' for ' + money(rec.total) + ' is attached. ' + (kind === 'pi' ? 'Please check and confirm the order.' : 'Thank you for your business.') + '\n— ' + (c.name || ''));
    if (caption === null) return;
    show('Making the PDF…', true);
    let pdf;
    try { pdf = await pdfBlob(kind, id); } catch (e) { show('Could not make the PDF', true); return; }
    if (!pdf) { show('Could not make the PDF', true); return; }
    const fd = new FormData();
    fd.append('pdf', pdf.blob, (rec.number || 'document') + '.pdf');
    fd.append('phone', party.phone); fd.append('name', party.name || ''); fd.append('caption', caption);
    fd.append('number', rec.number || ''); fd.append('kind', kind); fd.append('total', rec.total || 0);
    if (rec.pilot && rec.pilot.lead_id) fd.append('lead_id', rec.pilot.lead_id);
    show('Sending on WhatsApp…', true);
    const res = await fetch(P.urls.send, { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': P.csrf }, body: fd });
    const j = await res.json().catch(() => ({}));
    if (!res.ok) { show(j.error || j.message || 'Could not send', true); toast(j.error || j.message || 'Could not send'); return; }
    rec.sentAt = new Date().toISOString(); save();
    show('Sent on WhatsApp ✓');
    toast('Sent to ' + (party.name || party.phone) + ' on WhatsApp');
  };
  const _page = window.viewDocPage;
  window.viewDocPage = function () {
    let h = _page.apply(this, arguments);
    if (!DOCVIEW || DOCVIEW.kind === 'purchase') return h;
    const btn = '<button class="btn btn-ghost btn-sm" onclick="pilotSendWA(\'' + DOCVIEW.kind + '\',\'' + DOCVIEW.id + '\')" title="Send this PDF to the party on WhatsApp"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 11.5a8.4 8.4 0 0 1-12.4 7.4L3 21l2.1-5.4A8.4 8.4 0 1 1 21 11.5z"/></svg>Send on WhatsApp</button>';
    return h.replace('<button class="btn btn-primary btn-sm" onclick="savePDF(', btn + '<button class="btn btn-primary btn-sm" onclick="savePDF(');
  };

  // ---------- Start ----------
  if (P.prefill) setTimeout(() => openPrefill(P.prefill), 60);
  else if (/^#(pi|invoice|receipt)$/.test(location.hash)) setTimeout(() => { const h = location.hash.slice(1); history.replaceState(null, '', P.urls.self); if (!activeCompany()) return; if (h === 'pi') piForm(); else if (h === 'invoice') invoiceForm(); else receiptVoucher(); }, 60);
  if (!P.version && DB.companies && DB.companies.length) setTimeout(push, 300); // first open: keep the starter company
})();
