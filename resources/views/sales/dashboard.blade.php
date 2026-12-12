@extends('layouts.app')
@section('title', 'Sales dashboard')
@section('subtitle', $label.' · leads, sales, money and people')

@php
    use App\Pilot\Accounts\Books;
    $m = fn ($v) => Books::money((float) $v);
    $maxW = max(1, collect($weekly)->max(fn ($w) => max($w['in'], $w['won'])));
    $maxF = max(1, collect($funnel)->max('n'));
    $maxP = max(1, collect($products)->max('value'));
    $tRev = $people['company']['revenue']; $tWon = $people['company']['won'];
@endphp

@section('actions')
    <div class="seg sd-period" role="group" aria-label="Period">
        @foreach (['today' => 'Today', 'week' => 'Week', 'month' => 'Month', 'last_month' => 'Last month', '90' => '90 days'] as $k => $l)
            <a class="{{ $period === $k ? 'on' : '' }}" href="{{ route('salesdash', ['period' => $k, 'p' => $pipe !== 'main' ? $pipe : null]) }}">{{ $l }}</a>
        @endforeach
    </div>
@endsection

@section('content')
<div class="sd">
    <div class="sd-kpis">
        <div class="card sd-kpi"><span>New leads</span><b class="num">{{ $s['new'] }}</b><small>{{ $s['open'] }} open in all pipelines</small></div>
        <div class="card sd-kpi"><span>Won</span><b class="num">{{ $s['won'] }}</b><small>{{ $s['conversion'] }}% of new leads{{ $s['lost'] ? ' · '.$s['lost'].' lost' : '' }}</small></div>
        <div class="card sd-kpi"><span>Sales</span><b class="num">{{ $m($s['revenue']) }}</b><small>Paid orders + Accounts invoices</small></div>
        <div class="card sd-kpi"><span>Money in</span><b class="num">{{ $m($s['received']) }}</b><small>Receipts and paid orders</small></div>
        <div class="card sd-kpi {{ $s['overdue'] ? 'warn' : '' }}"><span>Customers owe</span><b class="num">{{ $m($s['due']) }}</b><small>{{ $s['overdue'] ? $s['overdue'].' overdue' : 'Nothing overdue' }}</small></div>
        <div class="card sd-kpi"><span>Open pipeline</span><b class="num">{{ $m($s['pipeline_value']) }}</b><small>Deal value of open leads</small></div>
    </div>

    <div class="sd-grid">
        <div class="card sd-wide">
            <div class="sd-h"><h2>Leads in and won, by week</h2><span class="sd-legend"><i class="a"></i>New <i class="b"></i>Won</span></div>
            <svg class="sd-bars" viewBox="0 0 {{ count($weekly) * 56 }} 170" role="img" aria-label="Leads in and won per week for 12 weeks" preserveAspectRatio="none">
                @foreach ($weekly as $i => $w)
                    @php $h1 = round($w['in'] / $maxW * 130); $h2 = round($w['won'] / $maxW * 130); $x = $i * 56 + 10; @endphp
                    <rect class="a" x="{{ $x }}" y="{{ 140 - $h1 }}" width="16" height="{{ max(1, $h1) }}" rx="3"><title>{{ $w['label'] }}: {{ $w['in'] }} new</title></rect>
                    <rect class="b" x="{{ $x + 19 }}" y="{{ 140 - $h2 }}" width="16" height="{{ max(1, $h2) }}" rx="3"><title>{{ $w['label'] }}: {{ $w['won'] }} won</title></rect>
                    <text x="{{ $x + 18 }}" y="160" text-anchor="middle">{{ $w['label'] }}</text>
                    @if ($w['in'])<text class="v" x="{{ $x + 8 }}" y="{{ 136 - $h1 }}" text-anchor="middle">{{ $w['in'] }}</text>@endif
                @endforeach
            </svg>
        </div>

        <div class="card">
            <div class="sd-h"><h2>This month's target</h2>@if ($canEdit)<button type="button" class="btn sm" data-open-targets>Set targets</button>@endif</div>
            @if ($tRev || $tWon)
                @if ($tRev)@php $pc = min(100, round($monthRevenue * 100 / $tRev)); @endphp
                    <div class="sd-goal"><div class="row between"><span>Sales</span><b>{{ $m($monthRevenue) }} <small class="muted">of {{ $m($tRev) }}</small></b></div><div class="sd-meter"><i style="width:{{ $pc }}%"></i></div><small class="muted">{{ $pc }}% · {{ now()->daysInMonth - now()->day }} days left</small></div>@endif
                @if ($tWon)@php $pc2 = min(100, round($monthWon * 100 / $tWon)); @endphp
                    <div class="sd-goal"><div class="row between"><span>Deals won</span><b>{{ $monthWon }} <small class="muted">of {{ $tWon }}</small></b></div><div class="sd-meter"><i style="width:{{ $pc2 }}%"></i></div></div>@endif
            @else
                <p class="small muted">No target set for {{ now()->format('F') }}. {{ $canEdit ? 'Set one for the company and each person to see progress here and on the leaderboard.' : 'The Director can set one.' }}</p>
            @endif
        </div>

        <div class="card">
            <div class="sd-h"><h2>Pipeline now</h2>
                @if (count($pipelines) > 1)<select onchange="location.href='{{ route('salesdash', ['period' => $period]) }}&p='+this.value" aria-label="Pipeline">@foreach ($pipelines as $p)<option value="{{ $p['key'] }}" @selected($p['key'] === $pipe)>{{ $p['name'] }}</option>@endforeach</select>@endif</div>
            <div class="sd-funnel">
                @foreach ($funnel as $f)
                    <div class="sd-frow" data-c="{{ $f['color'] }}"><span class="truncate">{{ $f['label'] }}</span><div class="sd-fbar"><i style="width:{{ max(2, round($f['n'] / $maxF * 100)) }}%"></i></div><b class="num">{{ $f['n'] }}</b><small class="muted" title="Average days in this stage">{{ $f['n'] ? $f['avg_days'].'d' : '' }}</small></div>
                @endforeach
            </div>
            <a class="small" href="{{ route('leads', $pipe !== 'main' ? ['p' => $pipe] : []) }}">Open the pipeline →</a>
        </div>

        <div class="card">
            <div class="sd-h"><h2>Where leads came from</h2></div>
            <table class="sd-t"><thead><tr><th>Source</th><th class="r">Leads</th><th class="r">Won</th><th class="r">Rate</th><th class="r">Value</th></tr></thead><tbody>
                @forelse ($sources as $r)<tr><td>{{ $r['source'] }}</td><td class="r num">{{ $r['n'] }}</td><td class="r num">{{ $r['won'] }}</td><td class="r num">{{ $r['rate'] }}%</td><td class="r num">{{ $r['value'] ? $m($r['value']) : '' }}</td></tr>
                @empty<tr><td colspan="5" class="muted">No leads in this period.</td></tr>@endforelse
            </tbody></table>
        </div>

        <div class="card">
            <div class="sd-h"><h2>Best-selling products</h2></div>
            <div class="sd-prod">
                @forelse ($products as $p)
                    <div class="sd-prow"><span class="truncate" title="{{ $p['name'] }}">{{ $p['name'] }}</span><div class="sd-fbar"><i style="width:{{ max(2, round($p['value'] / $maxP * 100)) }}%"></i></div><b class="num">{{ $m($p['value']) }}</b><small class="muted num">{{ rtrim(rtrim(number_format($p['qty'], 2), '0'), '.') }}</small></div>
                @empty
                    <p class="small muted">No sales in this period yet. Orders and Accounts invoices show up here.</p>
                @endforelse
            </div>
        </div>

        <div class="card sd-wide">
            <div class="sd-h"><h2>Team this month</h2><span class="tiny muted">Leads given to each person, deals won and their value</span></div>
            <table class="sd-t"><thead><tr><th>#</th><th>Person</th><th class="r">New leads</th><th class="r">Open now</th><th class="r">Won</th><th class="r">Won value</th><th>Target</th></tr></thead><tbody>
                @forelse ($people['rows'] as $i => $r)
                    @php $tp = $r['target_rev'] ? min(100, round($r['value'] * 100 / $r['target_rev'])) : ($r['target_won'] ? min(100, round($r['won'] * 100 / $r['target_won'])) : null); @endphp
                    <tr><td class="muted">{{ $i + 1 }}</td><td><b>{{ $r['name'] }}</b>@if ($r['ai']) <span class="chip sky">AI</span>@endif</td><td class="r num">{{ $r['leads'] }}</td><td class="r num">{{ $r['open'] }}</td><td class="r num">{{ $r['won'] }}</td><td class="r num">{{ $r['value'] ? $m($r['value']) : '' }}</td>
                        <td style="min-width:160px">@if ($tp !== null)<div class="sd-meter sm"><i style="width:{{ $tp }}%"></i></div><small class="muted">{{ $tp }}% of {{ $r['target_rev'] ? $m($r['target_rev']) : $r['target_won'].' deals' }}</small>@else<span class="tiny muted">No target</span>@endif</td></tr>
                @empty<tr><td colspan="7" class="muted">No team members yet.</td></tr>@endforelse
            </tbody></table>
        </div>

        <div class="card">
            <div class="sd-h"><h2>Customers who owe</h2>@if (auth()->user()->allows('accounts'))<a class="small" href="{{ route('accounts') }}">Accounts →</a>@endif</div>
            @forelse ($s['due_list'] as $d)
                <div class="sd-due"><div class="grow"><b>{{ $d['party'] }}</b><div class="tiny muted">{{ count($d['bills']) }} open bill{{ count($d['bills']) === 1 ? '' : 's' }}{{ $d['oldest_overdue'] ? ' · '.$d['oldest_overdue'].' days overdue' : ' · not due yet' }}</div></div>
                    <b class="num {{ $d['oldest_overdue'] ? 'bad' : '' }}">{{ $m($d['balance']) }}</b>
                    @if (auth()->user()->allows('accounts') && $d['phone'])<button type="button" class="btn sm" data-remind="{{ $d['party_id'] }}" title="Send a polite payment reminder on WhatsApp now">Remind</button>@endif</div>
            @empty
                <p class="small muted">Nobody owes money in Accounts.</p>
            @endforelse
        </div>

        <div class="card">
            <div class="sd-h"><h2>Stuck for a week or more</h2></div>
            @forelse ($stuck as $l)
                <a class="sd-due" href="{{ $l['chat'] ?? route('leads', $l['pipe'] ? ['p' => $l['pipe']] : []) }}"><div class="grow"><b>{{ $l['name'] }}</b><div class="tiny muted">{{ $l['stage'] }}{{ $l['value'] ? ' · '.$m($l['value']) : '' }}</div></div><span class="chip amber">{{ $l['days'] }} days</span></a>
            @empty
                <p class="small muted">No lead has sat in one stage for a week. Good flow.</p>
            @endforelse
        </div>

        <div class="card">
            <div class="sd-h"><h2>Tonight's summary</h2><a class="small" href="{{ route('followups') }}">Settings →</a></div>
            <p class="tiny muted" style="margin-top:0">What Pilot sends to your WhatsApp at {{ (int) \App\Pilot\Settings::get('digest_hour', 20) - 12 }} PM when "Evening summary" is on in Follow-ups.</p>
            <pre class="sd-digest" data-digest>Loading…</pre>
        </div>
    </div>
