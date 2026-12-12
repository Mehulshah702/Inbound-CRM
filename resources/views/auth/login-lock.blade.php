<!DOCTYPE html>
@php
    $many = \App\Support\Tenant::many();
    $co = \App\Support\Tenant::find(\App\Support\Tenant::current());
    $company = ($last['company'] ?? '') ?: (\App\Pilot\Settings::get('business_name') ?: ($co['name'] ?? 'Pilot Business Suite'));
    $switch = ! $last || old('email') && old('email') !== ($last['email'] ?? null);
    $quick = $quick ?? ['pin' => 0, 'pin_locked' => false, 'keys' => 0, 'secure' => false, 'alt' => null];
    $hasPin = ! $switch && $quick['pin'] > 0;
    $hasKey = ! $switch && $quick['keys'] > 0;
    $start = $errors->any() ? 'password' : ($hasPin && ! $quick['pin_locked'] ? 'pin' : ($hasKey && $quick['secure'] ? 'finger' : 'password'));
@endphp
<html lang="en" data-style="{{ $style }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in · Pilot Business Suite</title>
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="pilot-ping" content="{{ route('session.ping') }}">
    <script src="{{ asset('assets/session.js') }}?v=1"></script>
    <script>(function(){var h=document.documentElement;try{var s=localStorage.getItem('pilot-style');if(s&&/^(clean|graphite|green|kommo|midnight)$/.test(s))h.dataset.style=s;var t=localStorage.getItem('pilot-lock-theme');h.dataset.lock=/^(neon|aurora|particles|waves|classic)$/.test(t||'')?t:'neon'}catch(e){h.dataset.lock='neon'}if(/PilotMac\//.test(navigator.userAgent))h.classList.add('mac-app')})();</script>
    <link rel="stylesheet" href="{{ asset('assets/lock.css') }}?v=1">
</head>
<body>
<canvas id="bg" aria-hidden="true"></canvas>
<div class="veil" aria-hidden="true"></div>
<main class="lock" id="lock" data-start="{{ $start }}" data-pin-len="{{ $quick['pin'] }}" data-email="{{ $switch ? '' : ($last['email'] ?? '') }}"
      data-pin-url="{{ route('login.pin') }}" data-key-opts="{{ route('login.passkey.options') }}" data-key-url="{{ route('login.passkey') }}"
      data-secure="{{ $quick['secure'] ? 1 : 0 }}" data-alt="{{ $quick['alt'] }}">
    <section class="intro">
        <div class="mark" aria-hidden="true"><svg viewBox="0 0 32 32"><path d="M6 15.2 26 6l-7.2 20-3.9-8.3z" fill="currentColor"/><path d="M14.9 17.7 26 6" stroke="rgba(0,0,0,.35)" stroke-width="1.4"/></svg></div>
        <h1>Pilot <span>Business Suite</span></h1>
        <p class="tag">Your AI-run office. Sales, WhatsApp chats, leads, orders and accounts, working together in one place.</p>
        <ul class="feats" id="feats">
            <li><i><svg viewBox="0 0 24 24"><path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.8A8 8 0 1 1 21 12z"/></svg></i><div><b>AI employees on WhatsApp</b><span>They reply, follow up and close sales, day and night.</span></div></li>
            <li><i><svg viewBox="0 0 24 24"><path d="M12 21s-7-6.2-7-11a7 7 0 0 1 14 0c0 4.8-7 11-7 11z"/><circle cx="12" cy="10" r="2.5"/></svg></i><div><b>Live lead map and Lead Bank</b><span>Find buyers anywhere in India and keep every lead in one bank.</span></div></li>
            <li><i><svg viewBox="0 0 24 24"><path d="M4 5h4v14H4zM10 5h4v9h-4zM16 5h4v6h-4z"/></svg></i><div><b>Pipeline, orders and accounts</b><span>From first hello to invoice and payment, without spreadsheets.</span></div></li>
            <li><i><svg viewBox="0 0 24 24"><path d="M12 3 3 8l9 5 9-5-9-5zM3 13l9 5 9-5M3 17.5l9 5 9-5"/></svg></i><div><b>A 3D office you can watch</b><span>See who is talking to which customer, live.</span></div></li>
        </ul>
        <div class="co"><span class="dotlive"></span>{{ $company }}</div>
    </section>

    <div class="who {{ $errors->any() ? 'shake' : '' }}" id="who">
        @if (! $switch)
            <div class="av" style="--c: {{ $last['color'] ?? '#ffffff' }}"><span>{{ mb_strtoupper(mb_substr($last['name'] ?? '?', 0, 1)) }}</span><i class="ring"></i></div>
            <div class="name">{{ $last['name'] }}</div>
            <div class="role">{{ implode(' · ', array_filter([$last['role'] ?? '', $company])) }}</div>
        @else
            <div class="av none"><svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="1.6" stroke-linecap="round"><circle cx="12" cy="8.5" r="3.5"/><path d="M5 20a7 7 0 0 1 14 0"/></svg><i class="ring"></i></div>
            <div class="name">Sign in</div>
            <div class="role">{{ $company }}</div>
        @endif

        @if (! $switch)
        <div class="ways" role="tablist" aria-label="How to sign in">
            <button type="button" role="tab" data-way="pin"><svg viewBox="0 0 24 24"><circle cx="6" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="18" cy="12" r="1.6"/></svg>Passcode</button>
            <button type="button" role="tab" data-way="finger"><svg viewBox="0 0 24 24"><path d="M7 11a5 5 0 0 1 10 0v1"/><path d="M9 18c1-1.6 1.4-3.5 1.4-5.5a1.6 1.6 0 0 1 3.2 0c0 2.4-.4 4.8-1.6 6.8"/><path d="M15.5 14.5c0 2-.4 3.8-1 5.4M5.5 15c.6-1.2 1-2.4 1-4"/></svg>Fingerprint</button>
            <button type="button" role="tab" data-way="face"><svg viewBox="0 0 24 24"><path d="M4 8V6a2 2 0 0 1 2-2h2M16 4h2a2 2 0 0 1 2 2v2M20 16v2a2 2 0 0 1-2 2h-2M8 20H6a2 2 0 0 1-2-2v-2"/><path d="M9 9.5v1M15 9.5v1M12 9.5v3.5h-1M9.5 16a3.5 3.5 0 0 0 5 0"/></svg>Face ID</button>
            <button type="button" role="tab" data-way="password"><svg viewBox="0 0 24 24"><rect x="4" y="10" width="16" height="10" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>Password</button>
        </div>
        @endif

        {{-- Passcode --}}
        <section class="way" data-pane="pin" hidden>
        @if ($hasPin)
            <label class="dots" id="dots" for="pin-in" title="Type your passcode">@for ($i = 0; $i < $quick['pin']; $i++)<i></i>@endfor
                <input id="pin-in" type="password" inputmode="numeric" pattern="[0-9]*" maxlength="{{ $quick['pin'] }}" autocomplete="off" aria-label="Passcode, {{ $quick['pin'] }} digits"></label>
            <div class="msg soft" id="pin-hint">Type your passcode</div>
            <div class="pad" id="pad" hidden>
                @foreach ([1, 2, 3, 4, 5, 6, 7, 8, 9] as $n)<button type="button" data-k="{{ $n }}"><b>{{ $n }}</b><small>{{ ['', '', 'ABC', 'DEF', 'GHI', 'JKL', 'MNO', 'PQRS', 'TUV', 'WXYZ'][$n] }}</small></button>@endforeach
                <span></span><button type="button" data-k="0"><b>0</b></button>
                <button type="button" data-k="del" class="del" aria-label="Delete"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 5H9l-6 7 6 7h12a1 1 0 0 0 1-1V6a1 1 0 0 0-1-1zM17 9l-6 6M11 9l6 6"/></svg></button>
            </div>
            <button type="button" class="link" id="pad-toggle">Show keypad</button>
            <div class="msg" id="pin-msg" role="alert">{{ $quick['pin_locked'] ? 'Passcode is locked for a while after wrong tries. Use your password.' : '' }}</div>
        @else
            <div class="setup"><b>Passcode is not set up yet</b><span>Sign in with your password once, then open Settings → Your account → Quick sign-in → Set passcode.</span></div>
        @endif
        </section>

        {{-- Fingerprint and Face ID: both are passkeys; the device asks for the finger or the face --}}
        @foreach (['finger' => ['Fingerprint', 'Touch the fingerprint sensor (Touch ID, Windows Hello or your phone) when asked.'], 'face' => ['Face ID', 'Look at the camera (Face ID or Windows Hello face) when asked.']] as $kind => [$label, $how])
        <section class="way" data-pane="{{ $kind }}" hidden>
            <button type="button" class="scan {{ $kind }}" data-scan="{{ $kind }}" aria-label="Sign in with {{ $label }}">
                @if ($kind === 'finger')
                <svg viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M18 26a14 14 0 0 1 28 0v4"/><path d="M24 44c2-4 3-9 3-14a5 5 0 0 1 10 0c0 6-1 12-4 17"/><path d="M32 30c0 8-2 15-6 21"/><path d="M41 36c0 6-1 11-3 15"/><path d="M14 40c2-3 3-6 3-10M47 44c1-2 1-4 1-6"/><path d="M22 18a18 18 0 0 1 24 2"/></svg>
                @else
                <svg viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 20v-5a5 5 0 0 1 5-5h5M44 10h5a5 5 0 0 1 5 5v5M54 44v5a5 5 0 0 1-5 5h-5M20 54h-5a5 5 0 0 1-5-5v-5"/><path d="M24 25v3M40 25v3M32 25v10h-3M25 42a10 10 0 0 0 14 0"/></svg>
                @endif
                <i class="beam"></i>
            </button>
            <div class="msg soft" data-msg="{{ $kind }}">{{ $hasKey ? $how : 'Not set up yet. Sign in with your password once, then Settings → Your account → Quick sign-in → Add this device.' }}</div>
            @if (! $quick['secure'] && $quick['alt'])<a class="alt" href="{{ $quick['alt'] }}">{{ $label }} works at {{ preg_replace('#/login$#', '', $quick['alt']) }}. Open it</a>@endif
        </section>
        @endforeach

        {{-- Password --}}
        <section class="way" data-pane="password" hidden>
            <form method="post" action="{{ route('login') }}" id="f" autocomplete="on">
                @csrf
                @if (! $switch)
                    <input type="hidden" name="email" value="{{ $last['email'] }}" autocomplete="username">
                @else
                    <label class="pill plain"><input type="email" name="email" value="{{ old('email') }}" placeholder="Email" required autocomplete="username" aria-label="Email"></label>
                @endif
                <div class="pill" id="co-row" @unless ($many && ($errors->has('company') || request()->boolean('company'))) hidden @endunless>
                    <input name="company" id="company" value="{{ old('company', \App\Support\Tenant::current()) }}" placeholder="Company code" pattern="[A-Za-z0-9]{2,20}" spellcheck="false" aria-label="Company code" style="text-transform:lowercase" @unless ($many) disabled @endunless>
                </div>
                <label class="pill">
                    <input type="password" name="password" placeholder="Enter password" required autocomplete="current-password" aria-label="Password">
                    <button class="go" aria-label="Sign in"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
                </label>
            </form>
            @if ($errors->any())<div class="msg" role="alert">{{ $errors->first() }}</div>@endif
            @if ($switch && $quick['secure'])<button type="button" class="link" id="key-any">Sign in with fingerprint or Face ID instead</button>@endif
            <div class="hint">Your Pilot password, not your Mac password.</div>
        </section>
    </div>

    <div class="opts">
        <a class="opt" href="{{ route('login') }}?switch=1"><span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="9" cy="8" r="3.5"/><path d="M3 20a6 6 0 0 1 12 0M16 4.5a3.5 3.5 0 0 1 0 7M18 14.5a6 6 0 0 1 3 5.5"/></svg></span>Switch user</a>
        @if ($many)<button type="button" class="opt" id="other-co"><span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M4 21V5a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v16M16 9h2a2 2 0 0 1 2 2v10M8 7h4M8 11h4M8 15h4M2 21h20"/></svg></span>Other company</button>@endif
        <button type="button" class="opt" id="forgot"><span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .8-1 1.5V14M12 17h.01"/></svg></span>Forgot</button>
    </div>
    <div class="themes" role="radiogroup" aria-label="Lock screen theme">
        @foreach (['neon' => 'Neon', 'aurora' => 'Aurora', 'particles' => 'Network', 'waves' => 'Waves', 'classic' => 'Still'] as $k => $v)<button type="button" role="radio" data-theme="{{ $k }}" title="{{ $v }}" aria-label="{{ $v }} theme"><i></i></button>@endforeach
    </div>
    <div class="note" id="note" role="status"></div>
</main>
<script src="{{ asset('assets/lock.js') }}?v=1"></script>
</body>
</html>
