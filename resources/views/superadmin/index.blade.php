@include('superadmin._head', ['title' => 'Companies'])
<body class="super">
<div class="super-wrap">
    <header class="super-top">
        <div class="brand" style="padding:0"><div class="brand-mark"><x-icon name="pilot" /></div><div><b>Pilot</b><span>Super admin</span></div></div>
        <div class="row" style="margin-left:auto;gap:8px">
            <span class="small muted">{{ $super['name'] }} · {{ $super['email'] }}</span>
            <button class="btn sm" type="button" onclick="document.getElementById('me').showModal()">Your login</button>
            <form method="post" action="{{ route('super.logout') }}">@csrf<button class="btn sm">Sign out</button></form>
        </div>
    </header>

    <div class="row between" style="margin:26px 0 14px;align-items:end">
        <div><h1 style="margin:0">Companies</h1><p class="muted" style="margin:4px 0 0">Each company has its own office, AI team, chats, leads and settings. Nothing is shared between them.</p></div>
        <button class="btn primary" type="button" onclick="document.getElementById('new').showModal()"><x-icon name="plus" /> New company</button>
    </div>

    @if (session('ok'))<div class="flash ok">{{ session('ok') }}</div>@endif
    @if (session('err'))<div class="flash err">{{ session('err') }}</div>@endif
    @if ($errors->any())<div class="flash err">{{ $errors->first() }}</div>@endif

    <div class="super-grid">
        @foreach ($companies as $slug => $c)
            @php $s = $c['stats']; @endphp
            <article class="card co {{ empty($c['active']) ? 'paused' : '' }}">
                <div class="row" style="gap:12px;align-items:start">
                    <div class="co-mark">{{ mb_strtoupper(mb_substr($c['name'], 0, 1)) }}</div>
                    <div class="grow" style="min-width:0">
                        <h3 class="truncate" style="margin:0">{{ $c['name'] }}</h3>
                        <div class="small muted">Code <b class="mono">{{ $slug }}</b> @if (! empty($c['main'])) · the original company @endif</div>
                    </div>
                    @if (empty($c['active']))<span class="chip amber">Paused</span>@elseif (empty($s['setup']))<span class="chip sky">Waiting for setup</span>@else<span class="chip mint">Active</span>@endif
                </div>
                @if (isset($s['error']))
                    <p class="small" style="color:var(--rose)">Could not read this company: {{ $s['error'] }}</p>
                @else
                    <dl class="co-stats">
                        <div><dt>Open leads</dt><dd class="num">{{ $s['open'] }}</dd></div>
                        <div><dt>Chats</dt><dd class="num">{{ $s['chats'] }}</dd></div>
                        <div><dt>People</dt><dd class="num">{{ $s['users'] }}</dd></div>
                        <div><dt>WhatsApp</dt><dd class="num">{{ $s['numbers'] }}</dd></div>
                    </dl>
                @endif
                <div class="co-link"><input readonly value="{{ $c['link'] }}" onclick="this.select()" aria-label="Sign-in link for {{ $c['name'] }}"><button class="btn sm" type="button" onclick="navigator.clipboard&&navigator.clipboard.writeText('{{ $c['link'] }}');this.textContent='Copied'">Copy link</button></div>
                <div class="row wrap" style="gap:8px">
                    @if (! empty($c['active']))
                        <form method="post" action="{{ route('super.enter', $slug) }}" target="_blank">@csrf<button class="btn sm primary">Open as Director</button></form>
                    @endif
                    <button class="btn sm" type="button" onclick="document.getElementById('edit-{{ $slug }}').showModal()">Manage</button>
                </div>
            </article>

            <dialog id="edit-{{ $slug }}" class="super-dlg">
                <div class="row between"><h2 style="margin:0">{{ $c['name'] }}</h2><button class="btn icon sm" type="button" onclick="this.closest('dialog').close()" aria-label="Close"><x-icon name="x" /></button></div>
                <form method="post" action="{{ route('super.update', $slug) }}" class="stack">@csrf
                    <div><label class="f">Company name</label><input name="name" value="{{ $c['name'] }}" maxlength="120" required></div>
                    <button class="btn sm">Save name</button>
                </form>
                <form method="post" action="{{ route('super.password', $slug) }}" class="stack">@csrf
                    <h4 style="margin:0">Set a new password for someone in this company</h4>
                    <div class="fields"><div><label class="f">Their email</label><input type="email" name="email" required></div><div><label class="f">New password</label><input type="password" name="password" minlength="8" required></div></div>
                    <button class="btn sm">Change password</button>
                </form>
                @if (empty($c['main']))
                    <form method="post" action="{{ route('super.update', $slug) }}" class="stack">@csrf
                        <h4 style="margin:0">{{ empty($c['active']) ? 'Turn it back on' : 'Pause' }}</h4>
                        <p class="small muted" style="margin:0">{{ empty($c['active']) ? 'Its people can sign in again and its AI team starts working.' : 'Nobody can sign in, and its AI team stops replying, until you turn it back on. Nothing is deleted.' }}</p>
                        <input type="hidden" name="active" value="{{ empty($c['active']) ? 1 : 0 }}">
                        <button class="btn sm">{{ empty($c['active']) ? 'Turn on' : 'Pause company' }}</button>
                    </form>
                    <form method="post" action="{{ route('super.archive', $slug) }}" class="stack">@csrf
                        <h4 style="margin:0;color:var(--rose)">Archive</h4>
                        <p class="small muted" style="margin:0">Removes the company from Pilot. Its database is moved to <span class="mono">database/companies/archive</span>, not deleted. Type <b class="mono">{{ $slug }}</b> to confirm.</p>
                        <div class="row" style="gap:8px"><input name="confirm" placeholder="{{ $slug }}" autocomplete="off" required style="max-width:200px"><button class="btn sm danger">Archive company</button></div>
                    </form>
                @endif
            </dialog>
        @endforeach
    </div>

    @if ($archived)
        <p class="small muted" style="margin-top:24px">Archived: @foreach ($archived as $a) {{ $a['name'] }} ({{ $a['archived'] }})@if (! $loop->last), @endif @endforeach</p>
    @endif
