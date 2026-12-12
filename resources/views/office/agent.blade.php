@extends('layouts.app')
@section('title', $agent->name)
@section('subtitle', $agent->title)
@section('actions')
    <a class="btn" href="{{ route('office') }}">Back to office</a>
    <button class="btn primary task-btn" data-open="dlg-task" title="Assign a task"><x-icon name="plus" /> Task</button>
@endsection

@section('content')
<div class="grid g-main">
    <div class="stack" style="gap:16px">
        <div class="card">
            <div class="row" style="gap:16px">
                <div class="orb lg {{ $agent->enabled ? '' : 'off' }}" style="--c:{{ $agent->color }}">{{ mb_substr($agent->name, 0, 1) }}</div>
                <div class="grow">
                    <h2>{{ $agent->name }} <span class="chip {{ $agent->enabled ? 'mint' : '' }}" style="margin-left:6px">{{ $agent->enabled ? 'On duty' : 'Off' }}</span></h2>
                    <p class="muted" style="margin-top:4px">{{ $agent->status_text ?: 'Ready for work' }}</p>
                </div>
            </div>
            <div class="grid g3" style="margin-top:18px">
                @foreach ($stats as $label => $value)
                    <div class="card flat" style="padding:14px"><div class="small muted">{{ $label }}</div><div class="num" style="font-size:22px;font-weight:650">{{ $value }}</div></div>
                @endforeach
            </div>
        </div>

        <div class="card">
            <div class="card-h"><h2>Tasks</h2></div>
            @forelse ($tasks as $t)
                <details style="border-bottom:1px solid var(--line);padding:11px 0">
                    <summary class="row" style="cursor:pointer;list-style:none">
                        <span class="chip {{ ['queued' => 'amber', 'working' => 'sky', 'done' => 'mint', 'failed' => 'rose'][$t->status] ?? '' }}">{{ ucfirst($t->status) }}</span>
                        <span class="grow truncate">{{ $t->title }}</span>
                        @if ($t->repeat)<span class="chip">{{ ucfirst($t->repeat) }}</span>@endif
                        <span class="tiny muted">{{ $t->created_at->diffForHumans() }}</span>
                    </summary>
                    @if ($t->details)<p class="small muted" style="margin-top:8px">{{ $t->details }}</p>@endif
                    @if ($t->result)<pre class="out" style="margin-top:10px;padding:12px;border-radius:12px;background:rgba(4,10,7,.5)">{{ $t->result }}</pre>@endif
                </details>
            @empty
                <div class="empty"><b>No tasks yet</b>Assign {{ $agent->name }} something to do.</div>
            @endforelse
        </div>
    </div>

    <div class="stack" style="gap:16px">
        <form class="card stack" method="post" action="{{ route('agent.update', $agent) }}">
            @csrf @method('put')
            <h2>Profile</h2>
            <div><label class="f">Name</label><input type="text" name="name" value="{{ $agent->name }}" required></div>
            <div><label class="f">Job title</label><input type="text" name="title" value="{{ $agent->title }}" required></div>
            <div><label class="f">What this employee does</label><textarea name="persona">{{ $agent->persona }}</textarea></div>
            <label class="switch"><input type="checkbox" name="enabled" value="1" @checked($agent->enabled)><i></i> On duty</label>
            <div class="hint">When off, {{ $agent->name }} stops working. Chats and data stay safe.</div>
            <button class="btn primary">Save changes</button>
        </form>
        <div class="card">
            <div class="card-h"><h2>Recent work</h2></div>
            <div class="feed">
                @forelse ($feed as $a)
                    <div class="it"><div class="grow"><p>{{ $a->text }}</p><div class="tiny muted">{{ $a->created_at?->diffForHumans() }}</div></div></div>
                @empty
                    <div class="empty">Nothing yet.</div>
                @endforelse
            </div>
        </div>
    </div>
</div>
@include('office._taskdialog', ['agents' => \App\Models\Agent::orderBy('id')->get()])
@endsection
