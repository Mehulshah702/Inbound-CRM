@extends('layouts.app')
@section('title', 'Support')
@section('subtitle', 'Complaints, returns and questions raised by your support employee')

@section('content')
<div class="stack">
    @forelse ($tickets as $t)
        <div class="card">
            <div class="row wrap">
                <span class="chip {{ $t->status === 'open' ? 'amber' : 'mint' }}">{{ ucfirst($t->status) }}</span>
                <span class="chip {{ $t->category === 'complaint' ? 'rose' : '' }}">{{ ucfirst($t->category) }}</span>
                <h2 class="grow">{{ $t->subject }}</h2>
                <span class="small muted">{{ $t->contact->name ?: '+'.$t->contact->phone }} · {{ $t->created_at->diffForHumans() }}</span>
            </div>
            @if ($t->details)<p class="muted" style="margin-top:8px;white-space:pre-wrap">{{ $t->details }}</p>@endif
            <form class="row wrap" method="post" action="{{ route('tickets.update', $t) }}" style="margin-top:12px">
                @csrf
                <input type="text" name="resolution" value="{{ $t->resolution }}" placeholder="What was done (for your records)" style="flex:1;min-width:220px">
                @if ($t->status === 'open')
                    <button class="btn primary" name="status" value="resolved"><x-icon name="check" /> Mark resolved</button>
                @else
                    <button class="btn" name="status" value="open">Reopen</button>
                @endif
            </form>
        </div>
    @empty
        <div class="card empty"><b>No tickets</b>When a customer complains or asks for a return, Diya opens a ticket here and hands the chat to you.</div>
    @endforelse
</div>
@endsection
