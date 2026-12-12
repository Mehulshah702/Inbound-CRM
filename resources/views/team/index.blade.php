@extends('layouts.app')
@section('title', 'Team')
@section('subtitle', 'Build your company: offices, AI employees, people with logins, and roles')
@section('actions')
    <button class="btn" data-open="dlg-office" data-title="Add an office" data-fill='{"kind":"team","color":"#54C8FF"}'><x-icon name="cube" /> Add office</button>
    @if ($offices->isNotEmpty())
    <button class="btn primary" data-open="dlg-emp" data-title="Add an employee" data-fill='{"type":"ai","color":"#54C8FF","enabled":1,"look":0}' data-new="1"><x-icon name="plus" /> Add employee</button>
    @endif
@endsection

@php
    $kinds = ['director' => "Director's office", 'cabin' => 'Manager cabin (one desk)', 'team' => 'Team room (many desks)'];
    $swatches = ['#54C8FF', '#7BE0A4', '#FFD27A', '#F2B36B', '#F27B6B', '#E58BB5', '#B79CF5', '#6BC5F2', '#E8E3D3'];
@endphp

@section('content')
<div class="stack" style="gap:18px">
    @if ($offices->isEmpty())
        <div class="card" style="--c:#54C8FF">
            <h2>Build your company</h2>
            <p class="muted" style="margin:6px 0 14px">Your business starts empty. Build it in this order: <b>1.</b> add an office (a room on the 3D floor) · <b>2.</b> add roles for people who will log in · <b>3.</b> add employees (AI or people) · then add your products under Catalogue and connect WhatsApp.</p>
            <button class="btn primary" data-open="dlg-office" data-title="Add your first office" data-fill='{"kind":"director","color":"#FFD27A"}'><x-icon name="cube" /> Add your first office</button>
        </div>
    @endif
    {{-- Offices --}}
    <section>
        <div class="row between" style="margin:0 2px 10px"><h2>Offices</h2><span class="small muted">Each office is a room on the 3D floor. Rooms grow with the number of desks.</span></div>
        <div class="grid g4">
            @forelse ($offices as $o)
                <div class="card office-card" style="--c:{{ $o->color }}">
                    <div class="row"><span class="swatch"></span><div class="grow"><h3 class="truncate">{{ $o->name }}</h3><div class="small muted">{{ $kinds[$o->kind] ?? 'Team room' }}</div></div></div>
                    <div class="row between" style="margin-top:14px">
                        <span class="small"><b class="num">{{ $o->agents_count }}</b> <span class="muted">{{ $o->agents_count === 1 ? 'person' : 'people' }}</span></span>
                        <span class="row" style="gap:6px">
                            <button class="btn icon sm" title="Edit office" aria-label="Edit {{ $o->name }}" data-open="dlg-office" data-title="Edit office" data-fill='{{ json_encode(['id' => $o->id, 'name' => $o->name, 'kind' => $o->kind, 'color' => $o->color, 'sort' => $o->sort, 'floor' => $o->floor]) }}'><x-icon name="edit" /></button>
                            <form method="post" action="{{ route('team.office.delete', $o) }}" data-confirm="Remove the office “{{ $o->name }}”?">@csrf @method('delete')<button class="btn icon sm danger" title="Remove office" aria-label="Remove {{ $o->name }}"><x-icon name="trash" /></button></form>
                        </span>
                    </div>
                </div>
            @empty
                <div class="card empty" style="grid-column:1/-1"><b>No offices yet</b>Add an office to place employees on the floor.</div>
            @endforelse
        </div>
    </section>

    {{-- Employees --}}
    <section class="card pad0">
        <div class="row between" style="padding:16px 18px 6px"><h2>Employees</h2><span class="small muted">{{ $employees->where('type', 'ai')->count() }} AI · {{ $employees->where('type', 'human')->count() }} people</span></div>
        <div style="overflow-x:auto">
            <table class="table">
                <thead><tr><th>Employee</th><th>Type</th><th>Office</th><th>Role or skill</th><th>Status</th><th></th></tr></thead>
                <tbody>
                @foreach ($employees as $e)
                    @php
                        $fill = ['id' => $e->id, 'type' => $e->type, 'name' => $e->name, 'title' => $e->title, 'department_id' => $e->department_id, 'color' => $e->color, 'look' => $e->look, 'persona' => $e->persona, 'enabled' => $e->enabled ? 1 : 0, 'job' => $e->job() ?? '', 'email' => $e->user?->email, 'role_id' => $e->user?->role_id, 'reports_to_id' => $e->reports_to_id];
                    @endphp
                    <tr>
                        <td><div class="row"><span class="orb sm {{ $e->enabled ? '' : 'off' }}" style="--c:{{ $e->color }}">{{ mb_substr($e->name, 0, 1) }}</span><div><b>{{ $e->name }}</b>@if ($e->user?->is_director) <span class="chip amber">You</span>@endif<div class="small muted">{{ $e->title }}</div></div></div></td>
                        <td><span class="chip {{ $e->type === 'ai' ? 'mint' : '' }}">{{ $e->type === 'ai' ? 'AI' : 'Person' }}</span></td>
                        <td>{{ $e->department?->name ?? '–' }}</td>
                        <td class="small">{{ $e->type === 'human' ? ($e->user?->is_director ? 'Director (full access)' : ($e->user?->role?->name ?? 'No role')) : ($e->isCore() ? 'Job: '.$jobs[$e->key] : 'Works on tasks you assign') }}</td>
                        <td>{!! $e->enabled ? '<span class="chip mint">On duty</span>' : '<span class="chip">Off</span>' !!}</td>
                        <td class="r"><span class="row" style="gap:6px;justify-content:flex-end">
                            <button class="btn icon sm" title="Edit" aria-label="Edit {{ $e->name }}" data-open="dlg-emp" data-title="Edit {{ $e->name }}" data-fill='{{ json_encode($fill) }}' data-director="{{ $e->user?->is_director ? 1 : 0 }}"><x-icon name="edit" /></button>
                            @unless ($e->user?->is_director)
                                <form method="post" action="{{ route('team.employee.delete', $e) }}" data-confirm="Remove {{ $e->name }} from the team?">@csrf @method('delete')<button class="btn icon sm danger" title="Remove" aria-label="Remove {{ $e->name }}"><x-icon name="trash" /></button></form>
                            @endunless
                        </span></td>
                    </tr>
                @endforeach
                @if ($employees->where('type', 'ai')->isEmpty() && $employees->count() <= 1)
                    <tr><td colspan="6" class="small muted" style="padding:16px 18px">No AI employees yet{{ $offices->isEmpty() ? ' — add an office first' : '' }}. Give an AI employee the job “Answers new leads” so WhatsApp chats get replies.</td></tr>
                @endif
                </tbody>
            </table>
        </div>
    </section>

    {{-- Roles --}}
    <section>
        <div class="row between" style="margin:0 2px 10px"><h2>Roles</h2><button class="btn sm" data-open="dlg-role" data-title="Add a role" data-perms="[]" data-abilities='["assign_tasks","see_numbers"]' data-fill='{"data_scope":"own"}'><x-icon name="plus" /> Add role</button></div>
        <div class="grid g4">
            @foreach ($roles as $r)
                <div class="card">
                    <div class="row between"><h3>{{ $r->name }}</h3><span class="small muted">{{ $r->users_count }} {{ $r->users_count === 1 ? 'person' : 'people' }}</span></div>
                    <div class="row wrap" style="gap:5px;margin:12px 0">
                        @if ($r->is_system)<span class="chip mint">Full access</span>
                        @else @forelse ($r->permissions ?? [] as $p)<span class="chip">{{ ['office' => 'Office', 'inbox' => 'Inbox', 'sales' => 'Sales', 'growth' => 'Growth', 'catalog' => 'Catalogue', 'tasks' => 'Tasks', 'whatsapp' => 'WhatsApp', 'team' => 'Team', 'settings' => 'Settings'][$p] ?? $p }}</span>@empty<span class="small muted">No areas yet</span>@endforelse @endif
                    </div>
                    @unless ($r->is_system)
                        @if ($r->description)<p class="small muted" style="margin:-4px 0 8px">{{ $r->description }}</p>@endif
                        <p class="small" style="margin:0 0 10px">{{ $r->abilities === null ? 'Can do everything in these areas' : (count($r->abilities) ? count($r->abilities).' of '.count($abilities).' abilities' : 'View only') }} · {{ $r->data_scope === 'own' ? 'own chats and leads' : 'all chats and leads' }}</p>
                    @endunless
                    @unless ($r->is_system)
                        <div class="row" style="gap:6px">
                            <button class="btn sm" data-open="dlg-role" data-title="Edit role" data-fill='{{ json_encode(['id' => $r->id, 'name' => $r->name, 'description' => $r->description, 'data_scope' => $r->data_scope ?: 'all']) }}' data-perms='{{ json_encode($r->permissions ?? []) }}' data-abilities='{{ json_encode($r->abilities ?? array_keys($abilities)) }}'>Edit</button>
                            <form method="post" action="{{ route('team.role.delete', $r) }}" data-confirm="Remove the role “{{ $r->name }}”?">@csrf @method('delete')<button class="btn sm danger">Remove</button></form>
                        </div>
                    @endunless
                </div>
            @endforeach
        </div>
    </section>
