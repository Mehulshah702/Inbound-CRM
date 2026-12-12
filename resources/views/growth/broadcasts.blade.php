@extends('layouts.app')
@section('title', 'Broadcasts')
@section('subtitle', 'One message to many customers, sent slowly to keep your number safe')
@section('actions')
    <button class="btn primary" data-open="dlg-bc"><x-icon name="plus" /> New broadcast</button>
@endsection

@php $seg = ['customers' => 'Customers who bought', 'leads_open' => 'Open leads', 'all' => 'Everyone']; @endphp

@section('content')
<div class="stack" style="gap:16px">
    <div class="card" style="border-color:rgba(242,179,107,.3)">
        <div class="row" style="align-items:flex-start"><x-icon name="alert" style="color:var(--amber);margin-top:2px" />
            <p class="small" style="color:var(--ink-2)">Your number is linked the same way as WhatsApp Web, not through the official business API. WhatsApp can restrict numbers that send bulk messages to people who did not ask for them. Pilot limits sending to {{ \App\Pilot\Settings::get('broadcast_per_minute') }} a minute and {{ \App\Pilot\Settings::get('broadcast_per_day') }} a day, only messages people who have chatted with you, and skips anyone who replied STOP. Keep broadcasts rare and useful.</p></div>
    </div>
    <div class="card pad0">
        <table class="table">
            <thead><tr><th>Broadcast</th><th>Sent to</th><th>Progress</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @forelse ($broadcasts as $b)
                <tr>
                    <td><b>{{ $b->name }}</b><div class="small muted">{{ \Illuminate\Support\Str::limit($b->message, 90) }}</div></td>
                    <td>{{ $seg[$b->segment] ?? $b->segment }}</td>
                    <td class="num" style="min-width:140px">{{ $b->sent }} / {{ $b->total }}<div class="meter" style="margin-top:6px"><i style="width:{{ $b->total ? round($b->sent * 100 / $b->total) : 0 }}%"></i></div></td>
                    <td><span class="chip {{ ['sending' => 'sky', 'done' => 'mint', 'cancelled' => 'rose'][$b->status] ?? '' }}">{{ ucfirst($b->status) }}</span></td>
                    <td class="r">@if ($b->status === 'sending')<form method="post" action="{{ route('broadcasts.cancel', $b) }}">@csrf<button class="btn sm danger">Stop</button></form>@endif</td>
                </tr>
            @empty
                <tr><td colspan="5"><div class="empty"><b>No broadcasts yet</b>Good for reorder offers and festival greetings to past customers.</div></td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

<dialog id="dlg-bc">
    <form method="post" action="{{ route('broadcasts.save') }}" data-confirm="Start sending this broadcast now?">
        @csrf
        <div class="dh"><h2>New broadcast</h2><button type="button" class="btn icon right" data-close><x-icon name="x" /></button></div>
        <div class="db stack">
            <div><label class="f">Name (only you see this)</label><input type="text" name="name" required placeholder="e.g. Diwali reorder offer"></div>
            <div><label class="f">Send to</label><select name="segment">@foreach ($seg as $k => $v)<option value="{{ $k }}">{{ $v }} ({{ $sizes[$k] }})</option>@endforeach</select></div>
            <div><label class="f">Message</label><textarea name="message" required style="min-height:140px" placeholder="Hello {name}! …">Hello {name}! </textarea><div class="hint">{name} becomes the customer's first name. Ask Tara in Content studio to draft one for you.</div></div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Start sending</button></div>
    </form>
</dialog>
@endsection
