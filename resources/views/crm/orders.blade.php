@extends('layouts.app')
@section('title', 'Orders')
@section('subtitle', 'Every status change is sent to the customer on WhatsApp automatically')
@section('actions')
    <div class="seg">
        @foreach (['open' => 'Open', 'awaiting_payment' => 'Awaiting payment', 'delivered' => 'Delivered', 'all' => 'All'] as $key => $label)
            <a href="{{ route('orders', ['s' => $key]) }}" class="{{ $status === $key ? 'on' : '' }}">{{ $label }}</a>
        @endforeach
    </div>
@endsection

@php
    $tone = ['awaiting_payment' => 'amber', 'confirmed' => 'sky', 'packed' => 'sky', 'shipped' => 'mint', 'delivered' => 'mint', 'cancelled' => 'rose', 'refunded' => 'rose'];
@endphp

@section('content')
<div class="card pad0">
    <div class="scroll-x">
        <table class="table">
            <thead><tr><th>Order</th><th>Customer</th><th>Items</th><th class="r">Amount</th><th>Payment</th><th>Status</th><th>From ad</th><th class="r">Next step</th></tr></thead>
            <tbody>
            @forelse ($orders as $o)
                <tr>
                    <td><b>{{ $o->number }}</b><div class="tiny muted">{{ $o->created_at->format('d M, H:i') }}</div></td>
                    <td>{{ $o->customer_name ?: $o->contact->name }}<div class="tiny muted">{{ \Illuminate\Support\Str::limit($o->address, 44) }} {{ $o->pincode }}</div></td>
                    <td class="small">@foreach ($o->items as $i){{ $i->name }} × {{ $i->qty }}@if (! $loop->last)<br>@endif @endforeach</td>
                    <td class="r num"><b>₹{{ \App\Pilot\Orders::money($o->total) }}</b>@if ($o->discount > 0)<div class="tiny muted">−₹{{ \App\Pilot\Orders::money($o->discount) }} off</div>@endif</td>
                    <td><span class="chip">{{ strtoupper($o->payment_method) }}</span> <span class="chip {{ $o->payment_status === 'paid' ? 'mint' : 'amber' }}">{{ ucfirst($o->payment_status) }}</span></td>
                    <td><span class="chip {{ $tone[$o->status] ?? '' }}">{{ ucfirst(str_replace('_', ' ', $o->status)) }}</span>@if ($o->tracking_no)<div class="tiny muted" style="margin-top:4px">{{ $o->courier }} · {{ $o->tracking_no }}</div>@endif</td>
                    <td class="small muted">{{ $o->campaign?->name ?? '–' }}</td>
                    <td class="r">
                        @if (auth()->user()->allows('accounts'))<div class="row" style="gap:6px;justify-content:flex-end;margin-bottom:6px"><a class="btn sm" href="{{ route('accounts', ['make' => 'pi', 'order' => $o->id]) }}" title="Make a proforma invoice from this order"><x-icon name="rupee" /> PI</a><a class="btn sm" href="{{ route('accounts', ['make' => 'invoice', 'order' => $o->id]) }}" title="Make a tax invoice from this order">Invoice</a></div>@endif
                        <div class="row" style="justify-content:flex-end">
                            @if ($o->status === 'awaiting_payment')
                                <form method="post" action="{{ route('orders.action', $o) }}">@csrf<button class="btn sm primary" name="action" value="paid">Mark paid</button></form>
                            @elseif (in_array($o->status, ['confirmed', 'packed']))
                                @if ($o->status === 'confirmed')<form method="post" action="{{ route('orders.action', $o) }}">@csrf<button class="btn sm" name="action" value="packed">Packed</button></form>@endif
                                <button class="btn sm primary" data-open="dlg-ship" data-action="{{ route('orders.action', $o) }}" data-title="Ship {{ $o->number }}">Ship</button>
                            @elseif ($o->status === 'shipped')
                                <form method="post" action="{{ route('orders.action', $o) }}">@csrf<button class="btn sm primary" name="action" value="delivered">Mark delivered</button></form>
                            @endif
                            @if (in_array($o->status, ['awaiting_payment', 'confirmed', 'packed']))
                                <form method="post" action="{{ route('orders.action', $o) }}" data-confirm="Cancel order {{ $o->number }}? The customer will be told on WhatsApp.">@csrf<button class="btn sm danger" name="action" value="cancel">Cancel</button></form>
                            @elseif (in_array($o->status, ['shipped', 'delivered']) && $o->payment_status === 'paid')
                                <form method="post" action="{{ route('orders.action', $o) }}" data-confirm="Mark {{ $o->number }} as refunded? Send the money yourself first; this only updates the order and tells the customer.">@csrf<button class="btn sm danger" name="action" value="refund">Refund</button></form>
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="8"><div class="empty"><b>No orders here yet</b>When a customer confirms an order on WhatsApp, it appears here.</div></td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

<dialog id="dlg-ship">
    <form method="post" action="">
        @csrf
        <input type="hidden" name="action" value="ship" data-default="ship">
        <div class="dh"><h2 data-title="Ship order">Ship order</h2><button type="button" class="btn icon right" data-close><x-icon name="x" /></button></div>
        <div class="db fields">
            <div><label class="f">Courier</label><input type="text" name="courier" required placeholder="e.g. Delhivery"></div>
            <div><label class="f">Tracking number</label><input type="text" name="tracking_no" required></div>
            <div class="full hint">The customer gets the courier name and tracking number on WhatsApp.</div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Mark shipped</button></div>
    </form>
</dialog>
@endsection