</div>

<dialog id="new" class="super-dlg">
    <div class="row between"><h2 style="margin:0">New company</h2><button class="btn icon sm" type="button" onclick="this.closest('dialog').close()" aria-label="Close"><x-icon name="x" /></button></div>
    <form method="post" action="{{ route('super.create') }}" class="stack">@csrf
        <div class="fields">
            <div><label class="f" for="cn">Company name</label><input id="cn" name="name" value="{{ old('name') }}" maxlength="120" required oninput="var s=document.getElementById('cs');if(!s.dataset.touched)s.value=this.value.toLowerCase().replace(/[^a-z0-9]/g,'').slice(0,20)"></div>
            <div><label class="f" for="cs">Company code</label><input id="cs" name="slug" value="{{ old('slug') }}" pattern="[A-Za-z0-9]{2,20}" required oninput="this.dataset.touched=1" spellcheck="false"><div class="hint">Used in the sign-in link: {{ url('/c') }}/<b>code</b></div></div>
        </div>
        <h4 style="margin:6px 0 0">Director login <span class="small muted" style="font-weight:400">(optional)</span></h4>
        <p class="small muted" style="margin:0">Fill this in to make their login now. Leave it empty and the first visit to the company's link asks them to set it up.</p>
        <div class="fields">
            <div><label class="f">Name</label><input name="director_name" value="{{ old('director_name') }}" maxlength="60"></div>
            <div><label class="f">Email</label><input type="email" name="director_email" value="{{ old('director_email') }}"></div>
            <div class="full"><label class="f">Password</label><input type="password" name="director_password" minlength="8"></div>
        </div>
        <label class="opt-row" style="gap:10px;display:flex;align-items:center"><input type="checkbox" name="share_ai" value="1" checked> Use the same AI key as {{ $companies['main']['name'] }}</label>
        <button class="btn primary">Create company</button>
    </form>
</dialog>

<dialog id="me" class="super-dlg">
    <div class="row between"><h2 style="margin:0">Your super admin login</h2><button class="btn icon sm" type="button" onclick="this.closest('dialog').close()" aria-label="Close"><x-icon name="x" /></button></div>
    <form method="post" action="{{ route('super.me') }}" class="stack">@csrf
        <div><label class="f">Email</label><input type="email" name="email" value="{{ $super['email'] }}" required></div>
        <div class="fields"><div><label class="f">New password</label><input type="password" name="password" minlength="8"></div><div><label class="f">Type it again</label><input type="password" name="password_confirmation" minlength="8"></div></div>
        <div><label class="f">Current password</label><input type="password" name="current" required></div>
        <button class="btn primary">Save</button>
    </form>
</dialog>
@if ($errors->any() && old('name') !== null && ! old('confirm'))<script>document.getElementById('new').showModal()</script>@endif
</body>
</html>
