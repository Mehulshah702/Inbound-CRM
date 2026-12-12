// "Give back to AI": an optional note for the AI on what to do next (used in its next replies).
window.pilotHandback = function (name) {
  return new Promise((resolve) => {
    const d = document.createElement('dialog');
    d.className = 'hb-dlg';
    d.innerHTML = `<form method="dialog">
      <h3>Give the chat back to AI</h3>
      <p class="hb-sub">The AI reads the whole chat, including what you wrote, and carries on from there.</p>
      <label for="hb-note">Anything it should know or do next? <span>(optional)</span></label>
      <textarea id="hb-note" rows="3" maxlength="400" placeholder="e.g. I promised delivery by Friday. Offer 5% if they order 10 bags."></textarea>
      <div class="hb-chips">
        <button type="button" data-t="Confirm the order and ask for the address.">Close the order</button>
        <button type="button" data-t="Share the price list and ask what quantity they need.">Send price list</button>
        <button type="button" data-t="I already gave my best price. Do not offer more discount.">No more discount</button>
        <button type="button" data-t="Follow up politely if they go quiet.">Follow up politely</button>
      </div>
      <div class="hb-acts"><button class="btn" value="cancel">Cancel</button><button class="btn primary" value="ok">Give back to AI</button></div>
    </form>`;
    document.body.appendChild(d);
    const ta = d.querySelector('textarea');
    d.querySelectorAll('[data-t]').forEach((b) => b.addEventListener('click', () => { ta.value = (ta.value.trim() ? ta.value.trim() + ' ' : '') + b.dataset.t; ta.focus(); }));
    ta.addEventListener('keydown', (e) => { if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) { e.preventDefault(); d.close('ok'); } });
    d.addEventListener('close', () => { const v = d.returnValue === 'ok' ? ta.value.trim() : null; d.remove(); resolve(v); });
    d.showModal(); ta.focus();
  });
};
