@extends('layouts.app')
@section('title', 'WhatsApp')
@section('subtitle', 'Numbers your AI team answers on')
@section('actions')
    @unless ($channels->where('driver', 'simulator')->where('is_active', true)->count())
        <form method="post" action="{{ route('channels.testphone') }}">@csrf<button class="btn">Add test phone</button></form>
    @endunless
    <button class="btn primary" data-open="dlg-number"><x-icon name="plus" /> Add number</button>
@endsection

@php $tone = ['connected' => 'mint', 'qr' => 'amber', 'connecting' => 'amber', 'reconnecting' => 'amber', 'logged_out' => 'rose', 'qr_timeout' => 'rose', 'replaced' => 'rose', 'banned' => 'rose', 'stopped' => '', 'idle' => ''];
$label = ['replaced' => 'Used elsewhere', 'banned' => 'Blocked', 'qr_timeout' => 'QR expired', 'logged_out' => 'Logged out']; @endphp

@section('content')
<div class="stack" style="gap:16px">
    <div class="card" id="gw" data-url="{{ route('channels.gateway') }}" data-step="{{ $gw['step'] }}">
        <div class="row wrap">
            <span class="dot {{ $gw['running'] ? '' : 'off' }}" id="gw-dot"></span>
            <h2 id="gw-title">{{ $gw['running'] ? 'WhatsApp gateway is running' : 'WhatsApp gateway is not running' }}</h2>
            <button type="button" class="btn sm primary right" id="gw-start" @if ($gw['running']) hidden @endif>Start the gateway</button>
            <a class="btn sm" href="{{ route('settings') }}#whatsapp">Gateway settings</a>
        </div>
        <p class="small" style="margin-top:10px;color:var(--ink-2)" id="gw-text">{{ \App\Pilot\WhatsApp\GatewayManager::explain($gw['step']) }}</p>
        <div class="row wrap small muted" style="margin-top:8px;gap:8px 16px">
            <span>Node.js: <b style="color:var(--ink)">{{ $gw['node'] ? 'version '.$gw['node'] : 'not found' }}</b></span>
            <span>Gateway files: <b style="color:var(--ink)">{{ $gw['installed'] ? 'installed' : 'not installed' }}</b></span>
        </div>
        <details style="margin-top:10px"><summary class="small muted" style="cursor:pointer">Gateway log (last lines)</summary><pre class="out small" id="gw-log" style="margin-top:8px;white-space:pre-wrap">{{ implode("\n", $gw['log']) ?: 'Nothing logged yet.' }}</pre></details>
    </div>

    <div class="grid g3">
        @foreach ($channels->where('is_active', true) as $c)
            <div class="card stack" style="gap:12px" data-channel="{{ $c->id }}">
                <div class="row"><span class="ico"><x-icon name="{{ $c->driver === 'simulator' ? 'phone' : 'whatsapp' }}" /></span>
                    <div class="grow"><h2 class="truncate">{{ $c->name }}</h2><div class="small muted">{{ $c->phone ? '+'.$c->phone : ($c->driver === 'simulator' ? 'Built-in, no real messages' : 'Not linked yet') }}{{ $c->wa_name ? ' · '.$c->wa_name : '' }}</div></div>
                    <span class="chip {{ $tone[$c->status] ?? '' }}" data-status>{{ $label[$c->status] ?? ucfirst(str_replace('_', ' ', $c->status)) }}</span>
                </div>
                @if ($c->status_note && $c->status !== 'connected')<p class="small" style="margin:0;color:{{ in_array($c->status, ['logged_out', 'replaced', 'banned', 'qr_timeout']) ? 'var(--rose)' : 'var(--muted)' }}">{{ $c->status_note }}</p>@endif
                <form method="post" action="{{ route('channels.toggle', $c) }}">@csrf
                    <label class="switch"><input type="checkbox" @checked($c->ai_enabled) onchange="this.form.submit()"><i></i> AI team replies on this number</label>
                </form>
                <div class="row wrap">
                    @if ($c->driver === 'simulator')
                        <a class="btn sm primary" href="{{ route('simulator') }}">Open test phone</a>
                        <form class="right" method="post" action="{{ route('channels.destroy', $c) }}" data-confirm="Remove the test phone? You can add it back later.">@csrf @method('delete')<button class="btn sm icon danger" title="Remove the test phone" aria-label="Remove the test phone"><x-icon name="trash" /></button></form>
                    @else
                        <button class="btn sm primary" data-qr data-start="{{ route('channels.start', $c) }}" data-poll="{{ route('channels.status', $c) }}">{{ $c->status === 'connected' ? 'Check connection' : 'Show QR' }}</button>
                        @if ($c->status === 'connected')
                            <form method="post" action="{{ route('channels.names', $c) }}">@csrf<button class="btn sm" title="Show the names saved in your phone's contacts, like WhatsApp Web">Sync names from phone</button></form>
                        @endif
                        <form method="post" action="{{ route('channels.logout', $c) }}" data-confirm="Log this number out of Pilot?">@csrf<button class="btn sm">Log out</button></form>
                        <form class="right" method="post" action="{{ route('channels.destroy', $c) }}" data-confirm="Remove this number? Chat history is kept.">@csrf @method('delete')<button class="btn sm icon danger"><x-icon name="trash" /></button></form>
                    @endif
                </div>
            </div>
        @endforeach
    </div>

    <div class="card" style="border-color:rgba(242,179,107,.3)">
        <div class="row" style="align-items:flex-start"><x-icon name="alert" style="color:var(--amber);margin-top:2px" />
            <div class="small" style="color:var(--ink-2)"><b>About this connection.</b> Numbers are linked by QR like WhatsApp Web (the WhatsApp Lite method), not the official WhatsApp Business API. It is free and quick, but WhatsApp can log out or restrict a number that looks automated. Pilot paces replies with typing delays and daily limits to lower that risk. Use a dedicated business number, and keep the phone online at least once every 14 days.</div></div>
    </div>
