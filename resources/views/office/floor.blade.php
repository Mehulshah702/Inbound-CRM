@extends('layouts.app')
@section('title', 'Office')
@section('subtitle', now()->format('l, d M Y').' · '.\App\Pilot\Settings::get('business_name'))
@section('actions')
    <button class="btn primary task-btn" data-open="dlg-task" title="Assign a task"><x-icon name="plus" /> Task</button>
@endsection

@php
    $money = fn ($n) => '₹'.\App\Pilot\Orders::money(round($n));
    $me = auth()->user();
    $byOffice = $agents->groupBy('department_id');
    $team = $agents->map(fn ($a) => [
        'id' => $a->id, 'name' => $a->name, 'title' => $a->title, 'color' => $a->color, 'type' => $a->type, 'look' => (int) $a->look,
        'dept' => $a->department_id ?? ($a->key === 'reception' ? null : $offices->first()?->id), 'you' => $a->user_id === $me->id, 'reception' => $a->key === 'reception',
        'enabled' => (bool) $a->present, 'live' => (bool) $a->live,
        'status' => $a->status_text ?: 'Ready for work', 'actions' => $a->today_actions, 'queued' => $a->queued,
        'peek' => route('agent.peek', $a), 'avatar' => $a->avatar, 'job' => $a->job(),
    ])->values();
    $office = ['offices' => $offices->map(fn ($o) => ['id' => $o->id, 'name' => $o->name, 'kind' => $o->kind, 'color' => $o->color, 'floor' => $o->floor])->values(),
        'floors' => max(1, min(6, (int) \App\Pilot\Settings::get('office_floors', 3))), 'team' => $team, 'columns' => (int) \App\Pilot\Settings::get('office_columns', 3),
        'zones' => \App\Pilot\Settings::zones(), 'company' => \App\Pilot\Settings::get('business_name'), 'board' => $board, 'notices' => $notices, 'call' => $call, 'me' => $agents->firstWhere('user_id', $me->id)?->id,
        'layout' => json_decode((string) \App\Pilot\Settings::get('office_layout', ''), true) ?: new \stdClass, 'canEdit' => $me->allows('team'), 'tv' => $tv ?? null,
        'urls' => ['layout' => route('office.layout'), 'avatar' => route('team.avatar', ['agent' => '__ID__']), 'talk' => route('office.talk', ['agent' => '__ID__']), 'brief' => route('office.brief', ['agent' => '__ID__']),
            'presence' => route('presence'), 'floors' => route('office.floors'), 'unlock' => route('datacenter.unlock'), 'dataroom' => route('dataroom'), 'inbox' => route('inbox'), 'tasks' => route('tasks'), 'approvals' => route('approvals'), 'leads' => route('leads'), 'orders' => route('orders'), 'knowledge' => route('knowledge'), 'reports' => route('reports'), 'teamReports' => route('director.reports'), 'discuss' => route('office.discuss'), 'transcribe' => route('office.transcribe'), 'chat' => route('inbox.chat', ['conversation' => '__ID__']), 'send' => route('inbox.send', ['conversation' => '__ID__']), 'chatAction' => route('inbox.action', ['conversation' => '__ID__']), 'call' => route('office.call')],
        'dcOpen' => \App\Pilot\DataCenter::open(request()), 'away' => \App\Pilot\Presence::state($me->agent)['away'] ?? false, 'canTask' => $me->can_do('assign_tasks')];
    $bare = request()->boolean('embed');
    $ready = $live['whatsapp'] && $live['catalog'];
@endphp

@push('head')
    <link rel="stylesheet" href="{{ asset('assets/office3d.css') }}?v=21">
    <script type="importmap">{"imports": {"three": "{{ asset('assets/vendor/three.module.min.js') }}"}}</script>
@endpush

@section('content')


