@extends('layouts.app')
@section('title', 'Ads')
@section('subtitle', 'Which ad brought which sale, and what each sale really cost')
@section('actions')
    <div class="seg">@foreach ([7, 30, 90] as $d)<a href="{{ route('ads', ['days' => $d]) }}" class="{{ $days === $d ? 'on' : '' }}">{{ $d }} days</a>@endforeach</div>
    <button class="btn primary" data-open="dlg-ad" data-title="Add ad" data-fill='{"status":"active","platform":"Instagram"}'><x-icon name="plus" /> Add ad</button>
@endsection

@php $money = fn ($n) => $n === null ? '–' : '₹'.\App\Pilot\Orders::money(round($n)); @endphp

@section('content')
<div class="stack" style="gap:16px">
    <div class="card">
        <div class="card-h"><div class="orb sm" style="--c:#b79cf5">V</div><h2>Vihaan's advice</h2></div>
        <div class="stack gap-s">
            @foreach ($insights as $ins)
                <div class="chip {{ ['good' => 'mint', 'bad' => 'rose', 'warn' => 'amber', 'info' => ''][$ins[0]] ?? '' }}" style="white-space:normal;border-radius:12px;padding:10px 14px;font-size:13px;font-weight:500">{{ $ins[1] }}</div>
            @endforeach
        </div>
    </div>

    <div class="card pad0">
        <div class="scroll-x">
            <table class="table">
                <thead><tr><th>Ad</th><th>Ref code</th><th class="r">Spend</th><th class="r">Leads</th><th class="r">Cost per lead</th><th class="r">Sales</th><th class="r">Lead to sale</th><th class="r">Cost per sale</th><th class="r">Revenue</th><th class="r">Return</th><th></th></tr></thead>
                <tbody>
                @forelse ($rows as $r)
                    @php $c = $r['campaign']; $link = $phone ? 'https://wa.me/'.$phone.'?text='.rawurlencode('Hi! I want to know more (Ref: '.$c->ref_code.')') : null; @endphp
                    <tr>
                        <td><b>{{ $c->name }}</b><div class="tiny muted">{{ $c->platform }} · ₹{{ \App\Pilot\Orders::money($c->daily_budget) }}/day · <span style="color:var(--{{ $c->status === 'active' ? 'mint' : 'amber' }})">{{ ucfirst($c->status) }}</span></div></td>
                        <td><span class="chip">{{ $c->ref_code }}</span></td>
                        <td class="r num">{{ $money($r['spend']) }}</td>
                        <td class="r num">{{ $r['leads'] }}</td>
                        <td class="r num">{{ $money($r['cpl']) }}</td>
                        <td class="r num"><b>{{ $r['sales'] }}</b></td>
                        <td class="r num">{{ $r['conv'] !== null ? $r['conv'].'%' : '–' }}</td>
                        <td class="r num">{{ $money($r['cps']) }}</td>
                        <td class="r num">{{ $money($r['revenue']) }}</td>
                        <td class="r num">@if ($r['roas'] !== null)<span class="chip {{ $r['roas'] >= 1 ? 'mint' : 'rose' }}">{{ number_format($r['roas'], 1) }}x</span>@else – @endif</td>
                        <td class="r">
                            <div class="row" style="justify-content:flex-end">
                                <button class="btn sm" data-open="dlg-spend" data-action="{{ route('ads.spend', $c) }}" data-title="Spend for {{ $c->name }}" data-fill='{"date":"{{ now()->toDateString() }}"}'>Add spend</button>
                                <button class="btn sm icon" title="Copy WhatsApp link for this ad" data-copy="{{ $link ?? 'Hi! I want to know more (Ref: '.$c->ref_code.')' }}"><x-icon name="copy" /></button>
                                <button class="btn sm icon" data-open="dlg-ad" data-title="Edit ad" data-fill="{{ json_encode($c->only(['id', 'name', 'platform', 'ref_code', 'keyword', 'daily_budget', 'status'])) }}"><x-icon name="edit" /></button>
                                <form method="post" action="{{ route('ads.delete', $c) }}" data-confirm="Remove this ad from tracking?">@csrf @method('delete')<button class="btn sm icon danger"><x-icon name="trash" /></button></form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="11"><div class="empty"><b>No ads tracked yet</b>Add each ad you run. Pilot gives it a reference code and a WhatsApp link.</div></td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <h2>How ad tracking works</h2>
        <p class="muted" style="margin-top:8px">Each ad gets a short reference code. Press the copy button to get that ad's WhatsApp link and use it as the ad's button link (or put the same text as the pre-filled message of a click-to-WhatsApp ad). When a customer's first message contains the code, the lead and every later order are credited to that ad. Enter what you spent each day and Pilot works out the real cost per sale.@if (! $phone) <b style="color:var(--amber)">Connect a WhatsApp number or add your business phone in Settings to get full links.</b>@endif</p>
    </div>
</div>

<dialog id="dlg-ad">
    <form method="post" action="{{ route('ads.save') }}">
        @csrf
        <input type="hidden" name="id">
        <div class="dh"><h2 data-title="Ad">Ad</h2><button type="button" class="btn icon right" data-close><x-icon name="x" /></button></div>
        <div class="db fields">
            <div class="full"><label class="f">Ad name</label><input type="text" name="name" required placeholder="e.g. Instagram Reel – Diwali offer"></div>
            <div><label class="f">Platform</label><select name="platform"><option>Instagram</option><option>Facebook</option><option>YouTube</option><option>Google</option><option>Other</option></select></div>
            <div><label class="f">Reference code</label><input type="text" name="ref_code" required placeholder="IG02"><div class="hint">Letters and numbers only. Must be different for every ad.</div></div>
            <div><label class="f">Daily budget (₹)</label><input type="number" step="1" name="daily_budget"></div>
            <div><label class="f">Status</label><select name="status"><option value="active">Active</option><option value="paused">Paused</option></select></div>
            <div class="full"><label class="f">Extra keyword (optional)</label><input type="text" name="keyword" placeholder="A phrase unique to this ad's first message"></div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Save ad</button></div>
    </form>
</dialog>

<dialog id="dlg-spend">
    <form method="post" action="">
        @csrf
        <div class="dh"><h2 data-title="Add spend">Add spend</h2><button type="button" class="btn icon right" data-close><x-icon name="x" /></button></div>
        <div class="db fields">
            <div><label class="f">Date</label><input type="date" name="date" required></div>
            <div><label class="f">Amount spent (₹)</label><input type="number" step="0.01" name="amount" required></div>
            <div><label class="f">Clicks (optional)</label><input type="number" name="clicks"></div>
            <div><label class="f">Impressions (optional)</label><input type="number" name="impressions"></div>
            <div class="full hint">Copy these numbers from Meta Ads Manager. Saving the same date again replaces it.</div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Save spend</button></div>
    </form>
</dialog>
@endsection