</div>

@if ($canEdit)
<dialog class="pipe-dlg" id="targets-dlg" data-url="{{ route('salesdash.targets') }}">
    <form method="dialog" class="stack" data-targets>
        <div class="row between"><h2 style="margin:0">Targets for {{ now()->format('F Y') }}</h2><button class="btn icon sm" value="cancel" aria-label="Close"><x-icon name="x" /></button></div>
        <table class="sd-t"><thead><tr><th></th><th>Sales (₹)</th><th>Deals won</th></tr></thead><tbody>
            <tr data-agent=""><td><b>Whole company</b></td><td><input type="number" min="0" step="1000" value="{{ $tRev ?: '' }}" data-rev></td><td><input type="number" min="0" value="{{ $tWon ?: '' }}" data-won></td></tr>
            @foreach ($people['rows'] as $r)<tr data-agent="{{ $r['id'] }}"><td>{{ $r['name'] }}</td><td><input type="number" min="0" step="1000" value="{{ $r['target_rev'] ?: '' }}" data-rev></td><td><input type="number" min="0" value="{{ $r['target_won'] ?: '' }}" data-won></td></tr>@endforeach
        </tbody></table>
        <div class="row" style="gap:8px;justify-content:flex-end"><button class="btn" value="cancel">Cancel</button><button class="btn primary" value="save">Save targets</button></div>
    </form>
