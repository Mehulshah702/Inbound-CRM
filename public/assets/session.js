/* Pilot Business Suite — keeps the login session and its security token fresh while a page stays open.
   This is what prevents "419 Page Expired": Pilot is an app that stays open for hours or days (and restarts),
   so the token in an open page can go stale. Three layers:
   1. every 10 minutes, and when the window comes back into view, the token is renewed;
   2. a form that has been open a while fetches a fresh token just before it is sent;
   3. any request that still comes back 419 is retried once with a fresh token. */
(function () {
  'use strict';
  const PING = (document.querySelector('meta[name=pilot-ping]') || {}).content || '/session/ping';
  const nativeFetch = window.fetch.bind(window);
  let last = Date.now();

  function setToken(t) {
    if (!t) return;
    const m = document.querySelector('meta[name=csrf-token]');
    if (m) m.content = t;
    document.querySelectorAll('input[name=_token]').forEach((i) => { i.value = t; });
    window.dispatchEvent(new CustomEvent('pilot:token', { detail: t }));
  }
  async function refresh() {
    try {
      const r = await nativeFetch(PING, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
      if (!r.ok) return null;
      const j = await r.json();
      setToken(j.token); last = Date.now();
      return j.token;
    } catch (e) { return null; }
  }
  window.pilotSession = { refresh, setToken };

  const current = () => (document.querySelector('meta[name=csrf-token]') || {}).content;

  // Scripts that read the token once when the page opened always send the current one instead.
  const nativeSetHeader = XMLHttpRequest.prototype.setRequestHeader;
  XMLHttpRequest.prototype.setRequestHeader = function (name, value) {
    if (String(name).toLowerCase() === 'x-csrf-token' && current()) value = current();
    return nativeSetHeader.call(this, name, value);
  };

  // 3. Retry once on 419, with the new token in the header and in the body.
  window.fetch = async function (input, init) {
    if (init && init.headers && current()) {
      const h = new Headers(init.headers);
      if (h.has('X-CSRF-TOKEN')) { h.set('X-CSRF-TOKEN', current()); init = Object.assign({}, init, { headers: h }); }
    }
    const res = await nativeFetch(input, init);
    if (res.status !== 419) return res;
    const method = String((init && init.method) || (input && input.method) || 'GET').toUpperCase();
    if (method === 'GET' || (init && init.__pilotRetry)) return res;
    let token = null;
    try { token = (await res.clone().json()).token; } catch (e) { token = null; }
    token = token || (await refresh());
    if (!token) return res;
    setToken(token); last = Date.now();
    const next = Object.assign({}, init || {}, { __pilotRetry: true });
    const h = new Headers((init && init.headers) || {}); h.set('X-CSRF-TOKEN', token); next.headers = h;
    const b = next.body;
    if (b instanceof FormData && b.has('_token')) b.set('_token', token);
    else if (b instanceof URLSearchParams && b.has('_token')) b.set('_token', token);
    else if (typeof b === 'string' && b.indexOf('"_token"') !== -1) { try { const o = JSON.parse(b); o._token = token; next.body = JSON.stringify(o); } catch (e) { /* leave it */ } }
    return nativeFetch(input, next);
  };

  // 2. Forms open longer than 5 minutes get a fresh token first, then send as usual.
  document.addEventListener('submit', (e) => {
    const f = e.target;
    if (!(f instanceof HTMLFormElement) || String(f.getAttribute('method') || '').toLowerCase() !== 'post') return;
    if (f.dataset.tokenFresh || Date.now() - last < 5 * 60 * 1000) return;
    e.preventDefault(); e.stopImmediatePropagation();
    const by = e.submitter && e.submitter.form === f ? e.submitter : undefined;
    refresh().then(() => {
      f.dataset.tokenFresh = '1';
      if (f.requestSubmit) f.requestSubmit(by); else f.submit();
      setTimeout(() => { delete f.dataset.tokenFresh; }, 1500);
    });
  }, true);

  // 1. Renew in the background, and when the window is shown again after a while.
  setInterval(() => { if (!document.hidden) refresh(); }, 10 * 60 * 1000);
  const back = () => { if (!document.hidden && Date.now() - last > 2 * 60 * 1000) refresh(); };
  document.addEventListener('visibilitychange', back);
  window.addEventListener('focus', back);
  window.addEventListener('pageshow', (e) => { if (e.persisted) refresh(); });
})();