<div class="floor" id="floor">
    {{-- Team roster, grouped by room --}}
    <aside class="card roster">
        <div class="roster-h"><button type="button" class="btn icon sm" id="roster-toggle" title="Minimise or expand the team list" aria-label="Minimise or expand the team list" aria-expanded="true"><svg class="i" viewBox="0 0 24 24"><path d="M14.500 6l-6 6 6 6"/></svg></button><h2>Team</h2><span class="small muted"><b id="on-duty">{{ $agents->where('present', true)->count() }}</b> in the office</span></div>
        @foreach ($offices as $o)
            @if (($byOffice[$o->id] ?? collect())->count())
                <div class="room-label"><i style="background:{{ $o->color }}"></i>{{ $o->name }}</div>
                @foreach ($byOffice[$o->id] as $a)
                    <button type="button" class="person" data-person="{{ $a->id }}">
                        <span class="orb sm {{ $a->present ? '' : 'off' }}" style="--c:{{ $a->color }}">{{ mb_substr($a->name, 0, 1) }}</span>
                        <span class="grow"><b class="truncate">{{ $a->name }}@if ($a->user_id === $me->id) <em>You</em>@elseif ($a->type === 'ai') <em>AI</em>@endif</b><span class="small muted truncate">{{ $a->title }}</span></span>
                        <i class="state {{ ! $a->present ? 'off' : ($a->live ? 'busy' : 'idle') }}"></i>
                    </button>
                @endforeach
            @endif
        @endforeach
        @if (($byOffice[''] ?? collect())->count())
            <div class="room-label"><i style="background:#E58BB5"></i>{{ $byOffice['']->contains(fn ($a) => $a->key === 'reception') ? 'Reception' : 'No office yet' }}</div>
            @foreach ($byOffice[''] as $a)
                <button type="button" class="person" data-person="{{ $a->id }}">
                    <span class="orb sm {{ $a->present ? '' : 'off' }}" style="--c:{{ $a->color }}">{{ mb_substr($a->name, 0, 1) }}</span>
                    <span class="grow"><b class="truncate">{{ $a->name }}@if ($a->type === 'ai') <em>AI</em>@endif</b><span class="small muted truncate">{{ $a->title }}</span></span>
                    <i class="state {{ ! $a->present ? 'off' : ($a->live ? 'busy' : 'idle') }}"></i>
                </button>
            @endforeach
        @endif
        <div class="legend-states small muted"><span><i class="state busy"></i>Working now</span><span><i class="state idle"></i>Free</span><span><i class="state off"></i>Off duty or away</span></div>
    </aside>

    {{-- The office itself --}}
    <section class="card stage" id="stage">
        <canvas id="office-canvas" aria-label="3D view of your office. Use the team list to select an employee."></canvas>
        <div id="office-labels" aria-hidden="true"></div>

        <div class="hud hud-top">
            <div class="stat brandstat"><span>{{ now()->format('D, d M') }}</span><b class="truncate">{{ \App\Pilot\Settings::get('business_name') }}</b></div>
            <div class="stat"><span>Leads today</span><b class="num" data-board="leads">{{ $board['leads'] }}</b></div>
            <div class="stat"><span>Sales today</span><b class="num" data-board="sales">{{ $board['sales'] }}</b></div>
            <div class="stat"><span>Revenue today</span><b class="num" data-board="revenue" data-money="1">{{ $money($board['revenue']) }}</b></div>
            <a class="stat {{ $board['waiting'] ? 'warn' : '' }}" href="{{ route('inbox') }}?f=you"><span>Chats waiting</span><b class="num" data-board="waiting">{{ $board['waiting'] }}</b></a>
            <div class="notice-wrap">
                <button type="button" class="stat notice-btn" id="notice-btn" aria-expanded="false" aria-controls="notice-list"><span>Notices</span><b class="num" id="notice-count">{{ count($notices) }}</b></button>
                <div class="notice-list" id="notice-list" hidden></div>
            </div>
            <form class="stat call-live" id="call-live" method="post" action="{{ route('office.call.end') }}" @if (! $call) hidden @endif>@csrf
                <span id="call-kind">{{ $call && $call['type'] === 'visit' ? 'In your office' : 'Meeting in progress' }}</span><b class="truncate" id="call-topic">{{ $call['topic'] ?? '' }}</b>
                <button class="btn sm">End</button>
            </form>
            @if ($bare)<a class="stat exit" href="{{ route('office') }}" target="_top"><span>Full office view</span><b>Exit</b></a>@endif
        </div>

        <div class="hud hud-side"><button type="button" class="btn" id="side-toggle" aria-controls="sidecar"><span class="dot"></span> Live activity</button></div>
        <div class="hud hud-actions">
            <button type="button" class="btn" data-open="dlg-call" data-fill='{"type":"meeting","minutes":10}'><x-icon name="broadcast" /> Call the team</button>
            @if (! $bare)<a class="btn" href="{{ route('office', ['embed' => 1]) }}" title="Only the office, nothing else on the screen"><svg class="i" viewBox="0 0 24 24"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg> Full office view</a>@endif
            @if ($me->allows('team'))<a class="btn" href="{{ route('team') }}" @if ($bare) target="_top" @endif><x-icon name="leads" /> Build team</a>
            <button type="button" class="btn" id="staff-btn" data-plan="{{ route('office.staff') }}" data-hire="{{ route('office.staff.hire') }}" title="Fill empty desks with the AI employees each office needs"><x-icon name="plus" /> Staff the office</button>@endif
        </div>
        <div class="hud hud-tools">
            <button type="button" class="btn icon play-btn" id="play-mode" title="Play mode: the office full screen, like a game (P)" aria-label="Play mode"><svg class="i" viewBox="0 0 24 24"><path d="M6 9h4M8 7v4M15 10h.01M18 8h.01"/><path d="M7 4h10a5 5 0 0 1 5 5v4a4 4 0 0 1-7 2.6L14 15h-4l-1 .6A4 4 0 0 1 2 13V9a5 5 0 0 1 5-5z"/></svg></button>
            <button type="button" class="btn icon walk-btn" id="walk-mode" aria-pressed="false" title="Walk through the office yourself (W A S D or arrow keys)" aria-label="Walk through the office"><svg class="i" viewBox="0 0 24 24"><circle cx="13" cy="4" r="2"/><path d="M10 21l2-6 3 3v3M8 12l3-4 4 2 2 3M11 8l-1 5"/></svg></button>
            <button type="button" class="btn icon" id="cam-in" title="Zoom in" aria-label="Zoom in"><x-icon name="plus" /></button>
            <button type="button" class="btn icon" id="cam-out" title="Zoom out" aria-label="Zoom out"><svg class="i" viewBox="0 0 24 24"><path d="M5 12h14"/></svg></button>
            <button type="button" class="btn icon" id="cam-reset" title="Whole office" aria-label="Show the whole office"><x-icon name="cube" /></button>
            <button type="button" class="btn icon" id="sound-toggle" aria-pressed="false" title="Turn on soft office sound" aria-label="Office sound on or off"><x-icon name="broadcast" /></button>
            <button type="button" class="btn icon" id="lite-mode" title="Smooth mode for slow devices" aria-label="Smooth mode for slow devices"><x-icon name="bolt" /></button>
            <button type="button" class="btn icon" id="day-mode" title="Light: Auto. Click to change." aria-label="Change the light: auto, day, evening, night"><x-icon name="sun" /></button>
            <button type="button" class="btn icon" id="cam-top" title="Floor plan from above" aria-label="Floor plan from above"><x-icon name="office" /></button>
            @if ($me->allows('team'))<button type="button" class="btn icon" id="layout-edit" title="Rearrange the office: drag rooms, areas and desks" aria-label="Rearrange the office"><svg class="i" viewBox="0 0 24 24"><path d="M12 3v18M3 12h18M12 3l-3 3M12 3l3 3M12 21l-3-3M12 21l3-3M3 12l3-3M3 12l3 3M21 12l-3-3M21 12l-3 3"/></svg></button>@endif
            <button type="button" class="btn icon" id="stage-full" title="Office in full screen" aria-label="Office in full screen"><svg class="i" viewBox="0 0 24 24"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg></button>
        </div>
        <div class="hud layout-bar" id="layout-bar" hidden>
            <b>Rearrange</b><span id="layout-info" class="small muted">Drag a room, an area or a desk.</span>
            <button type="button" class="btn sm" id="layout-reset">Automatic layout</button><button type="button" class="btn sm" id="layout-cancel">Cancel</button><button type="button" class="btn sm primary" id="layout-save">Save layout</button>
        </div>
        <div class="hud hud-hint small muted">Drag to look around · Right-drag to move · Scroll to zoom · Click an employee</div>
        @if ($offices->isEmpty())
            <div class="stage-fallback"><b>Your office floor is empty.</b><span>Add your first office, then your employees, and they will appear here at their desks.</span>@if ($me->allows('team'))<a class="btn primary" style="margin-top:12px;justify-self:center" href="{{ route('team') }}">Build your office</a>@endif</div>
        @endif
        <div class="stage-fallback" id="stage-fallback" hidden><b>The 3D office could not start in this browser.</b><span>Your team is still working. Use the team list, or open <a href="{{ route('overview') }}">Overview</a>.</span></div>
    </section>

    {{-- Right: selected employee, or the live activity feed --}}
    <aside class="card sidecar closed" id="sidecar">
        <div id="peek" hidden>
            <div class="row">
                <span class="orb" id="peek-orb"></span>
                <div class="grow"><h2 id="peek-name" class="truncate"></h2><div class="small muted truncate" id="peek-title"></div></div>
                <button type="button" class="btn icon sm" id="peek-close" title="Close" aria-label="Close"><svg class="i" viewBox="0 0 24 24"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
            </div>
            <div class="now"><div class="tiny muted" id="peek-now-label">Working on</div><p id="peek-status"></p><div class="tiny muted" id="peek-active"></div></div>
            <div class="mini">
                <div><b class="num" id="peek-actions">0</b><span>actions today</span></div>
                <div><b class="num" id="peek-messages">0</b><span>messages this week</span></div>
                <div><b class="num" id="peek-queue">0</b><span id="peek-queue-label">tasks waiting</span></div>
            </div>
            <div class="row" style="gap:8px">
                <button type="button" class="btn primary grow" id="peek-assign" title="Assign a task"><x-icon name="plus" /> Task</button>
                <a class="btn" id="peek-open" href="#">Profile</a>
                <button type="button" class="btn icon" id="peek-call" title="Call to my office" aria-label="Call this employee to my office"><x-icon name="broadcast" /></button>
                @if ($me->allows('team'))<button type="button" class="btn icon" id="peek-avatar" title="Change face, hair and clothes" aria-label="Change look"><x-icon name="user" /></button>@endif
            @if ($me->allows('team'))<a class="btn icon" id="peek-edit" data-base="{{ route('team') }}" href="{{ route('team') }}" title="Change name, title, look or office" aria-label="Edit this employee"><x-icon name="edit" /></a>@endif
            </div>
            <div class="tiny muted" style="margin-top:6px" id="peek-tasks-label">Tasks in hand</div>
            <div id="peek-tasks" class="list"></div>
            <div class="tiny muted">Latest results</div>
            <div id="peek-results" class="list"></div>
            <div class="tiny muted">Recent work</div>
            <div id="peek-recent" class="list"></div>
        </div>
        <div id="feed-wrap">
            <div class="card-h"><h2>Live activity</h2><button type="button" class="btn icon sm right" id="side-close" title="Hide" aria-label="Hide live activity"><svg class="i" viewBox="0 0 24 24"><path d="M6 6l12 12M18 6L6 18"/></svg></button></div>
            <div class="feed" id="feed">@include('office._feed', ['feed' => $feed])</div>
        </div>
    </aside>
