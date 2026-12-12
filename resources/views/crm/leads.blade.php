@extends('layouts.app')
@section('title', $pipe === \App\Pilot\Pipeline::MAIN ? 'Sales pipeline' : \App\Pilot\Pipeline::name($pipe))
@section('subtitle', 'Drag a lead to move it. Click to open its card.')

@php
    use App\Pilot\Pipeline;
    $tone = ['hot' => 'rose', 'warm' => 'amber', 'cold' => 'sky'];
    $prio = ['hot' => 'Hot', 'warm' => 'Warm', 'cold' => 'Cold'];
    $canEdit = auth()->user()->is_director || auth()->user()->can_do('settings');
    $money = fn ($v) => $currency.' '.number_format((float) $v, 0, '.', ',');
    $shown = $list->count(); $shownValue = $list->sum('value');
    // Query string helpers: keep the pipeline and view, change one filter.
    $base = array_filter(['p' => $pipe !== Pipeline::MAIN ? $pipe : null, 'view' => $view !== 'board' ? $view : null]);
    $current = array_filter(request()->query(), fn ($v) => $v !== null && $v !== '' && $v !== []);
    $quick = fn (array $q) => route('leads', $base + $q);
    $isQuick = function (array $q) use ($current, $base) { $c = array_diff_key($current, ['p' => 1, 'view' => 1]); ksort($c); ksort($q); return $c == $q; };
    $pipeName = Pipeline::name($pipe);
    $people_map = $people->pluck('name', 'id');
    $dues = [];
    if (auth()->user()->allows('accounts')) { foreach (\App\Pilot\Accounts\Books::receivables() as $r) { if ($k = \App\Pilot\Accounts\Books::phoneKey($r['phone'])) { $dues[$k] = $r['balance']; } } }
@endphp

@section('content')
<div class="pipe-wrap" data-accounts="{{ route('accounts') }}" data-update="{{ url('leads') }}" data-currency="{{ $currency }}" data-pipe="{{ $pipe }}">

