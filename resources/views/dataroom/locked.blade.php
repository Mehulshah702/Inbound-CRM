@extends('layouts.app')
@section('title', 'Data center')
@section('subtitle', 'Locked. Everything your team has collected or written is kept here.')

@section('content')
<div class="dc-lock">
    <form class="card dc-pad" method="post" action="{{ route('datacenter.unlock') }}" id="dc-form" autocomplete="off">
        @csrf
        <div class="dc-ico" aria-hidden="true"><svg viewBox="0 0 24 24" class="i"><rect x="5" y="10.500" width="14" height="10" rx="2.500"/><path d="M8 10.500V7.500a4 4 0 0 1 8 0v3M12 14.500v2.500"/></svg></div>
        <h2>Enter the passcode</h2>
        @if (! $allowed)
            <p class="muted">Your role does not include the data center. Ask the Director to add "Enter the data center" to your role.</p>
        @else
            <p class="muted">The data center opens for {{ \App\Pilot\DataCenter::MINUTES }} minutes.</p>
            <input type="password" name="code" id="dc-code" inputmode="numeric" pattern="[0-9]*" maxlength="8" required autofocus aria-label="Passcode" class="dc-code">
            <div class="dc-dots" id="dc-dots" aria-hidden="true"></div>
            <div class="dc-keys" role="group" aria-label="Number pad">
                @foreach ([1, 2, 3, 4, 5, 6, 7, 8, 9] as $k)<button type="button" data-k="{{ $k }}">{{ $k }}</button>@endforeach
                <button type="button" data-k="back" aria-label="Delete last digit">⌫</button><button type="button" data-k="0">0</button><button type="submit" class="ok" aria-label="Open">✓</button>
            </div>
            @if ($isDefault)<p class="small" style="color:var(--amber);margin-top:12px">You are still using the starting passcode. Change it under Settings → Security.</p>@endif
        @endif
    </form>
</div>
<style>
.dc-lock { display: grid; place-items: center; min-height: calc(100vh / var(--z, 1) - 220px); }
.dc-pad { width: min(360px, 100%); text-align: center; display: flex; flex-direction: column; align-items: center; gap: 10px; padding: 30px 26px; }
.dc-ico { width: 64px; height: 64px; border-radius: 20px; display: grid; place-items: center; background: rgb(var(--acc) / .14); color: var(--mint); } .dc-ico .i { width: 30px; height: 30px; }
input.dc-code[type=password] { position: absolute; left: 0; top: 0; opacity: 0; pointer-events: none; width: 1px; height: 1px; padding: 0; border: 0; }
.dc-dots { display: flex; gap: 10px; height: 18px; margin: 6px 0; } .dc-dots i { width: 14px; height: 14px; border-radius: 50%; background: var(--mint); box-shadow: 0 0 10px rgb(var(--acc) / .6); }
.dc-keys { display: grid; grid-template-columns: repeat(3, 72px); gap: 10px; margin-top: 4px; }
.dc-keys button { height: 58px; border-radius: 18px; border: 1px solid var(--line); background: var(--glass); color: var(--ink); font: inherit; font-size: 21px; font-weight: 600; cursor: pointer; }
.dc-keys button:hover, .dc-keys button:focus-visible { border-color: var(--mint); outline: none; } .dc-keys .ok { background: var(--mint); color: var(--mint-ink); border-color: transparent; }
.dc-pad.shake { animation: dcshake .35s; } @keyframes dcshake { 25% { transform: translateX(-8px); } 75% { transform: translateX(8px); } }
</style>
<script>
(function () {
  const input = document.getElementById('dc-code'); if (!input) return;
  const dots = document.getElementById('dc-dots');
  const draw = () => { dots.innerHTML = '<i></i>'.repeat(input.value.length); };
  document.querySelectorAll('[data-k]').forEach((b) => b.addEventListener('click', () => {
    if (b.dataset.k === 'back') input.value = input.value.slice(0, -1); else if (input.value.length < 8) input.value += b.dataset.k;
    draw(); input.focus();
  }));
  input.addEventListener('input', () => { input.value = input.value.replace(/\D/g, '').slice(0, 8); draw(); });
  document.addEventListener('keydown', (e) => { if (document.activeElement !== input && /^[0-9]$/.test(e.key)) { input.focus(); } });
  if (document.querySelector('.toast.err, .flash.err')) document.querySelector('.dc-pad').classList.add('shake');
})();
</script>
@endsection