</div>

<dialog id="dlg-number">
    <form method="post" action="{{ route('channels.store') }}">
        @csrf
        <div class="dh"><h2>Add WhatsApp number</h2><button type="button" class="btn icon right" data-close><x-icon name="x" /></button></div>
        <div class="db"><label class="f">Name for this number</label><input type="text" name="name" required placeholder="e.g. Sales number"><div class="hint">After adding, press "Show QR" and scan it from WhatsApp → Linked devices → Link a device.</div></div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Add number</button></div>
    </form>
</dialog>

<dialog id="dlg-qr">
    <div class="dh"><h2>Link WhatsApp</h2><button type="button" class="btn icon right" data-close><x-icon name="x" /></button></div>
    <div class="db stack" style="align-items:center;text-align:center">
        <div class="qr" id="qr-box">Starting…</div>
        <p class="muted" id="qr-text">On the phone: WhatsApp → Linked devices → Link a device, then scan this code.</p>
    </div>
</dialog>
@endsection

@push('scripts')
<script>
(function () {
  const dlg = document.getElementById('dlg-qr'), box = document.getElementById('qr-box'), text = document.getElementById('qr-text');
  let timer = null;
  const show = (info) => {
    if (info.error) { box.textContent = '⚠'; text.textContent = info.error; return; }
    if (info.status === 'connected') { box.textContent = '✓ Connected'; text.textContent = 'Linked' + (info.phone ? ' to +' + info.phone : '') + '. You can close this window.'; clearInterval(timer); setTimeout(() => location.reload(), 1500); return; }
    if (info.qr && String(info.qr).startsWith('data:image')) { box.innerHTML = '<img alt="WhatsApp QR code" src="' + info.qr + '">'; }
    else if (info.qr) { box.textContent = 'QR ready'; text.textContent = 'The gateway sent the QR as text. Update wa-gateway so it returns the QR as an image (data URL).'; }
    else {
      box.textContent = ({ connecting: 'Connecting…', reconnecting: 'Reconnecting…', qr_timeout: 'QR expired', logged_out: 'Logged out', replaced: 'Used elsewhere', banned: 'Blocked', stopped: 'Stopped' })[info.status] || ((info.status || 'starting') + '…');
      // Say why, in plain words, when WhatsApp closed the connection.
      const d = info.last_disconnect || {}, why = { 405: 'WhatsApp refused the connection (405). Make sure Pilot is updated to 11.10.2 or later.', 408: 'This computer cannot reach WhatsApp (408). Check the internet; Pilot keeps trying.', 440: 'Another program is using this WhatsApp login (440). Close any other WhatsApp connector on this computer.', 401: 'This number was logged out on the phone. Press Show QR to link it again.', 403: 'WhatsApp blocked this number from linked devices. Check WhatsApp on the phone.' };
      if (['reconnecting', 'logged_out', 'replaced', 'banned'].includes(info.status) && d.code) text.textContent = why[d.code] || ('WhatsApp closed the connection (code ' + d.code + '). Pilot keeps trying.');
    }
  };
  document.querySelectorAll('[data-qr]').forEach((btn) => btn.addEventListener('click', async () => {
    box.textContent = 'Starting…'; dlg.showModal(); clearInterval(timer);
    let first;
    try { first = await (await pilot.post(btn.dataset.start)).json(); } catch (e) { first = { error: 'Pilot itself did not answer. Check that ./start.sh is still running in Terminal.', fatal: true }; }
    show(first);
    if (first.fatal) return; // nothing to wait for: the message says what to do
    timer = setInterval(async () => { try { const d = await (await pilot.get(btn.dataset.poll)).json(); show(d); if (d.fatal) clearInterval(timer); } catch (e) {} }, 3000);
  }));
  dlg.addEventListener('close', () => clearInterval(timer));

  // Gateway card: start it from here, and keep checking while it installs or starts.
  const gw = document.getElementById('gw');
  const paint = (d) => {
    document.getElementById('gw-text').textContent = d.text;
    document.getElementById('gw-title').textContent = d.step === 'running' ? 'WhatsApp gateway is running' : d.step === 'installing' ? 'Installing the WhatsApp gateway…' : 'WhatsApp gateway is not running';
    document.getElementById('gw-dot').classList.toggle('off', d.step !== 'running');
    document.getElementById('gw-start').hidden = d.step === 'running' || d.step === 'installing';
    document.getElementById('gw-log').textContent = (d.log || []).join('\n') || 'Nothing logged yet.';
    if (d.step === 'running' && gw.dataset.step !== 'running') setTimeout(() => location.reload(), 800);
    gw.dataset.step = d.step;
  };
  const check = async (post) => { try { paint(await (await (post ? pilot.post(gw.dataset.url) : pilot.get(gw.dataset.url))).json()); } catch (e) { /* try again on the next round */ } };
  document.getElementById('gw-start').addEventListener('click', (e) => { e.target.textContent = 'Starting…'; check(true).then(() => { e.target.textContent = 'Start the gateway'; }); });
  if (gw.dataset.step !== 'running') setInterval(() => check(false), 4000);
})();
</script>
@endpush
