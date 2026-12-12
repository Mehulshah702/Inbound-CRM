@extends('layouts.app')
@section('title', 'Accounts')
@section('subtitle', 'PI, invoices, purchases, receipts, ledger and GST')

@section('content')
<div class="acc-wrap">
    <iframe id="acc-frame" title="Accounts" src="{{ $src }}" allow="clipboard-write"></iframe>
</div>
@endsection

@push('head')
<style>
    body.page-accounts .top > .grow, body.page-accounts .top > .cmd, body.page-accounts .top > .top-actions { display: none !important; }
    body.page-accounts .top { padding-bottom: 10px !important; row-gap: 0 !important; }
    body.page-accounts .main { padding-bottom: 12px !important; }
    .acc-wrap { position: relative; height: calc(100vh / var(--z, 1) - var(--acc-top, 92px)); min-height: 520px; border-radius: 16px; overflow: hidden; border: 1px solid var(--line); background: var(--panel); box-shadow: var(--shadow); }
    .acc-wrap iframe { display: block; width: 100%; height: 100%; border: 0; background: transparent; }
</style>
@endpush

@push('scripts')
<script>
(function () {
  document.body.classList.add('page-accounts');
  // Size the frame to what is left below the top bar.
  const wrap = document.querySelector('.acc-wrap');
  const fit = () => { const r = wrap.getBoundingClientRect(); const z = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--z')) || 1; document.documentElement.style.setProperty('--acc-top', Math.round(r.top / z + 14) + 'px'); };
  fit(); addEventListener('resize', fit);
  // #pi, #invoice, #receipt open a blank document inside.
  const f = document.getElementById('acc-frame');
  if (location.hash) f.src = f.src + location.hash;
})();
</script>
@endpush