</dialog>
@endif
@endsection

@push('head')
<style>
.sd { display: flex; flex-direction: column; gap: 16px; }
.sd-period a { padding: 6px 11px; font-size: 13px; text-decoration: none; }
.sd-kpis { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 12px; }
.sd-kpi { display: flex; flex-direction: column; gap: 4px; padding: 14px 16px; }
.sd-kpi span { font-size: 12.5px; color: var(--muted); }
.sd-kpi b { font-size: 24px; font-weight: 650; letter-spacing: -.02em; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.sd-kpi small { font-size: 12px; color: var(--muted); }
.sd-kpi.warn b { color: var(--rose); }
.sd-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; align-items: start; }
.sd-wide { grid-column: span 2; }
.sd-h { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 12px; }
.sd-h h2 { margin: 0; font-size: 15px; white-space: nowrap; }
.sd-h select { height: 30px; font-size: 13px; max-width: 150px; min-width: 0; padding-top: 0; padding-bottom: 0; }
.sd-legend { font-size: 12px; color: var(--muted); display: inline-flex; align-items: center; gap: 6px; }
.sd-legend i { width: 10px; height: 10px; border-radius: 3px; display: inline-block; } .sd-legend i.a { background: rgb(var(--acc) / .35); } .sd-legend i.b { background: var(--mint); margin-left: 8px; }
.sd-bars { width: 100%; height: 190px; }
.sd-bars rect.a { fill: rgb(var(--acc) / .35); } .sd-bars rect.b { fill: var(--mint); }
.sd-bars text { font-size: 9.5px; fill: var(--muted); } .sd-bars text.v { font-size: 9px; fill: var(--ink); }
.sd-goal { display: flex; flex-direction: column; gap: 6px; margin-bottom: 14px; font-size: 13.5px; }
.sd-meter { height: 8px; border-radius: 4px; background: var(--glass-2); overflow: hidden; } .sd-meter.sm { height: 6px; margin-bottom: 3px; }
.sd-meter i { display: block; height: 100%; border-radius: inherit; background: var(--mint); transition: width .6s cubic-bezier(.22, 1, .36, 1); }
.sd-funnel, .sd-prod { display: flex; flex-direction: column; gap: 8px; margin-bottom: 10px; }
.sd-frow, .sd-prow { display: grid; grid-template-columns: 112px minmax(0, 1fr) 54px 34px; align-items: center; gap: 8px; font-size: 13px; }
.sd-prow { grid-template-columns: 120px minmax(0, 1fr) 82px 38px; }
.sd-fbar { height: 10px; border-radius: 5px; background: var(--glass-2); overflow: hidden; } .sd-fbar i { display: block; height: 100%; background: var(--sc, var(--mint)); border-radius: inherit; }
.sd-frow b, .sd-prow b { text-align: right; font-weight: 600; } .sd-frow small, .sd-prow small { text-align: right; }
.sd-t { width: 100%; border-collapse: collapse; font-size: 13px; }
.sd-t th { text-align: left; font-size: 12px; font-weight: 600; color: var(--muted); padding: 6px 8px; border-bottom: 1px solid var(--line); white-space: nowrap; }
.sd-t td { padding: 8px; border-bottom: 1px solid var(--line); } .sd-t tr:last-child td { border-bottom: 0; }
.sd-t .r { text-align: right; } .sd-t input { width: 100%; }
.sd-due { display: flex; align-items: center; gap: 10px; padding: 8px 0; border-bottom: 1px solid var(--line); text-decoration: none; color: inherit; font-size: 13.5px; }
.sd-due:last-child { border-bottom: 0; } .sd-due .bad { color: var(--rose); }
.sd-digest { white-space: pre-wrap; font: 12.5px/1.5 var(--font, inherit); background: var(--glass); border-radius: 10px; padding: 12px; margin: 0; max-height: 260px; overflow: auto; }
@media (max-width: 1280px) { .sd-kpis { grid-template-columns: repeat(3, minmax(0, 1fr)); } .sd-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 760px) { .sd-kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); } .sd-grid { grid-template-columns: 1fr; } .sd-wide { grid-column: auto; } }
</style>
@endpush