</div>

@include('office._taskdialog', ['agents' => $agents])

@if ($me->allows('team'))
<dialog id="dlg-staff" class="staff-dlg">
    <div class="dh"><h2>Staff the office</h2><button type="button" class="btn icon right" data-close aria-label="Close"><x-icon name="x" /></button></div>
    <div class="db">
        <p class="small muted" style="margin:0 0 10px">Pilot looks at each office's name and adds the AI employees it needs. Employees without an automatic job only work on tasks you give them.</p>
        <div id="staff-list" class="staff-list"><p class="small muted">Looking at your offices…</p></div>
    </div>
    <div class="df"><span class="grow"></span><button type="button" class="btn" data-close>Cancel</button><button type="button" class="btn primary" id="staff-go" disabled>Add to the office</button></div>
</dialog>
<script>
(function () {
  const btn = document.getElementById('staff-btn'), dlg = document.getElementById('dlg-staff'); if (!btn || !dlg) return;
  const list = document.getElementById('staff-list'), go = document.getElementById('staff-go');
  const esc = (t) => String(t ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  dlg.addEventListener('click', (e) => { if (e.target.closest('[data-close]')) dlg.close(); });
  btn.addEventListener('click', async () => {
    dlg.showModal(); list.innerHTML = '<p class="small muted">Looking at your offices…</p>'; go.disabled = true;
    const j = await (await pilot.get(btn.dataset.plan)).json().catch(() => ({ plan: [] }));
    if (!j.plan || !j.plan.length) { list.innerHTML = '<p><b>Every office is staffed.</b></p><p class="small muted">Add a new office under Build team and Pilot will suggest who it needs.</p>'; return; }
    const by = {}; j.plan.forEach((p) => { (by[p.office] = by[p.office] || []).push(p); });
    list.innerHTML = Object.entries(by).map(([o, ps]) => `<div class="staff-office"><b>${esc(o)}</b>${ps.map((p) => `<label class="staff-row"><input type="checkbox" value="${esc(p.key)}" checked><span class="orb sm" style="--c:#7BE0A4">${esc(p.name[0])}</span><span class="grow"><b>${esc(p.name)}</b> · ${esc(p.title)}${p.job ? ' <em>automatic job</em>' : ''}<small>${esc(p.persona)}</small></span></label>`).join('')}</div>`).join('');
    go.disabled = false;
  });
  go.addEventListener('click', async () => {
    const keys = [...list.querySelectorAll('input:checked')].map((i) => i.value); if (!keys.length) return dlg.close();
    go.disabled = true;
    const r = await pilot.post(btn.dataset.hire, { keys }); const j = await r.json().catch(() => ({}));
    if (!r.ok) { pilot.toast(j.message || 'Could not add them.', true); go.disabled = false; return; }
    pilot.toast((j.joined || []).length + ' AI employees joined. Walking to their desks…'); setTimeout(() => location.reload(), 900);
  });
})();
</script>
@endif

<dialog id="dlg-avatar" class="av-dlg">
    <div class="dh"><h2>Change look: <span id="av-name"></span></h2><button type="button" class="btn icon right" data-close aria-label="Close"><x-icon name="x" /></button></div>
    <div class="db av-body">
        <div class="av-prev"><canvas id="av-canvas" width="240" height="300"></canvas><div class="tiny muted">Drag to turn around</div></div>
        <div class="av-fields"></div>
    </div>
    <div class="df"><span class="tiny" id="av-msg"></span><button type="button" class="btn" id="av-reset">Back to default</button><button type="button" class="btn primary" id="av-save">Save look</button></div>
</dialog>

<dialog id="dlg-call">
    <form method="post" action="{{ route('office.call') }}">
        @csrf
        <div class="dh"><h2>Call the team</h2><button type="button" class="btn icon right" data-close aria-label="Close"><x-icon name="x" /></button></div>
        <div class="db fields">
            <div class="full"><label class="f">Where?</label>
                <div class="choice">
                    <label><input type="radio" name="type" value="meeting" checked><span><b>Meeting room</b><small>Everyone you pick walks to the meeting room and joins the video meeting.</small></span></label>
                    <label><input type="radio" name="type" value="visit"><span><b>My office</b><small>They come to the Director's office and take the visitor chairs.</small></span></label>
                </div>
            </div>
            <div class="full"><label class="f">Who?</label>
                <div class="seg" id="call-who"><button type="button" class="on" data-who="all">Everyone on duty</button><button type="button" data-who="some">Choose people</button></div>
                <div class="call-people" id="call-people" hidden>
                    @foreach ($agents->where('present', true)->where('user_id', '!=', $me->id) as $a)
                        <label class="switch"><input type="checkbox" value="{{ $a->id }}" data-call-id><i></i> {{ $a->name }} <span class="muted small">· {{ $a->title }}</span></label>
                    @endforeach
                </div>
            </div>
            <div><label class="f" for="call-topic-in">About (optional)</label><input id="call-topic-in" type="text" name="topic" maxlength="120" placeholder="e.g. Plan for the weekend offer"></div>
            <div><label class="f" for="call-min">For how long</label><select id="call-min" name="minutes"><option value="5">5 minutes</option><option value="10" selected>10 minutes</option><option value="15">15 minutes</option><option value="30">30 minutes</option><option value="60">1 hour</option></select></div>
            <div class="full"><label class="f" for="call-task">Give them a task while they are there (optional)</label><input id="call-task" type="text" name="task" maxlength="200" placeholder="e.g. Collect 10 agri retail stores in Vadodara with phone numbers"><div class="hint">Each AI employee you called works on it straight away. Results go to the Data room.</div></div>
            <div class="full hint">Customer chats are still answered while the team is away from their desks. When a meeting ends, the office manager writes the notes into Tasks.</div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Call them</button></div>
    </form>
</dialog>
@endsection

@push('scripts')
<script>
(function () {
  // Notices: a small list that opens from the "Notices" tile and stays in step with the office notice board.
  const btn = document.getElementById('notice-btn'), list = document.getElementById('notice-list'), count = document.getElementById('notice-count');
  const draw = (items) => {
    count.textContent = items.length; btn.classList.toggle('warn', items.length > 0);
    list.textContent = '';
    if (!items.length) { const d = document.createElement('div'); d.className = 'n ok'; d.textContent = 'All clear. Nothing needs attention.'; list.appendChild(d); }
    items.forEach((n) => { const a = document.createElement(n.url ? 'a' : 'div'); a.className = 'n ' + n.tone; a.textContent = n.text; if (n.url) a.href = n.url; list.appendChild(a); });
  };
  draw({!! json_encode($notices, JSON_HEX_TAG | JSON_HEX_AMP) !!});
  btn.addEventListener('click', (e) => { e.stopPropagation(); list.hidden = !list.hidden; btn.setAttribute('aria-expanded', String(!list.hidden)); });
  document.addEventListener('click', (e) => { if (!list.hidden && !list.contains(e.target)) { list.hidden = true; btn.setAttribute('aria-expanded', 'false'); } });
  document.addEventListener('pilot:notices', (e) => draw(e.detail || []));
  // "Call the team" dialog: everyone, or chosen people.
  const dlg = document.getElementById('dlg-call'), who = document.getElementById('call-who'), ppl = document.getElementById('call-people');
  const setWho = (mode) => {
    who.querySelectorAll('button').forEach((b) => b.classList.toggle('on', b.dataset.who === mode));
    ppl.hidden = mode !== 'some';
    ppl.querySelectorAll('[data-call-id]').forEach((c) => { c.name = mode === 'some' ? 'ids[]' : ''; });
  };
  who.addEventListener('click', (e) => { const b = e.target.closest('button[data-who]'); if (b) setWho(b.dataset.who); });
  document.addEventListener('click', (e) => { if (e.target.closest('[data-open="dlg-call"]')) { setWho('all'); ppl.querySelectorAll('[data-call-id]').forEach((c) => { c.checked = false; }); } });
  window.pilotCallOne = (id) => { // from the employee panel: call just this person to my office
    dlg.querySelector('form').reset();
    dlg.querySelectorAll('input[name=type]').forEach((r) => { r.checked = r.value === 'visit'; });
    setWho('some');
    ppl.querySelectorAll('[data-call-id]').forEach((c) => { c.checked = Number(c.value) === id; });
    dlg.showModal();
  };
  // Team list: minimise to a slim rail of faces. Remembered on this browser.
  const floor = document.getElementById('floor'), rt = document.getElementById('roster-toggle');
  const setMini = (mini) => { floor.classList.toggle('roster-mini', mini); rt.setAttribute('aria-expanded', String(!mini)); try { localStorage.setItem('pilot-roster', mini ? 'mini' : 'full'); } catch (e) { /* this page only */ } window.dispatchEvent(new Event('resize')); };
  let saved = null; try { saved = localStorage.getItem('pilot-roster'); } catch (e) { saved = null; }
  if (saved === 'mini') setMini(true);
  rt.addEventListener('click', () => setMini(!floor.classList.contains('roster-mini')));
})();
</script>
<script>window.PILOT_OFFICE = {!! json_encode($office, JSON_HEX_TAG | JSON_HEX_AMP) !!};</script>
@if ($offices->isNotEmpty())<script type="module" src="{{ asset('assets/office3d.js') }}?v=24"></script>@endif
@endpush
