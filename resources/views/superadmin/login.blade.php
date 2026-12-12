@include('superadmin._head', ['title' => 'Super admin'])
<body>
<div class="login">
    @if ($setup)
        <form class="card stack" method="post" action="{{ route('super.setup') }}" style="max-width:460px">
            @csrf
            <div class="brand" style="padding:0 0 6px"><div class="brand-mark"><x-icon name="pilot" /></div><div><b>Pilot</b><span>Super admin</span></div></div>
            <div>
                <h1>Create the super admin</h1>
                <p class="muted" style="margin-top:4px">The super admin creates and manages companies. To prove it's you, first sign in with a Director login of your current company.</p>
            </div>
            @if ($errors->any())<div class="chip rose" style="white-space:normal;padding:8px 12px">{{ $errors->first() }}</div>@endif
            <div><label class="f" for="de">Director email</label><input id="de" type="email" name="director_email" value="{{ old('director_email') }}" required autofocus></div>
            <div><label class="f" for="dp">Director password</label><input id="dp" type="password" name="director_password" required></div>
            <hr style="border:0;border-top:1px solid var(--line);margin:4px 0">
            <div><label class="f" for="n">Your name</label><input id="n" name="name" value="{{ old('name') }}" required></div>
            <div><label class="f" for="e">Super admin email</label><input id="e" type="email" name="email" value="{{ old('email') }}" required></div>
            <div><label class="f" for="p">Super admin password</label><input id="p" type="password" name="password" minlength="8" required></div>
            <div><label class="f" for="p2">Type it again</label><input id="p2" type="password" name="password_confirmation" minlength="8" required></div>
            <button class="btn primary" style="padding:12px">Create super admin <x-icon name="arrow" /></button>
            <a class="small muted" href="{{ url('/login') }}">Back to company sign in</a>
        </form>
    @else
        <form class="card stack" method="post" action="{{ route('super.login') }}">
            @csrf
            <div class="brand" style="padding:0 0 6px"><div class="brand-mark"><x-icon name="pilot" /></div><div><b>Pilot</b><span>Super admin</span></div></div>
            <div><h1>Super admin</h1><p class="muted" style="margin-top:4px">Create and manage your companies.</p></div>
            @if ($errors->any())<div class="chip rose" style="white-space:normal;padding:8px 12px">{{ $errors->first() }}</div>@endif
            <div><label class="f" for="e">Email</label><input id="e" type="email" name="email" value="{{ old('email') }}" required autofocus></div>
            <div><label class="f" for="p">Password</label><input id="p" type="password" name="password" required></div>
            <button class="btn primary" style="padding:12px">Sign in <x-icon name="arrow" /></button>
            <a class="small muted" href="{{ url('/login') }}">Back to company sign in</a>
        </form>
    @endif
</div>
</body>
</html>
