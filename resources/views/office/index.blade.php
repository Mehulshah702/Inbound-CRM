@extends('layouts.app')
@section('title', 'Overview')
@section('subtitle', now()->format('l, d M Y').' · '.\App\Pilot\Settings::get('business_name'))
@section('actions')
    <button class="btn primary task-btn" data-open="dlg-task" title="Assign a task"><x-icon name="plus" /> Task</button>
@endsection

@php
    $money = fn ($n) => '₹'.\App\Pilot\Orders::money(round($n));
    $maxF = max(1, max($funnel));
    $maxT = max(1, collect($trend)->max(fn ($t) => max($t['leads'], $t['sales'])));
    $W = 640; $H = 170; $step = $W / (count($trend) - 1);
    $line = fn ($key) => collect($trend)->map(fn ($t, $i) => round($i * $step, 1).','.round($H - 14 - ($t[$key] / $maxT) * ($H - 34), 1))->implode(' ');
@endphp

@section('content')
<div class="stack" style="gap:16px">
    <div class="grid g4">
        <div class="card kpi"><div class="l"><span class="ico"><x-icon name="leads" /></span> New leads today</div><div class="v num">{{ $today['leads'] }}</div><div class="s">{{ $week['leads'] }} in the last 7 days</div></div>
        <div class="card kpi" style="--glow:rgba(242,179,107,.28)"><div class="l"><span class="ico" style="color:var(--amber)"><x-icon name="orders" /></span> Sales today</div><div class="v num">{{ $today['sales'] }}</div><div class="s">{{ $week['conversion'] }}% of leads bought this week</div></div>
        <div class="card kpi" style="--glow:rgba(107,197,242,.26)"><div class="l"><span class="ico" style="color:var(--sky)"><x-icon name="rupee" /></span> Revenue today</div><div class="v num">{{ $money($today['revenue']) }}</div><div class="s">{{ $money($week['revenue']) }} this week</div></div>
        <div class="card kpi" style="--glow:rgba(183,156,245,.26)"><div class="l"><span class="ico" style="color:var(--violet)"><x-icon name="ads" /></span> Ad cost per sale</div><div class="v num">{{ $week['cost_per_sale'] !== null ? $money($week['cost_per_sale']) : '–' }}</div><div class="s">{{ $money($week['ad_spend']) }} ad spend this week</div></div>
    </div>

    <div class="card pad0">
        <div class="flow">
            @foreach ($funnel as $label => $n)
                <div><div class="small muted">{{ $label }}</div><div class="n num">{{ $n }}</div><div class="bar"><i style="width:{{ round($n * 100 / $maxF) }}%"></i></div></div>
            @endforeach
        </div>
    </div>

    <div>
        <div class="row between" style="margin:6px 2px 12px"><h2>Your AI team</h2><span class="small muted">{{ $week['ai_messages'] }} messages handled by AI this week</span></div>
        <div class="grid g4">
            @foreach ($agents as $a)
                <a class="card desk" href="{{ route('agent', $a) }}" data-agent="{{ $a->id }}">
                    <div class="row">
                        <div class="orb {{ $a->live ? 'live' : '' }} {{ $a->enabled ? '' : 'off' }}" style="--c:{{ $a->color }}">{{ mb_substr($a->name, 0, 1) }}</div>
                        <div class="grow"><h3 class="truncate">{{ $a->name }}</h3><div class="small muted truncate">{{ $a->title }}</div></div>
                        <span class="chip {{ $a->enabled ? 'mint' : '' }}" style="flex-shrink:0;align-self:flex-start">{{ $a->enabled ? 'On duty' : 'Off' }}</span>
                    </div>
                    <div class="status">{{ $a->status_text ?: 'Ready for work' }}</div>
                    <div class="meta"><span><b class="num" data-actions>{{ $a->today_actions }}</b>actions today</span><span><b class="num" data-queued>{{ $a->queued }}</b>tasks in queue</span></div>
                </a>
            @endforeach
            <button class="card desk" data-open="dlg-task" style="border-style:dashed;align-items:center;justify-content:center;cursor:pointer;color:var(--muted);font:inherit;min-height:170px">
                <span class="ico"><x-icon name="plus" /></span><span>Assign a task to anyone</span>
            </button>
        </div>
    </div>

    <div class="grid g-main">
        <div class="stack" style="gap:16px">
            <div class="card">
                <div class="card-h"><h2>Leads and sales, last 14 days</h2><div class="legend right"><span><i style="background:var(--mint)"></i>Leads</span><span><i style="background:var(--amber)"></i>Sales</span></div></div>
                <svg class="chart" viewBox="-6 0 {{ $W + 12 }} {{ $H + 16 }}" preserveAspectRatio="none" role="img" aria-label="Leads and sales per day">
                    <defs><linearGradient id="gl" x1="0" x2="0" y1="0" y2="1"><stop offset="0" style="stop-color:var(--mint)" stop-opacity=".35"/><stop offset="1" style="stop-color:var(--mint)" stop-opacity="0"/></linearGradient></defs>
                    @for ($g = 0; $g < 4; $g++)<line x1="0" x2="{{ $W }}" y1="{{ 20 + $g * 45 }}" y2="{{ 20 + $g * 45 }}" style="stroke:var(--line)"/>@endfor
                    <polygon points="0,{{ $H - 14 }} {{ $line('leads') }} {{ $W }},{{ $H - 14 }}" fill="url(#gl)"/>
                    <polyline points="{{ $line('leads') }}" fill="none" style="stroke:var(--mint)" stroke-width="2.2" stroke-linejoin="round" vector-effect="non-scaling-stroke"/>
                    <polyline points="{{ $line('sales') }}" fill="none" stroke="#f2b36b" stroke-width="2.2" stroke-linejoin="round" vector-effect="non-scaling-stroke"/>
                    @foreach ($trend as $i => $t)@if ($i % 3 === 1)<text x="{{ round($i * $step, 1) }}" y="{{ $H + 10 }}" text-anchor="middle">{{ $t['label'] }}</text>@endif @endforeach
                </svg>
            </div>

            <div class="card">
                <div class="card-h"><h2>Manager's note</h2>@if ($report)<span class="chip">{{ \Carbon\Carbon::parse($report->date)->format('d M') }}</span>@endif<a class="btn sm right" href="{{ route('reports') }}">All reports</a></div>
                @if ($report)
                    @php $b = json_decode($report->body, true); @endphp
                    <pre class="out">{{ $b['note'] ?? '' }}</pre>
                    <div class="row wrap" style="margin-top:14px">
                        @foreach (($b['ads'] ?? []) as $ins)<span class="chip {{ ['good' => 'mint', 'bad' => 'rose', 'warn' => 'amber', 'info' => ''][$ins[0]] ?? '' }}" style="white-space:normal">{{ $ins[1] }}</span>@endforeach
                    </div>
                @else
                    <p class="muted">Arjun writes a report every morning at {{ \App\Pilot\Settings::get('report_hour') }}:00. You can also ask for one now from Reports.</p>
                @endif
            </div>
        </div>

        <div class="stack" style="gap:16px">
            <div class="card">
                <div class="card-h"><h2>Needs you</h2><span class="chip amber right">{{ count($attention) }}</span></div>
                <div class="stack gap-s attn">
                    @forelse ($attention as $item)
                        <a href="{{ $item['url'] }}"><x-icon name="alert" /><span class="grow">{{ $item['text'] }}</span><x-icon name="arrow" style="color:var(--muted)" /></a>
                    @empty
                        <div class="empty" style="padding:18px"><b>All clear</b>Your team has everything under control.</div>
                    @endforelse
                </div>
            </div>
            <div class="card">
                <div class="card-h"><h2>Live activity</h2><span class="dot right"></span></div>
                <div class="feed" id="feed" style="max-height:470px;overflow-y:auto">@include('office._feed')</div>
            </div>
        </div>
    </div>
</div>

@include('office._taskdialog', ['agents' => $agents])
@endsection
