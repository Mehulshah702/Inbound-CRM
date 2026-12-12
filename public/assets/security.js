/* Settings → Your account → Quick sign-in: passcode and fingerprint / face (passkeys). */
(function () {
  const box = document.getElementById('quick-signin'); if (!box) return;
  const $ = (s) => box.querySelector(s);
  const toast = (t, e) => pilot.toast(t, e);
  const post = async (url, body) => { const r = await pilot.post(url, body); const j = await r.json().catch(() => ({})); if (!r.ok) throw new Error(j.error || j.message || 'Something went wrong.'); return j; };
  const b64u = (buf) => btoa(String.fromCharCode(...new Uint8Array(buf))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  const unb64u = (s) => Uint8Array.from(atob(s.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((s.length + 3) % 4)), (c) => c.charCodeAt(0));
  // Inputs here belong to no form field name, so the big Settings form never sends them.
  box.addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target.matches('input')) e.preventDefault(); });

  // ---- Passcode ----
  const form = $('#qs-pinform');
  $('#qs-pin-open').addEventListener('click', () => { form.hidden = false; $('#qs-pass').focus(); });
  $('#qs-pin-cancel').addEventListener('click', () => { form.hidden = true; });
  $('#qs-pin-save').addEventListener('click', async (e) => {
    const b = e.currentTarget; b.disabled = true;
    try {
      const j = await post(box.dataset.pin, { current_password: $('#qs-pass').value, pin: $('#qs-pin1').value.trim(), pin_confirmation: $('#qs-pin2').value.trim() });
      $('#qs-pin-state').textContent = `On: ${j.length} digits. Sign in on the lock screen with the keypad.`;
      form.hidden = true; ['#qs-pass', '#qs-pin1', '#qs-pin2'].forEach((s) => { $(s).value = ''; }); toast('Passcode saved.');
    } catch (err) { toast(err.message, true); }
    b.disabled = false;
  });
  $('#qs-pin-off')?.addEventListener('click', async () => {
    if (!confirm('Turn off the passcode? You will sign in with your password (or fingerprint / face).')) return;
    try { await post(box.dataset.pinRemove, {}); $('#qs-pin-state').textContent = 'Off. Set 4 to 8 digits to sign in with a keypad instead of your password.'; $('#qs-pin-off').remove(); toast('Passcode turned off.'); } catch (err) { toast(err.message, true); }
  });

  // ---- Fingerprint / face ----
  const drawKeys = (keys) => {
    $('#qs-keys').innerHTML = keys.map((k) => `<div class="qs-key" data-id="${k.id}"><span class="qs-fp"></span><div><b>${String(k.name).replace(/[<>&]/g, '')}</b><small>Added ${k.added}${k.used ? ' · used ' + k.used : ''}</small></div><button type="button" class="btn sm" data-key-remove>Remove</button></div>`).join('');
  };
  const guessName = () => {
    const ua = navigator.userAgent;
    const dev = /iPhone/.test(ua) ? 'iPhone' : /iPad/.test(ua) ? 'iPad' : /Android/.test(ua) ? 'Android phone' : /Mac/.test(ua) ? 'Mac' : /Windows/.test(ua) ? 'Windows PC' : 'This device';
    const br = /Edg\//.test(ua) ? 'Edge' : /Chrome\//.test(ua) ? 'Chrome' : /Safari\//.test(ua) ? 'Safari' : /Firefox\//.test(ua) ? 'Firefox' : '';
    return dev + (br ? ' · ' + br : '');
  };
  $('#qs-key-add').addEventListener('click', async (e) => {
    if (box.dataset.secure !== '1') { toast('This address cannot use fingerprint or face. Open Pilot at localhost.', true); return; }
    if (!window.PublicKeyCredential) { toast('This browser cannot use fingerprint or face.', true); return; }
    const b = e.currentTarget; b.disabled = true;
    try {
      const o = await post(box.dataset.opts, {});
      const cred = await navigator.credentials.create({ publicKey: {
        challenge: unb64u(o.challenge), rp: o.rp, user: { id: unb64u(o.user.id), name: o.user.name, displayName: o.user.displayName },
        pubKeyCredParams: [{ type: 'public-key', alg: -7 }, { type: 'public-key', alg: -257 }], timeout: 60000, attestation: 'none',
        authenticatorSelection: { userVerification: 'required', residentKey: 'preferred' },
        excludeCredentials: (o.exclude || []).map((c) => ({ type: 'public-key', id: unb64u(c.id) })) } });
      const r = cred.response;
      if (!r.getPublicKey || !r.getAuthenticatorData) throw new Error('Update this browser to add fingerprint or face sign-in.');
      const name = prompt('Name for this device', guessName()) || guessName();
      const j = await post(box.dataset.add, { id: b64u(cred.rawId), clientDataJSON: b64u(r.clientDataJSON), authenticatorData: b64u(r.getAuthenticatorData()),
        publicKey: b64u(r.getPublicKey()), alg: r.getPublicKeyAlgorithm(), name });
      drawKeys(j.keys); toast('Added. Next time, choose "Fingerprint / Face" on the lock screen.');
    } catch (err) { toast(err.name === 'NotAllowedError' ? 'Cancelled or timed out.' : err.name === 'InvalidStateError' ? 'This device is already added.' : err.message, true); }
    b.disabled = false;
  });
  $('#qs-keys').addEventListener('click', async (e) => {
    const b = e.target.closest('[data-key-remove]'); if (!b) return;
    const row = b.closest('.qs-key'); if (!confirm('Remove fingerprint / face sign-in for this device?')) return;
    try { const j = await post(box.dataset.remove.replace('__ID__', row.dataset.id), {}); drawKeys(j.keys); toast('Removed.'); } catch (err) { toast(err.message, true); }
  });
})();