<div class="kb-bar">
    <div class="rep-wrap kb-pipe">
        <button type="button" class="kb-pipe-btn" data-pop="kb-pipe-pop" aria-haspopup="menu" aria-expanded="false" title="Switch pipeline"><span class="truncate">{{ $pipeName }}</span><x-icon name="down" /></button>
        <div class="rep-pop card kb-pop" id="kb-pipe-pop" hidden role="menu">
            <div class="kb-pop-h">Pipelines</div>
            @foreach ($pipelines as $p)
                @php $n = $p['key'] === $pipe ? $shown : null; @endphp
                <a role="menuitem" class="{{ $p['key'] === $pipe ? 'on' : '' }}" href="{{ route('leads', array_filter(['p' => $p['key'] !== Pipeline::MAIN ? $p['key'] : null, 'view' => $view !== 'board' ? $view : null])) }}"><x-icon name="leads" /><span class="grow truncate">{{ $p['name'] }}</span>@if ($p['key'] === $pipe)<x-icon name="check" />@endif</a>
            @endforeach
            @if ($canEdit)
                <hr>
                <button type="button" role="menuitem" data-edit-pipe="{{ $pipe }}"><x-icon name="sliders" /><span>Edit this pipeline</span></button>
                <button type="button" role="menuitem" data-edit-pipe="new"><x-icon name="plus" /><span>New pipeline</span></button>
            @endif
        </div>
    </div>

    <div class="seg kb-views" role="group" aria-label="View">
        <a class="{{ $view === 'board' ? 'on' : '' }}" href="{{ route('leads', array_diff_key($current, ['view' => 1])) }}" title="Board"><x-icon name="pipeline" /></a>
        <a class="{{ $view === 'list' ? 'on' : '' }}" href="{{ route('leads', ['view' => 'list'] + $current) }}" title="List"><x-icon name="list" /></a>
    </div>

    <form class="kb-search" method="get" action="{{ route('leads') }}" id="kb-search" autocomplete="off">
        @foreach ($base as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
        <x-icon name="search" />
        <input name="q" value="{{ $f['q'] }}" placeholder="Search and filter" aria-label="Search leads" data-kb-q>
        @if ($active)<span class="kb-active" title="Filters on">{{ $active }} {{ $active === 1 ? 'filter' : 'filters' }}</span><a class="kb-clear" href="{{ route('leads', $base) }}" aria-label="Clear filters"><x-icon name="x" /></a>@endif
    </form>

    <span class="kb-sum"><b class="num">{{ $shown }}</b> {{ $shown === 1 ? 'lead' : 'leads' }}: <b class="num">{{ $money($shownValue) }}</b></span>
    <button type="button" class="btn icon kb-filter-btn {{ $active ? 'on' : '' }}" data-kb-filter title="Filters" aria-label="Filters"><x-icon name="filter" /></button>
    <a class="btn" href="{{ route('leads.export', request()->query()) }}"><x-icon name="download" /> Export</a>
    <div class="rep-wrap">
        <button type="button" class="btn icon" data-pop="kb-more-pop" aria-label="More" aria-haspopup="menu" aria-expanded="false"><x-icon name="more" /></button>
        <div class="rep-pop card kb-pop right" id="kb-more-pop" hidden role="menu">
            <button type="button" role="menuitem" data-card-setup><x-icon name="sliders" /><span>Customize lead cards</span></button>
            @if ($canEdit)<button type="button" role="menuitem" data-edit-pipe="{{ $pipe }}"><x-icon name="leads" /><span>Edit stages</span></button>@endif
            <button type="button" role="menuitem" data-select-mode><x-icon name="check" /><span>Select leads (bulk actions)</span></button>
            @php $sorted = request('sort') === 'chance'; @endphp
            <a role="menuitem" href="{{ request()->fullUrlWithQuery(['sort' => $sorted ? null : 'chance']) }}"><x-icon name="chart" /><span>{{ $sorted ? 'Sort by last update' : 'Most likely to buy first' }}</span></a>
            <button type="button" role="menuitem" data-dupes><x-icon name="merge" /><span>Find duplicates</span></button>
            <hr>
            <button type="button" role="menuitem" data-min-empty><x-icon name="down" /><span>Minimize empty stages</span></button>
            <button type="button" role="menuitem" data-expand-all><x-icon name="up" /><span>Expand all stages</span></button>
        </div>
    </div>
    @if ($canEdit)<button class="btn kb-auto" type="button" data-automate title="Automatic actions for each stage"><x-icon name="zap" /> Automate @if ($rules->where('is_active', true)->count())<span class="kb-auto-n">{{ $rules->where('is_active', true)->count() }}</span>@endif</button>@endif
    <button class="btn primary" type="button" data-new-lead><x-icon name="plus" /> New lead</button>
    <div class="rep-wrap kb-min-wrap" hidden>
        <button type="button" class="btn kb-min-btn" data-pop="kb-min-pop" aria-haspopup="menu" aria-expanded="false"><x-icon name="pipeline" /> <span data-min-n>0</span> minimized</button>
        <div class="rep-pop card kb-pop right" id="kb-min-pop" hidden role="menu"><div class="kb-pop-h">Minimized stages</div><div data-min-list></div><hr><button type="button" role="menuitem" data-expand-all><x-icon name="up" /><span>Expand all</span></button></div>
    </div>
</div>

{{-- Search and filter panel --}}
<form class="kb-panel card" id="kb-panel" method="get" action="{{ route('leads') }}" hidden>
    @foreach ($base as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
    <input type="hidden" name="q" value="{{ $f['q'] }}">
    <div class="kb-quick">
        <div class="kb-h">Quick filters</div>
        @php $me = auth()->user(); @endphp
        @foreach ([
            ['All leads', [], null], ['My leads', ['owner' => 'me'], null], ['Open leads', ['status' => 'open'], null], ['Won', ['status' => 'won'], null], ['Lost', ['status' => 'lost'], null],
            ['Without follow-up', ['task' => 'none'], 'amber'], ['Overdue follow-ups', ['task' => 'overdue'], 'rose'], ['Follow-ups today', ['task' => 'today'], 'mint'],
            ['Came from WhatsApp', ['source' => 'whatsapp'], null], ['Unassigned', ['owner' => 'none'], null], ['Quiet 3+ days', ['quiet' => '1'], null],
        ] as [$label, $q, $dot])
            <a class="{{ $isQuick($q) ? 'on' : '' }}" href="{{ $quick($q) }}">@if ($dot)<i class="kb-dot {{ $dot }}"></i>@endif{{ $label }}</a>
        @endforeach
        <div class="kb-h" style="margin-top:14px">Saved searches</div>
        <div data-saved class="kb-saved"><span class="tiny muted">None yet.</span></div>
        <button type="button" class="kb-save" data-save-search><x-icon name="plus" /> Save this search</button>
    </div>

    <div class="kb-fields">
        <label><span>Created</span><select name="created"><option value="">Any time</option>@foreach (['today' => 'Today', '7' => 'Last 7 days', '30' => 'Last 30 days', '90' => 'Last 90 days'] as $k => $l)<option value="{{ $k }}" @selected($f['created'] === $k)>{{ $l }}</option>@endforeach</select></label>
        <label><span>Last updated</span><select name="updated"><option value="">Any time</option>@foreach (['today' => 'Today', '7' => 'Last 7 days', '30' => 'Last 30 days', '90' => 'Last 90 days'] as $k => $l)<option value="{{ $k }}" @selected($f['updated'] === $k)>{{ $l }}</option>@endforeach</select></label>
        <div class="full"><span class="kb-l">Stages</span><div class="kb-chips">@foreach ($stages as $s)<label class="kb-chip"><input type="checkbox" name="st[]" value="{{ $s['key'] }}" @checked(in_array($s['key'], $f['stages'], true))><span>{{ $s['label'] }}</span></label>@endforeach</div></div>
        <label><span>Responsible</span><select name="owner"><option value="">Anyone</option><option value="me" @selected($f['owner'] === 'me')>Me</option><option value="none" @selected($f['owner'] === 'none')>Nobody (AI team)</option>@foreach ($people as $p)<option value="{{ $p->id }}" @selected($f['owner'] === $p->id)>{{ $p->name }}{{ $p->type === 'ai' ? ' (AI)' : '' }}</option>@endforeach</select></label>
        <label><span>Follow-up</span><select name="task"><option value="">Any</option>@foreach (['none' => 'No follow-up set', 'overdue' => 'Overdue', 'today' => 'Today', 'later' => 'Later'] as $k => $l)<option value="{{ $k }}" @selected($f['task'] === $k)>{{ $l }}</option>@endforeach</select></label>
        <div><span class="kb-l">Sale value ({{ $currency }})</span><div class="kb-range"><input type="number" name="vmin" min="0" placeholder="From" value="{{ $f['vmin'] }}"><span>to</span><input type="number" name="vmax" min="0" placeholder="To" value="{{ $f['vmax'] }}"></div></div>
        <div><span class="kb-l">Priority</span><div class="kb-chips">@foreach ($prio as $k => $l)<label class="kb-chip"><input type="checkbox" name="t[]" value="{{ $k }}" @checked(in_array($k, $f['t'], true))><span>{{ $l }}</span></label>@endforeach</div></div>
        <div><span class="kb-l">Lead status</span><div class="kb-chips">@foreach (['open' => 'Open', 'won' => 'Won', 'lost' => 'Lost'] as $k => $l)<label class="kb-chip"><input type="radio" name="status" value="{{ $k }}" @checked($f['status'] === $k)><span>{{ $l }}</span></label>@endforeach</div></div>
        <label><span>Source</span><select name="source"><option value="">Any source</option>@foreach (\App\Models\Lead::SOURCES as $k => $l)<option value="{{ $k }}" @selected($f['source'] === $k)>{{ $l }}</option>@endforeach</select></label>
        <label><span>Customer type</span><select name="ctype"><option value="">Any type</option>@foreach (\App\Models\Product::TYPES as $k => $l)<option value="{{ $k }}" @selected($f['ctype'] === $k)>{{ $l }}</option>@endforeach</select></label>
        <label class="kb-check"><input type="checkbox" name="quiet" value="1" @checked($f['quiet'])> <span>Only leads quiet for 3+ days</span></label>
    </div>

    <div class="kb-tags">
        <div class="row between"><div class="kb-h">Tags</div><div class="seg sm kb-tagmode"><label><input type="radio" name="tagmode" value="any" @checked($f['tagmode'] === 'any')><span>Any</span></label><label><input type="radio" name="tagmode" value="all" @checked($f['tagmode'] === 'all')><span>All</span></label></div></div>
        <input class="kb-tagfind" placeholder="Find tags" data-tagfind aria-label="Find tags">
        <div class="kb-taglist" data-taglist>
            @forelse ($tags as $t => $n)
                <label class="kb-tag"><input type="checkbox" name="tag[]" value="{{ $t }}" @checked(in_array($t, $f['tags'], true))><span>{{ $t }}</span><small class="num">{{ $n }}</small></label>
            @empty
                <p class="tiny muted">No tags yet. Add tags to a lead from its card, or let the AI tag leads as it learns about them.</p>
            @endforelse
        </div>
    </div>

    <div class="kb-foot"><a class="btn" href="{{ route('leads', $base) }}">Reset</a><button type="button" class="btn" data-panel-close>Close</button><button class="btn primary">Apply</button></div>
</form>

@if ($view === 'list')
<div class="card kb-list-card">
    <table class="kb-list">
        <thead><tr><th class="kb-sel-col"><input type="checkbox" data-sel-all aria-label="Select all"></th><th>Lead</th><th>Phone</th><th>Stage</th><th>Priority</th><th class="r">Value</th><th>Tags</th><th>Responsible</th><th>Source</th><th>Follow-up</th><th>Updated</th></tr></thead>
        <tbody>
        @forelse ($list as $lead)
            @php
                $c = $lead->contact;
                $data = ['id' => $lead->id, 'name' => $c?->name, 'phone' => $c?->phone, 'city' => $c?->city, 'interest' => $lead->interest, 'value' => $lead->value, 'stage' => $lead->stage, 'pipe' => $lead->pipeline ?: Pipeline::MAIN,
                    'temperature' => $lead->temperature, 'notes' => $lead->notes, 'owner' => $lead->assigned_agent_id, 'summary' => $lead->summary, 'labels' => (array) $lead->labels,
                    'next' => $lead->next_followup_at?->format('Y-m-d\TH:i'), 'lost_reason' => $lead->lost_reason, 'chat' => $lead->conversation ? route('inbox', ['c' => $lead->conversation->id]) : null, 'profile' => $lead->profile, 'source' => $lead->source, 'ctype' => $c?->customer_type, 'due' => $dues[\App\Pilot\Accounts\Books::phoneKey($c?->phone)] ?? null];
            @endphp
            <tr class="kb-row" data-lead='@json($data)' data-id="{{ $lead->id }}" tabindex="0">
                <td class="kb-sel-col"><input type="checkbox" class="kb-sel" value="{{ $lead->id }}" aria-label="Select"></td>
                <td><b class="lead-title">{{ $c?->name ?: '+'.$c?->phone }}</b><div class="tiny muted truncate">{{ $lead->interest }}</div></td>
                <td class="num">{{ $c?->phone ? '+'.$c->phone : '' }}</td>
                <td><span class="kb-stage" data-c="{{ Pipeline::color($lead->stage, $pipe) }}"><i class="dot"></i>{{ Pipeline::label($lead->stage, $pipe) }}</span></td>
                <td><span class="chip {{ $tone[$lead->temperature] ?? '' }}">{{ $prio[$lead->temperature] ?? '' }}</span></td>
                <td class="r num">{{ $lead->value ? $money($lead->value) : '' }}</td>
                <td>@foreach ((array) $lead->labels as $t)<span class="lead-tag">{{ $t }}</span>@endforeach</td>
                <td>{{ $lead->assignee?->name ?? 'AI team' }}</td>
                <td class="muted">{{ \App\Models\Lead::SOURCES[$lead->source] ?? '' }}</td>
                <td class="{{ $lead->next_followup_at?->isPast() ? 'due' : '' }}">{{ $lead->next_followup_at?->format('d M, H:i') }}</td>
                <td class="muted">{{ $lead->updated_at?->format('d M, H:i') }}</td>
            </tr>
        @empty
            <tr><td colspan="11" class="muted" style="padding:28px;text-align:center">No leads match. <a href="{{ route('leads', $base) }}">Clear the filters</a> or add a lead.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@else
<div class="board pipe" data-update="{{ url('leads') }}" data-currency="{{ $currency }}">
    @foreach ($stages as $s)
        @php $items = $leads[$s['key']] ?? collect(); $sum = $items->sum('value'); @endphp
        <div class="col" data-stage="{{ $s['key'] }}" data-c="{{ $s['color'] }}" data-label="{{ $s['label'] }}">
            <div class="col-head">
                <h3><i class="dot"></i><span class="grow truncate" title="{{ $s['meaning'] }}">{{ $s['label'] }}</span>
                    <button type="button" class="col-btn" data-col-min title="Minimize this stage" aria-label="Minimize {{ $s['label'] }}"><x-icon name="left" /></button>
                    @php $nr = $rules->where('stage', $s['key'])->where('is_active', true)->count(); @endphp
                    @if ($nr)<span class="col-auto" title="{{ $nr }} automatic action{{ $nr > 1 ? 's' : '' }} on this stage"><x-icon name="zap" />{{ $nr }}</span>@endif
                    <span class="chip" data-count>{{ $items->count() }}</span>
                    @unless (in_array($s['key'], Pipeline::CLOSED, true))<button type="button" class="col-btn add" data-col-add title="Add a lead to {{ $s['label'] }}" aria-label="Add a lead to {{ $s['label'] }}"><x-icon name="plus" /></button>@endunless
                </h3>
                <div class="col-sum tiny muted"><span data-n>{{ $items->count() }}</span> {{ $items->count() === 1 ? 'lead' : 'leads' }}: <b class="num" data-sum>{{ $money($sum) }}</b></div>
            </div>
            <button type="button" class="col-mini" data-col-open title="Show {{ $s['label'] }}"><span class="chip" data-count>{{ $items->count() }}</span><span class="col-mini-l">{{ $s['label'] }}</span><x-icon name="right" /></button>
            <div class="cards">
                @foreach ($items as $lead)
                    @php
                        $c = $lead->contact;
                        $data = ['id' => $lead->id, 'name' => $c?->name, 'phone' => $c?->phone, 'city' => $c?->city, 'interest' => $lead->interest, 'value' => $lead->value, 'pipe' => $lead->pipeline ?: Pipeline::MAIN,
                            'stage' => $lead->stage, 'temperature' => $lead->temperature, 'notes' => $lead->notes, 'owner' => $lead->assigned_agent_id, 'summary' => $lead->summary, 'labels' => (array) $lead->labels,
                            'next' => $lead->next_followup_at?->format('Y-m-d\TH:i'), 'lost_reason' => $lead->lost_reason, 'chat' => $lead->conversation ? route('inbox', ['c' => $lead->conversation->id]) : null,
                            'profile' => $lead->profile, 'source' => $lead->source, 'ctype' => $c?->customer_type, 'due' => $dues[\App\Pilot\Accounts\Books::phoneKey($c?->phone)] ?? null];
                        $open = ! in_array($lead->stage, Pipeline::CLOSED, true);
                        $quietDays = $open && $lead->last_inbound_at ? (int) $lead->last_inbound_at->diffInDays(now()) : null;
                        $nf = $lead->next_followup_at;
                        $ns = \App\Pilot\Sales\NextStep::for($lead, (float) ($dues[\App\Pilot\Accounts\Books::phoneKey($c?->phone)] ?? 0));
                        [$win, $whyWin] = \App\Pilot\Sales\WinChance::for($lead);
                    @endphp
                    <a class="lead" draggable="true" data-id="{{ $lead->id }}" data-peek="{{ url('leads/'.$lead->id.'/peek') }}" data-move="{{ route('leads.stage', $lead) }}" data-value="{{ (float) $lead->value }}" data-lead='@json($data)' href="{{ $data['chat'] ?? '#' }}">
                        <span class="lead-check" aria-hidden="true"></span>
                        <div class="lead-top"><b class="lead-title truncate">{{ $c?->name ?: '+'.$c?->phone }}@if ($c?->city)<span class="lead-co"> · {{ $c->city }}</span>@endif</b><span class="chip {{ $tone[$lead->temperature] ?? '' }}" data-f="prio">{{ $prio[$lead->temperature] ?? '' }}</span><button type="button" class="lead-more" data-lead-menu aria-label="More actions" title="More"><x-icon name="more" /></button></div>
                        <div class="small muted truncate lead-sub" data-f="product">{{ $lead->interest ?: ($lead->summary ?: 'New enquiry') }}</div>
                        @if ($c?->phone && $c->name)<div class="lead-phone" data-f="phone"><span class="num">+{{ $c->phone }}</span><button type="button" class="lead-copy" data-copy="+{{ $c->phone }}" title="Copy number" aria-label="Copy number"><x-icon name="copy" /></button></div>@endif
                        @if ($lead->labels)<div class="lead-tags" data-f="tags">@foreach ((array) $lead->labels as $t)<span class="lead-tag">{{ $t }}</span>@endforeach</div>@endif
                        @if ($quietDays !== null && $quietDays >= 3)<div data-f="quiet"><span class="lead-quiet">{{ $quietDays }}d quiet</span></div>@endif
                        @if ($ns)<div class="lead-next k-{{ $ns[1] }} u{{ $ns[2] }}" data-f="next" title="Suggested next step"><x-icon name="right" />{{ $ns[0] }}</div>@endif
                        <div class="lead-foot">
                            <span data-f="date" title="Created">{{ $lead->created_at?->format('d.m.Y, H:i') }}</span>
                            @if ($lead->value)<span class="lead-value num" data-f="value">{{ $money($lead->value) }}</span>@endif
                            <span class="right row" style="gap:6px">
                                @if ($open)<span data-f="win" class="lead-win w-{{ \App\Pilot\Sales\WinChance::tone($win) }}" title="Chance to buy: {{ $win }}%{{ $whyWin ? ' · '.implode(' · ', $whyWin) : '' }}">{{ $win }}%</span>@endif
                                @if ($open)
                                    <span data-f="task" class="lead-task {{ ! $nf ? 'none' : ($nf->isPast() ? 'due' : ($nf->isToday() ? 'today' : '')) }}" title="Next follow-up">{{ ! $nf ? 'No follow-up' : ($nf->isPast() ? 'Overdue' : ($nf->isToday() ? 'Today '.$nf->format('H:i') : $nf->format('d M'))) }}</span>
                                @endif
                                @if ($lead->mode === 'human' && $open)<span class="chip amber" data-f="owner">Needs you</span>
                                @elseif ($lead->assignee)<span class="who" data-f="owner" title="{{ $lead->assignee->name }}">{{ mb_strtoupper(mb_substr($lead->assignee->name, 0, 1)) }}</span>@endif
                            </span>
                        </div>
                        <div class="meter" data-f="score"><i style="width:{{ $lead->score }}%"></i></div>
                    </a>
                @endforeach
            </div>
        </div>
    @endforeach
</div>
@endif
</div>

{{-- Bulk actions (shows when leads are selected) --}}
<div class="kb-bulk" id="kb-bulk" hidden role="toolbar" aria-label="Bulk actions" data-url="{{ route('leads.bulk') }}" data-export="{{ route('leads.export') }}">
    <div class="kbb-count"><b data-bulk-n>0</b><span>selected</span></div>
    <div class="kbb-acts">
        <button type="button" class="kbb-btn kbb-ai" data-start-ai title="An AI employee picks up these chats and writes the next message"><x-icon name="bot" />Start AI</button>
        <div class="kbb-dd"><button type="button" class="kbb-btn" data-dd="stage" aria-haspopup="menu"><x-icon name="list" />Stage<x-icon name="down" /></button>
            <div class="kbb-menu" role="menu" hidden>@foreach ($stages as $s)<button type="button" role="menuitem" data-act="stage" data-v="{{ $s['key'] }}" data-c="{{ $s['color'] }}"><i class="dot"></i>{{ $s['label'] }}</button>@endforeach</div></div>
        @if (count($pipelines) > 1)
        <div class="kbb-dd"><button type="button" class="kbb-btn" data-dd="pipe" aria-haspopup="menu"><x-icon name="right" />Pipeline<x-icon name="down" /></button>
            <div class="kbb-menu" role="menu" hidden>@foreach ($pipelines as $p)@if ($p['key'] !== $pipe)<button type="button" role="menuitem" data-act="pipeline" data-v="{{ $p['key'] }}">{{ $p['name'] }}</button>@endif @endforeach</div></div>
        @endif
        <div class="kbb-dd"><button type="button" class="kbb-btn" data-dd="owner" aria-haspopup="menu"><x-icon name="user" />Owner<x-icon name="down" /></button>
            <div class="kbb-menu" role="menu" hidden><button type="button" role="menuitem" data-act="assign" data-v="0">AI team (nobody)</button>@foreach ($people as $p)<button type="button" role="menuitem" data-act="assign" data-v="{{ $p->id }}">{{ $p->name }}</button>@endforeach</div></div>
        <div class="kbb-dd"><button type="button" class="kbb-btn" data-dd="prio" aria-haspopup="menu"><x-icon name="zap" />Priority<x-icon name="down" /></button>
            <div class="kbb-menu" role="menu" hidden><button type="button" role="menuitem" data-act="temperature" data-v="hot"><i class="dot" style="--sc:var(--rose)"></i>Hot</button><button type="button" role="menuitem" data-act="temperature" data-v="warm"><i class="dot" style="--sc:var(--amber)"></i>Warm</button><button type="button" role="menuitem" data-act="temperature" data-v="cold"><i class="dot" style="--sc:var(--sky)"></i>Cold</button></div></div>
        <div class="kbb-dd"><button type="button" class="kbb-btn" data-dd="fu" aria-haspopup="menu"><x-icon name="clock" />Follow-up<x-icon name="down" /></button>
            <div class="kbb-menu" role="menu" hidden><button type="button" role="menuitem" data-act="followup" data-v="0">Today</button><button type="button" role="menuitem" data-act="followup" data-v="1">Tomorrow</button><button type="button" role="menuitem" data-act="followup" data-v="3">In 3 days</button><button type="button" role="menuitem" data-act="followup" data-v="7">In a week</button><hr><button type="button" role="menuitem" data-act="followup" data-v="">Clear follow-up</button></div></div>
        <div class="kbb-dd"><button type="button" class="kbb-btn" data-dd="tags" aria-haspopup="menu"><x-icon name="filter" />Tags<x-icon name="down" /></button>
            <div class="kbb-menu kbb-tagmenu" role="menu" hidden><label class="small muted" for="kbb-tag">Tag</label><input id="kbb-tag" maxlength="30" placeholder="e.g. dealer" list="kbb-tags"><div class="row"><button type="button" class="btn sm primary" data-tag-act="tag">Add</button><button type="button" class="btn sm" data-tag-act="untag">Remove</button></div></div></div>
        <div class="kbb-dd"><button type="button" class="kbb-btn" data-dd="more" aria-haspopup="menu"><x-icon name="more" />More</button>
            <div class="kbb-menu" role="menu" hidden><button type="button" role="menuitem" data-act="mode" data-v="ai">AI answers these chats</button><button type="button" role="menuitem" data-act="mode" data-v="human">I answer these chats</button><hr><button type="button" role="menuitem" data-export-sel>Export selected (CSV)</button><hr><button type="button" role="menuitem" class="danger" data-act="remove" data-v="">Delete selected</button></div></div>
    </div>
    <div class="kbb-end">
        <button type="button" class="kbb-btn ghost" data-bulk-all>Select all</button>
        <button type="button" class="kbb-x" data-bulk-cancel title="Clear selection" aria-label="Clear selection"><x-icon name="x" /></button>
    </div>
</div>
<datalist id="kbb-tags">@foreach (\App\Models\Lead::whereNotNull('labels')->pluck('labels')->flatten()->unique()->take(200) as $t)<option value="{{ $t }}">@endforeach</datalist>

@if ($canEdit)
{{-- Automate: actions that run by themselves for each stage --}}
<dialog class="pipe-dlg wide" id="auto-dlg" data-save="{{ route('pipeline.rules') }}" data-del="{{ url('pipeline/rules') }}">
    <div class="stack">
        <div class="row between"><h2 style="margin:0">Automate · {{ $pipeName }}</h2><button class="btn icon sm" type="button" data-close aria-label="Close"><x-icon name="x" /></button></div>
        <p class="small muted" style="margin:0">Things Pilot does by itself when a lead reaches a stage, stays there, or stops replying. Messages go out only while AI replies are on and within work hours, and never to people who opted out. A message rule only reaches leads that arrive in the stage after you add it.</p>
        <div class="auto-list" data-auto-list></div>
        <form class="auto-form card" data-auto-form>
            <input type="hidden" name="id">
            <div class="auto-grid">
                <label><span>Stage</span><select name="stage">@foreach ($stages as $s)<option value="{{ $s['key'] }}">{{ $s['label'] }}</option>@endforeach</select></label>
                <label><span>When</span><select name="trigger">@foreach (\App\Models\StageRule::TRIGGERS as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></label>
                <label data-days hidden><span>Days</span><input name="days" type="number" min="1" max="365" value="3"></label>
                <label><span>Do this</span><select name="action">@foreach (\App\Models\StageRule::ACTIONS as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></label>
            </div>
            <div data-v="message"><label class="f">Message</label><textarea name="v_message" rows="3" maxlength="2000" placeholder="Namaste {name} ji, here is our price list for {product}. Shall I send a quote?"></textarea><div class="tiny muted">{name}, {product}, {business} and {value} are filled in.</div></div>
            <div data-v="ai_message" hidden><label class="f">Tell the AI what to say</label><textarea name="v_ai_message" rows="3" maxlength="2000" placeholder="Ask politely if they had a chance to check the price, and offer free delivery on 10 L or more."></textarea></div>
            <div data-v="file" hidden><label class="f">File from Knowledge</label><select name="v_file">@forelse ($files as $fl)<option value="{{ $fl->id }}">{{ $fl->title ?: $fl->file_name }}</option>@empty<option value="">Add files in Knowledge first</option>@endforelse</select></div>
            <div data-v="move" hidden><label class="f">Move to</label><select name="v_move">@foreach ($stages as $s)<option value="{{ $s['key'] }}">{{ $s['label'] }}</option>@endforeach</select></div>
            <div data-v="temperature" hidden><label class="f">Priority</label><select name="v_temperature"><option value="cold">Cold</option><option value="warm">Warm</option><option value="hot">Hot</option></select></div>
            <div data-v="tag" hidden><label class="f">Tag</label><input name="v_tag" maxlength="30" list="tag-options"></div>
            <div data-v="assign handoff" hidden><label class="f">Person</label><select name="v_assign">@if (true)<option value="">Anyone (no change)</option>@endif @foreach ($people as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select></div>
            <div data-v="followup" hidden><label class="f">Follow up after (days)</label><input name="v_followup" type="number" min="0" max="90" value="2"></div>
            <div data-v="notify" hidden><label class="f">Extra note (optional)</label><input name="v_notify" maxlength="200" placeholder="Call them today"><div class="tiny muted">Goes to your own WhatsApp number from Settings → Security.</div></div>
            <div class="row" style="gap:8px;justify-content:flex-end"><button type="button" class="btn" data-auto-reset>Clear</button><button class="btn primary" data-auto-save>Add rule</button></div>
        </form>
    </div>
</dialog>
@endif

{{-- Duplicates --}}
<dialog class="pipe-dlg wide" id="dupe-dlg" data-list="{{ route('leads.duplicates') }}" data-merge="{{ route('leads.merge') }}">
    <div class="stack">
        <div class="row between"><h2 style="margin:0">Possible duplicates</h2><button class="btn icon sm" type="button" data-close aria-label="Close"><x-icon name="x" /></button></div>
        <p class="small muted" style="margin:0">Pick the lead to keep in each group and merge the rest into it. Chats, orders, tags and notes move to the kept lead; other numbers are noted on it.</p>
        <div data-dupe-list class="dupe-list"><p class="muted">Looking…</p></div>
    </div>
</dialog>
<script type="application/json" id="rules-json">{!! json_encode($rules->map(fn ($r) => ['id' => $r->id, 'stage' => $r->stage, 'trigger' => $r->trigger, 'days' => $r->days, 'action' => $r->action, 'value' => $r->value, 'is_active' => $r->is_active, 'runs' => $r->runs]), JSON_HEX_TAG) !!}</script>

{{-- Edit one lead --}}
<dialog class="pipe-dlg" id="lead-dlg">
    <form method="dialog" class="stack" data-lead-form>
        <div class="row between"><h2 data-title style="margin:0">Lead</h2><button class="btn icon sm" value="cancel" aria-label="Close"><x-icon name="x" /></button></div>
        <p class="small muted" data-summary style="margin:0"></p>
        <div class="profile-box" data-profile hidden></div>
        <div class="fields">
            <div><label class="f">Name</label><input name="name" maxlength="120"></div>
            <div><label class="f">Phone</label><input name="phone" data-phone maxlength="30"></div>
            <div><label class="f">City or area</label><input name="city" maxlength="120"></div>
            <div><label class="f">Wants</label><input name="interest" maxlength="200" placeholder="Product or need"></div>
            <div><label class="f">Pipeline</label><select name="pipe" data-pipe-select>@foreach ($pipelines as $p)<option value="{{ $p['key'] }}">{{ $p['name'] }}</option>@endforeach</select></div>
            <div><label class="f">Stage</label><select name="stage" data-stage-select></select></div>
            <div><label class="f">Deal value ({{ $currency }})</label><input name="value" type="number" min="0" step="1" inputmode="numeric"></div>
            <div><label class="f">Priority</label><select name="temperature"><option value="hot">Hot</option><option value="warm">Warm</option><option value="cold">Cold</option></select></div>
            <div><label class="f">Responsible</label><select name="assigned_agent_id"><option value="">Nobody (AI team)</option>@foreach ($people as $p)<option value="{{ $p->id }}">{{ $p->name }}{{ $p->type === 'ai' ? ' (AI)' : '' }}</option>@endforeach</select></div>
            <div><label class="f">Next follow-up</label><input name="next_followup_at" type="datetime-local"></div>
            <div><label class="f">Source</label><select name="source"><option value="">Not known</option>@foreach (\App\Models\Lead::SOURCES as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
            <div><label class="f">Customer type</label><select name="customer_type"><option value="">Not set (normal price)</option>@foreach (\App\Models\Product::TYPES as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
            <div class="full"><label class="f">Tags</label><div class="tag-edit" data-tag-edit><input data-tag-input placeholder="Type a tag and press Enter" maxlength="30" list="tag-options"></div></div>
            <div data-lost-row class="full"><label class="f">Why lost</label><input name="lost_reason" maxlength="190"></div>
            <div class="full"><label class="f">Notes</label><textarea name="notes" rows="4" maxlength="5000"></textarea></div>
        </div>
        <div class="row" style="gap:8px">
            <a class="btn" data-chat target="_self"><x-icon name="chat" /> Open chat</a>
            @if (auth()->user()->allows('accounts'))<a class="btn" data-make="pi" title="Make a proforma invoice for this lead"><x-icon name="rupee" /> Make PI</a><a class="btn" data-make="invoice" title="Make a tax invoice for this lead">Invoice</a>@endif
            <span class="chip amber" data-due hidden></span>
            <span class="grow"></span>
            <button class="btn" value="cancel">Cancel</button>
            <button class="btn primary" value="save" data-save>Save</button>
        </div>
    </form>
</dialog>
<datalist id="tag-options">@foreach (array_keys($tags) as $t)<option value="{{ $t }}">@endforeach</datalist>

{{-- Add a lead by hand --}}
<dialog class="pipe-dlg" id="new-lead-dlg">
    <form method="dialog" class="stack" data-new-form>
        <div class="row between"><h2 style="margin:0">New lead in {{ $pipeName }}</h2><button class="btn icon sm" value="cancel" aria-label="Close"><x-icon name="x" /></button></div>
        <input type="hidden" name="pipe" value="{{ $pipe }}">
        <div class="fields">
            <div><label class="f">Name</label><input name="name" maxlength="120"></div>
            <div><label class="f">Mobile number</label><input name="phone" maxlength="30" required inputmode="tel" placeholder="98765 43210"></div>
            <div><label class="f">City or area</label><input name="city" maxlength="120"></div>
            <div><label class="f">Wants</label><input name="interest" maxlength="200"></div>
            <div><label class="f">Deal value ({{ $currency }})</label><input name="value" type="number" min="0" step="1"></div>
            <div><label class="f">Stage</label><select name="stage">@foreach ($stages as $s)@if (! in_array($s['key'], ['won', 'lost']))<option value="{{ $s['key'] }}">{{ $s['label'] }}</option>@endif @endforeach</select></div>
            <div><label class="f">Priority</label><select name="temperature"><option value="warm">Warm</option><option value="hot">Hot</option><option value="cold">Cold</option></select></div>
            <div><label class="f">Tags</label><input name="labels" maxlength="200" placeholder="dealer, bulk buyer" list="tag-options"></div>
            <div><label class="f">Source</label><select name="source">@foreach (\App\Models\Lead::SOURCES as $k => $l)@unless (in_array($k, ['whatsapp', 'leadfinder', 'outgoing', 'accounts', 'ai_team']))<option value="{{ $k }}" @selected($k === 'manual')>{{ $l }}</option>@endunless @endforeach</select></div>
            <div><label class="f">Customer type</label><select name="customer_type"><option value="">Not set</option>@foreach (\App\Models\Product::TYPES as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
            <div class="full"><label class="f">Notes</label><textarea name="notes" rows="3" maxlength="5000" placeholder="Where the lead came from, what they asked"></textarea></div>
        </div>
        <div class="row" style="gap:8px;justify-content:flex-end"><button class="btn" value="cancel">Cancel</button><button class="btn primary" value="save" data-save>Add lead</button></div>
    </form>
</dialog>

{{-- Customize lead cards (saved on this computer, per person) --}}
<dialog class="pipe-dlg" id="card-dlg">
    <form method="dialog" class="stack">
        <div class="row between"><h2 style="margin:0">Lead cards</h2><button class="btn icon sm" value="cancel" aria-label="Close"><x-icon name="x" /></button></div>
        <p class="small muted" style="margin:0">Choose what each card shows. Fewer lines fit more leads on screen.</p>
        <div class="card-opts" data-card-opts>
            @foreach (['win' => 'Chance to buy (%)', 'next' => 'Suggested next step', 'prio' => 'Priority (Hot, Warm, Cold)', 'product' => 'What they want', 'phone' => 'Phone number with copy button', 'tags' => 'Tags', 'quiet' => 'Days since they last wrote', 'date' => 'Date created', 'value' => 'Deal value', 'task' => 'Next follow-up', 'owner' => 'Responsible person', 'score' => 'Lead score bar'] as $k => $l)
                <label class="kb-check"><input type="checkbox" value="{{ $k }}" checked> <span>{{ $l }}</span></label>
            @endforeach
        </div>
        <div class="seg sm" role="group" aria-label="Card size" data-card-size><button type="button" data-v="cozy">Comfortable</button><button type="button" data-v="compact">Compact</button></div>
        <div class="row" style="gap:8px;justify-content:flex-end"><button class="btn primary" value="ok">Done</button></div>
    </form>
</dialog>

@if ($canEdit)
{{-- Edit or create a pipeline --}}
<dialog class="pipe-dlg wide" id="stages-dlg" data-save-url="{{ route('pipeline.save') }}" data-delete-url="{{ route('pipeline.delete') }}">
    <div class="stack">
        <div class="row between"><h2 style="margin:0" data-stages-title>Edit pipeline</h2><button class="btn icon sm" type="button" data-close aria-label="Close"><x-icon name="x" /></button></div>
        <div><label class="f">Pipeline name</label><input data-pipe-name maxlength="40" placeholder="e.g. Dealers, Farmers, Export buyers"></div>
        <p class="small muted" style="margin:0">Rename, recolour and reorder the stages, or add your own. "What it means" tells the AI when to move a lead there. The built-in stages keep orders and payments working, so they can be renamed but not removed. Won and Lost always come last.</p>
        <div class="stage-list" data-stage-list></div>
        <button class="btn" type="button" data-add-stage><x-icon name="plus" /> Add a stage</button>
        <div class="row" style="gap:8px"><button class="btn danger" type="button" data-delete-pipe hidden><x-icon name="trash" /> Remove pipeline</button><span class="grow"></span><button class="btn" type="button" data-close>Cancel</button><button class="btn primary" type="button" data-save-stages>Save pipeline</button></div>
    </div>
</dialog>
@endif
<script type="application/json" id="pipes-json">{!! json_encode(['pipes' => $pipelines, 'default' => Pipeline::normalise(Pipeline::DEFAULT), 'current' => $pipe], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
@endsection

@push('scripts')
@php($aiStaff = \App\Models\Agent::where('type', 'ai')->where('enabled', true)->orderByRaw("CASE key WHEN 'sales' THEN 0 WHEN 'followup' THEN 1 ELSE 2 END")->get(['id', 'name', 'title']))
@php($waNums = \App\Models\Channel::where('is_active', true)->orderByRaw("status = 'connected' desc")->orderBy('id')->get(['id', 'name', 'status', 'phone']))
<dialog class="pipe-dlg sai-dlg" id="sai-dlg" data-url="{{ route('leads.startai') }}">
    <form method="dialog" class="stack">
        <div class="row between"><h2 style="margin:0">Start AI on <span data-sai-n>0</span> leads</h2><button class="btn icon sm" value="cancel" aria-label="Close"><x-icon name="x" /></button></div>
        <p class="small muted" style="margin:0">The AI reads each chat, then sends the next message itself and keeps answering. Leads with no chat yet get a first message.</p>
        <div class="sai-two">
            <label class="f">Who talks to them<select id="sai-agent">@foreach ($aiStaff as $a)<option value="{{ $a->id }}">{{ $a->name }} · {{ $a->title }}</option>@endforeach</select></label>
            <label class="f">From which WhatsApp (new chats)<select id="sai-channel">@forelse ($waNums as $ch)<option value="{{ $ch->id }}" {{ $ch->status !== 'connected' ? 'disabled' : '' }}>{{ $ch->name ?: ($ch->phone ? '+'.$ch->phone : 'WhatsApp') }}{{ $ch->status !== 'connected' ? ' (not connected)' : '' }}</option>@empty<option value="">No number connected</option>@endforelse</select></label>
        </div>
        <label class="f">What should the AI aim for?<textarea id="sai-goal" rows="2" maxlength="400" placeholder="e.g. Follow up on the quotation and ask when they want delivery."></textarea></label>
        <div class="sai-chips">
            <button type="button" data-g="Carry on the conversation from where it stopped and move it one step closer to an order.">Carry on</button>
            <button type="button" data-g="Follow up on the price or quotation we shared and ask if they want to place the order.">Follow up on quote</button>
            <button type="button" data-g="Ask how many they need and when, and offer to book the order.">Ask for the order</button>
            <button type="button" data-g="Re-connect politely after the gap, share what is new and ask if they need anything this season.">Re-connect</button>
            <button type="button" data-g="Remind them about the pending payment politely and ask when they can pay.">Payment reminder</button>
        </div>
        <label class="f">Gap between messages<select id="sai-gap"><option value="120">2 minutes</option><option value="180" selected>3 minutes</option><option value="300">5 minutes</option><option value="600">10 minutes</option></select></label>
        <p class="hint" style="margin:0">Only in working hours. Customers who opted out are skipped. To stop, choose More → "I answer these chats".</p>
        <div class="row" style="gap:8px"><span class="grow"></span><button class="btn" value="cancel">Cancel</button><button type="button" class="btn primary" id="sai-go"><x-icon name="bot" /> Start AI</button></div>
    </form>
</dialog>
<script src="{{ asset('assets/leads.js') }}?v=9"></script>
@endpush
