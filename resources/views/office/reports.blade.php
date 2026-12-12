@extends('layouts.app')
@section('title', 'Reports')
@section('subtitle', 'Daily report from your office manager')
@section('actions')
    <form method="post" action="{{ route('reports.now') }}">@csrf<button class="btn primary">Refresh today's report</button></form>
@endsection

@php $money = fn ($n) => '₹'.\App\Pilot\Orders::money(round((float) $n)); @endphp

@section('content')
<div class="stack">
    @forelse ($reports as $r)
        @php $b = json_decode($r->body, true) ?: []; $t = $b['today'] ?? []; $w = $b['week'] ?? []; @endphp
        <details class="card" @if ($loop->first) open @endif>
            <summary class="row" style="cursor:pointer;list-style:none"><span class="ico"><x-icon name="report" /></span><h2 class="grow">{{ $r->title }}</h2><span class="chip">{{ $t['leads'] ?? 0 }} leads</span><span class="chip mint">{{ $t['sales'] ?? 0 }} sales</span><span class="chip sky">{{ $money($t['revenue'] ?? 0) }}</span></summary>
            <div class="grid g4" style="margin-top:16px">
                @foreach ([['Leads', $t['leads'] ?? 0, ($w['leads'] ?? 0).' in 7 days'], ['Sales', $t['sales'] ?? 0, ($w['sales'] ?? 0).' in 7 days'], ['Revenue', $money($t['revenue'] ?? 0), $money($w['revenue'] ?? 0).' in 7 days'], ['Ad spend', $money($t['ad_spend'] ?? 0), $money($w['ad_spend'] ?? 0).' in 7 days'],
                    ['AI messages', $t['ai_messages'] ?? 0, 'sent for you today'], ['Customer messages', $t['customer_messages'] ?? 0, 'received today'], ['Awaiting payment', $t['awaiting_payment'] ?? 0, 'orders'], ['To ship', $t['to_ship'] ?? 0, 'orders']] as [$l, $v, $s])
                    <div class="card flat" style="padding:14px"><div class="small muted">{{ $l }}</div><div class="num" style="font-size:22px;font-weight:650">{{ $v }}</div><div class="tiny muted">{{ $s }}</div></div>
                @endforeach
            </div>
            <div class="grid g2" style="margin-top:16px">
                <div><h3 style="margin-bottom:8px">Manager's note</h3><pre class="out">{{ $b['note'] ?? '' }}</pre></div>
                <div>
                    <h3 style="margin-bottom:8px">Ads</h3>
                    <div class="stack gap-s">@foreach (($b['ads'] ?? []) as $ins)<span class="chip {{ ['good' => 'mint', 'bad' => 'rose', 'warn' => 'amber', 'info' => ''][$ins[0]] ?? '' }}" style="white-space:normal;border-radius:12px;padding:8px 12px">{{ $ins[1] }}</span>@endforeach</div>
                    @if (! empty($b['attention']))
                        <h3 style="margin:14px 0 8px">Needs you</h3>
                        <ul class="small" style="margin:0;padding-left:18px;color:var(--ink-2)">@foreach ($b['attention'] as $x)<li>{{ $x }}</li>@endforeach</ul>
                    @endif
                </div>
            </div>
        </details>
    @empty
        <div class="card empty"><b>No reports yet</b>Press "Refresh today's report" and Arjun will prepare one now.</div>
    @endforelse
</div>
@endsection
