<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in · Pilot Business Suite</title>
    <script>(function(){var t;try{t=localStorage.getItem('pilot-theme')}catch(e){}if(t!=='light'&&t!=='dark'){t=window.matchMedia&&matchMedia('(prefers-color-scheme: light)').matches?'light':'dark'}document.documentElement.dataset.theme=t})();</script>
    <link rel="stylesheet" href="{{ asset('assets/pilot.css') }}?v=18">
    <link rel="stylesheet" href="{{ asset('assets/design.css') }}?v=7">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="pilot-ping" content="{{ route('session.ping') }}">
    <script src="{{ asset('assets/session.js') }}?v=1"></script>
</head>
<body>
<div class="login">
    <form class="card stack" method="post" action="{{ route('login') }}">
        @csrf
        <div class="brand" style="padding:0 0 6px">
            <div class="brand-mark"><x-icon name="pilot" /></div>
            <div><b>Pilot</b><span>Business Suite</span></div>
        </div>
        <div>
            <h1>Welcome back</h1>
            <p class="muted" style="margin-top:4px">Your AI team is at work. Sign in to your office.</p>
        </div>
        @if ($errors->any())<div class="chip rose" style="white-space:normal;padding:8px 12px">{{ $errors->first() }}</div>@endif
        @php $co = \App\Support\Tenant::find(\App\Support\Tenant::current()); @endphp
        @if (\App\Support\Tenant::many())
            <div><label class="f" for="company">Company code</label><input id="company" name="company" value="{{ old('company', \App\Support\Tenant::current()) }}" autocomplete="organization" required pattern="[A-Za-z0-9]{2,20}" spellcheck="false" style="text-transform:lowercase">
                <span class="tiny muted">You are signing in to <b>{{ $co['name'] ?? 'Main company' }}</b>. Your company code is in the link you were given.</span></div>
        @endif
        <div><label class="f" for="email">Email</label><input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus></div>
        <div><label class="f" for="password">Password</label><input id="password" type="password" name="password" required></div>
        <button class="btn primary" style="padding:12px">Sign in <x-icon name="arrow" /></button>
    </form>
</div>
</body>
</html>
