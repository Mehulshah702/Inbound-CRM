<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Set up your business · Pilot Business Suite</title>
    <script>(function(){var t;try{t=localStorage.getItem('pilot-theme')}catch(e){}if(t!=='light'&&t!=='dark'){t=window.matchMedia&&matchMedia('(prefers-color-scheme: light)').matches?'light':'dark'}document.documentElement.dataset.theme=t})();</script>
    <link rel="stylesheet" href="{{ asset('assets/pilot.css') }}?v=18">
    <link rel="stylesheet" href="{{ asset('assets/design.css') }}?v=7">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="pilot-ping" content="{{ route('session.ping') }}">
    <script src="{{ asset('assets/session.js') }}?v=1"></script>
</head>
<body>
<div class="login">
    <form class="card stack" method="post" action="{{ route('setup') }}">
        @csrf
        <div class="brand" style="padding:0 0 6px">
            <div class="brand-mark"><x-icon name="pilot" /></div>
            <div><b>Pilot</b><span>Business Suite</span></div>
        </div>
        <div>
            <h1>Set up your business</h1>
            <p class="muted" style="margin-top:4px">Your office is empty. Create your Director login, then build your offices, team and products.</p>
        </div>
        @if ($errors->any())<div class="chip rose" style="white-space:normal;padding:8px 12px">{{ $errors->first() }}</div>@endif
        <div><label class="f" for="company">Company name</label><input id="company" type="text" name="company" value="{{ old('company') }}" required maxlength="120" autofocus></div>
        <div><label class="f" for="name">Your name</label><input id="name" type="text" name="name" value="{{ old('name') }}" required maxlength="60"></div>
        <div><label class="f" for="email">Your login email</label><input id="email" type="email" name="email" value="{{ old('email') }}" required maxlength="150" autocomplete="username"></div>
        <div><label class="f" for="password">Password</label><input id="password" type="password" name="password" required minlength="8" autocomplete="new-password" placeholder="At least 8 characters"></div>
        <div><label class="f" for="password_confirmation">Password again</label><input id="password_confirmation" type="password" name="password_confirmation" required minlength="8" autocomplete="new-password"></div>
        <button class="btn primary" style="padding:12px">Create my business <x-icon name="arrow" /></button>
    </form>
</div>
</body>
</html>
