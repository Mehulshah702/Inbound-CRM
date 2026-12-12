@extends('layouts.app')
@section('title', 'Approvals')
@section('subtitle', 'Decisions your AI team will not take without you')

@section('content')
<div class="grid g-main">
    <div class="stack">
        @forelse ($pending as $a)
            <div class="card">
                <div class="row" style="align-items:flex-start;gap:14px">
                    <div class="orb" style="--c:{{ $a->agent?->color ?? '#f2b36b' }}">{{ mb_substr($a->agent?->name ?? '!', 0, 1) }}</div>
                    <div class="grow">
                        <div class="row wrap"><h2>{{ $a->title }}</h2><span class="chip amber">{{ ucfirst(str_replace('_', ' ', $a->type)) }}</span></div>
                        <p class="muted" style="margin-top:6px">{{ $a->details }}</p>
                        <div class="tiny muted" style="margin-top:6px">Asked by {{ $a->agent?->name ?? 'the team' }} · {{ $a->created_at->diffForHumans() }}</div>
                    </div>
                </div>
                <form class="row" method="post" action="{{ route('approvals.decide', $a) }}" style="justify-content:flex-end;margin-top:14px">
                    @csrf
                    <button class="btn" name="decision" value="reject">Reject</button>
                    <button class="btn primary" name="decision" value="approve"><x-icon name="check" /> Approve</button>
                </form>
            </div>
        @empty
            <div class="card empty"><b>Nothing waiting</b>When the team needs your decision on a discount, refund or payment, it shows up here.</div>
        @endforelse
    </div>
    <div class="card">
        <div class="card-h"><h2>Recent decisions</h2></div>
        <div class="feed">
            @forelse ($done as $a)
                <div class="it"><span class="chip {{ $a->status === 'approved' ? 'mint' : 'rose' }}">{{ ucfirst($a->status) }}</span><div class="grow"><p>{{ $a->title }}</p><div class="tiny muted">{{ $a->decided_at?->diffForHumans() }}</div></div></div>
            @empty
                <div class="empty">No decisions yet.</div>
            @endforelse
        </div>
    </div>
</div>
@endsection