</div>

<dialog id="dlg-office">
    <form method="post" action="{{ route('team.office') }}">
        @csrf <input type="hidden" name="id">
        <div class="dh"><h2 data-title="Add an office"></h2><button type="button" class="btn icon right" data-close aria-label="Close"><x-icon name="x" /></button></div>
        <div class="db fields">
            <div class="full"><label class="f" for="of-name">Office name</label><input id="of-name" type="text" name="name" required maxlength="60" placeholder="e.g. Dealer Sales, Accounts, Dispatch"></div>
            <div><label class="f" for="of-kind">Type of room</label><select id="of-kind" name="kind">@foreach ($kinds as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div>
            @php $floorCount = max(1, (int) \App\Pilot\Settings::get('office_floors', 3)); @endphp
            <div><label class="f" for="of-floor">Floor of the building</label><select id="of-floor" name="floor"><option value="">Automatic</option>@for ($f = 0; $f < $floorCount; $f++)<option value="{{ $f }}">{{ $f === 0 ? 'Ground floor' : 'Floor '.$f }}</option>@endfor</select></div>
            <div><label class="f" for="of-sort">Position on the floor</label><input id="of-sort" type="number" name="sort" min="0" max="999" placeholder="Lower numbers come first"></div>
            <div class="full"><label class="f">Colour</label><div class="swatches">@foreach ($swatches as $c)<label><input type="radio" name="color" value="{{ $c }}"><i style="--c:{{ $c }}"></i><span class="sr">{{ $c }}</span></label>@endforeach</div></div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Save office</button></div>
    </form>
</dialog>

<dialog id="dlg-emp">
    <form method="post" action="{{ route('team.employee') }}">
        @csrf <input type="hidden" name="id">
        <div class="dh"><h2 data-title="Add an employee"></h2><button type="button" class="btn icon right" data-close aria-label="Close"><x-icon name="x" /></button></div>
        <div class="db fields">
            <div class="full" id="emp-type"><label class="f">What kind of employee?</label>
                <div class="choice">
                    <label><input type="radio" name="type" value="ai"><span><b>AI employee</b><small>Works on its own, all day: takes an automatic job and the tasks you assign.</small></span></label>
                    <label><input type="radio" name="type" value="human"><span><b>Person</b><small>A real team member with a login. Handles chats handed over by the AI.</small></span></label>
                </div>
            </div>
            <div><label class="f" for="em-name">Name</label><input id="em-name" type="text" name="name" required maxlength="60"></div>
            <div><label class="f" for="em-title">Job title</label><input id="em-title" type="text" name="title" required maxlength="80" placeholder="e.g. Dealer Sales Manager"></div>
            <div><label class="f" for="em-office">Office</label><select id="em-office" name="department_id" required>@foreach ($offices as $o)<option value="{{ $o->id }}">{{ $o->name }}</option>@endforeach</select></div>
            <div><label class="f" for="em-look">Character look</label><select id="em-look" name="look">@foreach (['Short hair', 'Hair bun', 'Glasses', 'Long hair', 'Short hair, style 2', 'Hair bun, style 2', 'Glasses, style 2'] as $i => $l)<option value="{{ $i }}">{{ $l }}</option>@endforeach</select></div>
            <div class="full"><label class="f">Shirt colour</label><div class="swatches">@foreach ($swatches as $c)<label><input type="radio" name="color" value="{{ $c }}"><i style="--c:{{ $c }}"></i><span class="sr">{{ $c }}</span></label>@endforeach</div></div>
            <div class="only-human"><label class="f" for="em-email">Login email</label><input id="em-email" type="email" name="email" maxlength="150" autocomplete="off"></div>
            <div class="only-human"><label class="f" for="em-pass">Password</label><input id="em-pass" type="password" name="password" minlength="8" autocomplete="new-password" placeholder="At least 8 characters"><div class="hint" id="em-pass-hint">Leave empty to keep the current password.</div></div>
            <div class="full"><label class="f" for="em-reports">Reports to</label><select id="em-reports" name="reports_to_id"><option value="">The Director</option>@foreach ($employees->where('type', 'human') as $p)@unless ($p->user?->is_director)<option value="{{ $p->id }}">{{ $p->name }}{{ $p->title ? ' – '.$p->title : '' }}</option>@endunless @endforeach</select><div class="hint">When they finish a task, their report goes to this person (the Director sees every report).</div></div>
            <div class="full only-human" id="em-role-wrap"><label class="f" for="em-role">Role (what they may open)</label><select id="em-role" name="role_id">@foreach ($roles->where('is_system', false) as $r)<option value="{{ $r->id }}">{{ $r->name }}</option>@endforeach</select></div>
            <div class="full only-ai"><label class="f" for="em-job">Automatic job</label><select id="em-job" name="job"><option value="">None — only does the tasks I assign</option>@foreach ($jobs as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select><div class="hint">Each job can be held by one AI employee. With no one on “Answers new leads”, WhatsApp chats wait for a person.</div></div>
            <div class="full"><label class="f" for="em-persona">What they do (job description)</label><textarea id="em-persona" name="persona" maxlength="2000" placeholder="For an AI employee this guides how it works on tasks."></textarea></div>
            <div class="full" id="em-enabled"><label class="switch"><input type="checkbox" name="enabled" value="1" checked><i></i> On duty</label></div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Save employee</button></div>
    </form>
</dialog>

<dialog id="dlg-role">
    <form method="post" action="{{ route('team.role') }}">
        @csrf <input type="hidden" name="id">
        <div class="dh"><h2 data-title="Add a role"></h2><button type="button" class="btn icon right" data-close aria-label="Close"><x-icon name="x" /></button></div>
        <div class="db stack">
            <div><label class="f" for="ro-name">Role name</label><input id="ro-name" type="text" name="name" required maxlength="60" placeholder="e.g. Telecaller, Accountant, Dispatch"></div>
            <div><label class="f" for="ro-desc">What this role does <span class="muted">(optional)</span></label><input id="ro-desc" type="text" name="description" maxlength="300" placeholder="e.g. Calls new leads and books orders"></div>
            <div class="role-cols">
                <div><label class="f">Areas they may open</label>
                    <div class="stack gap-s">@foreach ($areas as $k => $v)<label class="switch"><input type="checkbox" value="{{ $k }}" data-perm><i></i> {{ $v }}</label>@endforeach</div>
                </div>
                <div><label class="f">What they may do</label>
                    <div class="stack gap-s">@foreach ($abilities as $k => $v)<label class="switch"><input type="checkbox" value="{{ $k }}" data-ability><i></i> {{ $v }}</label>@endforeach</div>
                </div>
            </div>
            <div><label class="f">Chats and leads they see</label>
                <div class="seg"><label><input type="radio" name="data_scope" value="own"><span>Only their own and unassigned</span></label><label><input type="radio" name="data_scope" value="all"><span>All of them</span></label></div></div>
            <input type="hidden" name="abilities_sent" value="1" data-default="1">
            <div class="hint">Everyone can always change their own appearance settings and password. Every person reports to the Director, or to the person chosen on their employee card.</div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Save role</button></div>
    </form>
</dialog>
@endsection

@push('scripts')
<script>
(function () {
  const emp = document.getElementById('dlg-emp'), role = document.getElementById('dlg-role');
  const kind = () => (emp.querySelector('input[name=type]:checked') || {}).value || 'ai';
  const sync = () => {
    const human = kind() === 'human';
    emp.querySelectorAll('.only-human').forEach((el) => { el.hidden = !human; });
    emp.querySelectorAll('.only-ai').forEach((el) => { el.hidden = human; });
    emp.querySelector('#em-email').required = human;
  };
  emp.querySelectorAll('input[name=type]').forEach((r) => r.addEventListener('change', sync));
  // Runs after the shared dialog helper has filled the form.
  document.addEventListener('click', (e) => {
    const opener = e.target.closest('[data-open]');
    if (!opener) return;
    if (opener.dataset.open === 'dlg-emp') {
      const isNew = opener.dataset.new === '1', director = opener.dataset.director === '1';
      const fill = JSON.parse(opener.dataset.fill || '{}');
      emp.querySelectorAll('input[name=type]').forEach((r) => { r.checked = r.value === (fill.type || 'ai'); });
      emp.querySelectorAll('input[name=color]').forEach((r) => { r.checked = r.value.toLowerCase() === String(fill.color || '').toLowerCase(); });
      emp.querySelector('#emp-type').hidden = !isNew;             // the kind is chosen once
      emp.querySelector('#em-pass').required = isNew && kind() === 'human';
      emp.querySelector('#em-pass-hint').hidden = isNew;
      sync();
      emp.querySelector('#em-role-wrap').hidden = kind() !== 'human' || director;
      emp.querySelector('#em-enabled').hidden = director;
    }
    if (opener.dataset.open === 'dlg-office') {
      const fill = JSON.parse(opener.dataset.fill || '{}');
      document.querySelectorAll('#dlg-office input[name=color]').forEach((r) => { r.checked = r.value.toLowerCase() === String(fill.color || '').toLowerCase(); });
    }
    if (opener.dataset.open === 'dlg-role') {
      const perms = JSON.parse(opener.dataset.perms || '[]');
      role.querySelectorAll('[data-perm]').forEach((c) => { c.checked = perms.includes(c.value); c.name = 'permissions[]'; });
      const abil = JSON.parse(opener.dataset.abilities || '[]');
      role.querySelectorAll('[data-ability]').forEach((c) => { c.checked = abil.includes(c.value); c.name = 'abilities[]'; });
    }
  });
  // Opened from the office ("edit this employee"): go straight to their form.
  const want = new URLSearchParams(location.search).get('edit');
  if (want) {
    const btn = [...document.querySelectorAll('[data-open="dlg-emp"][data-fill]')].find((b) => String(JSON.parse(b.dataset.fill).id) === want);
    if (btn) setTimeout(() => btn.click(), 60);
  }
  emp.querySelector('form').addEventListener('change', () => { emp.querySelector('#em-pass').required = !emp.querySelector('input[name=id]').value && kind() === 'human'; });
})();
</script>
@endpush
