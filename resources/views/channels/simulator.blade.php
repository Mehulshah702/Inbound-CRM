@extends('layouts.app')
@section('title', 'Test phone')
@section('subtitle', 'Play the customer. No real WhatsApp message is sent.')

@php $current = $phone ?: '9198'.random_int(10000000, 99999999); @endphp

@section('content')
<div class="grid g-main" style="grid-template-columns:minmax(0,1fr) 400px">
    <div class="stack" style="gap:16px">
        <div class="card stack">
            <h2>Who is messaging?</h2>
            <form method="get" class="fields">
                <div><label class="f">Customer's number</label><input type="text" name="phone" value="{{ $current }}" required></div>
                <div><label class="f">Customer's WhatsApp name</label><input type="text" name="name" value="{{ $contact?->name ?? request('name') }}" placeholder="e.g. Rahul"></div>
                <div class="full"><button class="btn">Switch customer</button> <a class="btn" href="{{ route('simulator') }}">New customer</a></div>
            </form>
            @if ($people->count())
                <div class="row wrap">@foreach ($people as $p)<a class="chip {{ $contact && $contact->id === $p->id ? 'mint' : '' }}" href="{{ route('simulator', ['phone' => $p->phone]) }}">{{ $p->name ?: '+'.$p->phone }}</a>@endforeach</div>
            @endif
        </div>

        <div class="card stack">
            <h2>Start like a real ad lead</h2>
            <p class="small muted">Tap an ad to send its pre-filled first message. The lead is then credited to that ad.</p>
            <div class="row wrap">
                @foreach ($campaigns as $c)
                    <button class="btn sm" data-quick="Hi! I want to know more (Ref: {{ $c->ref_code }})"><x-icon name="ads" /> {{ $c->name }}</button>
                @endforeach
            </div>
            <h3 style="margin-top:6px">Things to try</h3>
            <div class="row wrap">
                @foreach (['price kitna hai?', 'Is it original?', 'I want to order', 'Can I get 20% discount?', 'COD available?', 'I want to talk to a person', 'My product came damaged', 'Where is my order?', 'STOP'] as $t)
                    <button class="chip" style="cursor:pointer" data-quick="{{ $t }}">{{ $t }}</button>
                @endforeach
            </div>
        </div>

        <div class="card">
            <h2>What happens behind the scenes</h2>
            <ul class="small muted" style="padding-left:18px;margin:10px 0 0;display:grid;gap:8px">
                <li>The message lands in <a href="{{ route('inbox') }}" style="color:var(--mint)">Inbox</a> and a lead is created under <a href="{{ route('leads') }}" style="color:var(--mint)">Leads</a>.</li>
                <li>The AI waits {{ \App\Pilot\Settings::get('reply_delay_seconds') }} seconds (so the customer can finish typing), then replies with a typing gap between bubbles.</li>
                <li>Orders, tickets, approvals and follow-ups are created exactly as they would be on a real number.</li>
            </ul>
        </div>
    </div>

    <div>
        <div class="phone">
            <div class="screen">
                <div class="bar"><div class="orb sm" style="--c:#54c8ff">{{ mb_substr(\App\Pilot\Settings::get('business_name'), 0, 1) }}</div><div><b>{{ \App\Pilot\Settings::get('business_name') }}</b><div class="tiny muted">online</div></div></div>
                <div class="thread" id="sim" data-thread="{{ route('simulator.thread', ['phone' => $current]) }}"></div>
                <form class="composer" id="sim-form" data-send="{{ route('simulator.send') }}" data-target="#sim">
                    <input type="hidden" name="phone" value="{{ $current }}">
                    <input type="hidden" name="name" value="{{ $contact?->name ?? request('name') }}">
                    <textarea name="text" placeholder="Message" rows="1"></textarea>
                    <button class="btn primary icon" style="width:44px;height:44px"><x-icon name="send" /></button>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
document.querySelectorAll('[data-quick]').forEach((b) => b.addEventListener('click', () => {
  const form = document.getElementById('sim-form'); form.querySelector('textarea').value = b.dataset.quick; form.requestSubmit();
}));
</script>
@endpush