@push('scripts')
<script>
(function () {
  fetch(@json(route('salesdash.digest')), { headers: { Accept: 'application/json' } }).then((r) => r.json()).then((j) => { document.querySelector('[data-digest]').textContent = j.text.replace(/\*/g, ''); });
  document.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-remind]'); if (!b) return;
    if (!confirm('Send a payment reminder on WhatsApp now?')) return;
    b.disabled = true;
    const res = await pilot.post(@json(route('salesdash.remind')), { party: b.dataset.remind });
    const j = await res.json().catch(() => ({}));
    if (res.ok) { b.textContent = 'Sent'; pilot.toast('Reminder sent.'); } else { b.disabled = false; pilot.toast(j.error || 'Could not send.', true); }
  });
  const dlg = document.getElementById('targets-dlg');
  document.querySelector('[data-open-targets]')?.addEventListener('click', () => dlg.showModal());
  dlg?.addEventListener('close', async () => {
    if (dlg.returnValue !== 'save') return;
    const rows = [...dlg.querySelectorAll('tr[data-agent]')].map((tr) => ({ agent_id: tr.dataset.agent ? Number(tr.dataset.agent) : null, revenue: Number(tr.querySelector('[data-rev]').value || 0), won: Number(tr.querySelector('[data-won]').value || 0) }));
    const res = await pilot.post(dlg.dataset.url, { month: @json(now()->format('Y-m')), rows });
    if (res.ok) { pilot.toast('Targets saved.'); setTimeout(() => location.reload(), 350); } else pilot.toast('Could not save the targets.', true);
  });
})();
</script>
@endpush
