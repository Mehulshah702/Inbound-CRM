@extends('layouts.app')
@section('title', 'Tasks')
@section('subtitle', 'What you asked your team to do, what they did, and the result')
@section('actions')
    <button class="btn primary task-btn" data-open="dlg-task" title="Assign a task"><x-icon name="plus" /> Task</button>
@endsection

@php
    $status = ['queued' => ['Waiting to start', 'amber'], 'working' => ['Working', 'sky'], 'done' => ['Done', 'mint'], 'failed' => ['Could not finish', 'rose']];
    $icons = ['find_contacts' => '🔎', 'create_lead' => '➕', 'update_lead' => '✏️', 'send_whatsapp' => '💬', 'read_chat' => '👀', 'list_chats' => '📋', 'assign_chat' => '🤝', 'schedule_followup' => '⏰',
        'list_products' => '🏷️', 'create_order' => '🧾', 'web_research' => '🌐', 'business_numbers' => '📊', 'save_to_data_room' => '🗂️', 'hand_to_colleague' => '➡️'];
    $live = $open && in_array($open->status, ['queued', 'working']);
@endphp

@section('content')
<div class="tasks">
    <aside class="card tasks-list pad0">
        <div class="tasks-tabs">
            @foreach (['all' => 'All', 'working' => 'In progress', 'waiting' => 'Waiting for you', 'done' => 'Done', 'failed' => 'Could not finish'] as $k => $v)
                <a href="{{ route('tasks', ['f' => $k]) }}" class="{{ $f === $k ? 'on' : '' }}">{{ $v }}@if (! empty($counts[$k]))<em>{{ $counts[$k] }}</em>@endif</a>
            @endforeach
        </div>
        <div class="tasks-items">
            @forelse ($tasks as $t)
                <a class="task-item {{ $open && $open->id === $t->id ? 'on' : '' }}" href="{{ route('tasks', ['f' => $f, 't' => $t->id]) }}">
                    <span class="orb sm" style="--c:{{ $t->agent?->color }}">{{ mb_substr($t->agent?->name ?? '?', 0, 1) }}</span>
                    <span class="grow"><b class="truncate">{{ $t->title }}</b><span class="tiny muted">{{ $t->agent?->name }} · {{ ($t->finished_at ?? $t->created_at)->diffForHumans() }}</span></span>
                    <i class="dot-s {{ $status[$t->status][1] ?? '' }}" title="{{ $status[$t->status][0] ?? $t->status }}"></i>
                </a>
            @empty
                <div class="empty"><b>No tasks here</b>Give your team a task, or type an instruction in "Tell your team" at the top.</div>
            @endforelse
        </div>
    </aside>

    <section class="card task-detail">
        @if ($open)
            <div class="row" style="align-items:flex-start">
                <span class="orb" style="--c:{{ $open->agent?->color }}">{{ mb_substr($open->agent?->name ?? '?', 0, 1) }}</span>
                <div class="grow">
                    <h2 style="font-size:19px">{{ $open->title }}</h2>
                    <div class="small muted">{{ $open->agent?->name }} · {{ $open->agent?->title }} · given {{ $open->created_at->format('d M, H:i') }}{{ $open->source === 'handoff' ? ' by a colleague' : '' }}</div>
                </div>
                <span class="chip {{ $status[$open->status][1] ?? '' }}">{{ $status[$open->status][0] ?? $open->status }}</span>
            </div>

            <ol class="steps-line">
                <li class="ok">Given</li>
                <li class="{{ in_array($open->status, ['working', 'done', 'failed']) ? 'ok' : 'now' }}">Working</li>
                <li class="{{ $open->status === 'done' ? 'ok' : ($open->status === 'failed' ? 'bad' : '') }}">{{ $open->status === 'failed' ? 'Could not finish' : 'Done' }}</li>
            </ol>

            @if ($open->details && $open->source !== 'owner' || ($open->details && mb_strlen($open->details) > 0 && $open->details !== $open->title))<p class="small muted" style="margin:4px 0 14px">{{ \Illuminate\Support\Str::limit($open->details, 400) }}</p>@endif
            @if ($open->parent)<div class="note-line">Built on {{ $open->parent->agent?->name }}'s result: <a href="{{ route('tasks', ['t' => $open->parent->id]) }}">{{ \Illuminate\Support\Str::limit($open->parent->title, 70) }}</a></div>@endif

            @if ($approvals->count())
                <div class="task-block warn">
                    <h3>Waiting for your OK</h3>
                    @foreach ($approvals as $a)
                        <div class="appr">
                            <div class="grow"><b>{{ $a->title }}</b><pre class="small">{{ \Illuminate\Support\Str::after($a->details, "Message:\n") }}</pre></div>
                            <form method="post" action="{{ route('approvals.decide', $a) }}" class="row" style="gap:6px">@csrf
                                <button class="btn sm primary" name="decision" value="approve">Send it</button><button class="btn sm" name="decision" value="reject">Don't send</button>
                            </form>
                        </div>
                    @endforeach
                </div>
            @endif

            <div class="task-block">
                <h3>What {{ $open->agent?->name }} did @if ($actions->count())<span class="muted small">{{ $actions->count() }} step{{ $actions->count() > 1 ? 's' : '' }}</span>@endif</h3>
                @forelse ($actions as $a)
                    <div class="act {{ $a->status }}">
                        <span class="act-ico" aria-hidden="true">{{ $icons[$a->action] ?? '•' }}</span>
                        <span class="grow">{{ $a->result }}@if ($a->lead && $a->lead->conversation) · <a href="{{ route('inbox', ['c' => $a->lead->conversation->id]) }}">open chat</a>@endif</span>
                        <span class="act-st">{{ ['done' => 'Done', 'failed' => 'Failed', 'waiting' => 'Waiting for you', 'refused' => 'Not done'][$a->status] ?? $a->status }}</span>
                    </div>
                @empty
                    <p class="small muted">{{ $live ? 'Starting… steps appear here as they happen.' : ($open->status === 'done' ? 'This task was answered in writing; no actions were needed.' : 'No steps were taken.') }}</p>
                @endforelse
            </div>

            @if ($open->result)
                <div class="task-block">
                    <h3>{{ $open->status === 'failed' ? 'Why it could not be finished' : 'Report' }}</h3>
                    <div class="doc {{ $open->status === 'failed' ? 'bad' : '' }}">{!! $html !!}</div>
                </div>
            @endif

            @if ($children->count())
                <div class="task-block"><h3>Passed on to</h3>
                    @foreach ($children as $c)<a class="note-line" href="{{ route('tasks', ['t' => $c->id]) }}">{{ $c->agent?->name }}: {{ \Illuminate\Support\Str::limit($c->title, 80) }} · {{ $status[$c->status][0] ?? $c->status }}</a>@endforeach
                </div>
            @endif

            <div class="row wrap" style="margin-top:16px">
                @if ($open->document_id)<a class="btn primary" href="{{ route('dataroom.show', $open->document_id) }}">Open in the Data room</a>@endif
                @if (in_array($open->status, ['done', 'failed']))<form method="post" action="{{ route('tasks.retry', $open) }}">@csrf<button class="btn">Run it again</button></form>@endif
                <form method="post" action="{{ route('tasks.delete', $open) }}" data-confirm="Remove this task?">@csrf @method('delete')<button class="btn danger">Remove</button></form>
            </div>
        @else
            <div class="empty"><b>No task selected</b>Pick a task on the left.</div>
        @endif
    </section>
</div>
@include('office._taskdialog', ['agents' => $agents])
@endsection

@push('scripts')
@if ($live)
<script>
// While this task is running, refresh every few seconds to show each step as it happens.
setTimeout(function tick() { if (document.querySelector('dialog[open]') || document.hidden) return setTimeout(tick, 4000); location.reload(); }, 4000);
</script>
@endif
@endpush
