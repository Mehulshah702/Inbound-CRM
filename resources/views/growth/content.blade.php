@extends('layouts.app')
@section('title', 'Content studio')
@section('subtitle', 'Ask Tara for ad copy, reel scripts, creative briefs and broadcast messages')

@php $kinds = ['ad_copy' => 'Ad copy', 'reel_script' => 'Reel script', 'creative_brief' => 'Creative brief', 'broadcast' => 'Broadcast message']; @endphp

@section('content')
<div class="grid g-main">
    <div class="stack" style="gap:16px">
        @forelse ($drafts as $d)
            <div class="card">
                <div class="row"><span class="chip sky">{{ $kinds[$d->kind] ?? $d->kind }}</span><h3 class="grow truncate">{{ $d->title }}</h3><span class="tiny muted">{{ $d->created_at->diffForHumans() }}</span>
                    <button class="btn sm icon" title="Copy" data-copy="{{ $d->body }}"><x-icon name="copy" /></button>
                    <form method="post" action="{{ route('content.delete', $d) }}" data-confirm="Remove this draft?">@csrf @method('delete')<button class="btn sm icon danger"><x-icon name="trash" /></button></form>
                </div>
                <pre class="out" style="margin-top:12px">{{ $d->body }}</pre>
            </div>
        @empty
            <div class="card empty"><b>No drafts yet</b>Describe what you need on the right and Tara will write it.</div>
        @endforelse
    </div>
    <form class="card stack" method="post" action="{{ route('content.create') }}" style="align-self:start;position:sticky;top:14px">
        @csrf
        <div class="row"><div class="orb" style="--c:#f27b6b">T</div><div><h2>New draft</h2><div class="small muted">Tara · Content Creator</div></div></div>
        <div><label class="f">What do you need?</label><select name="kind">@foreach ($kinds as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div>
        <div><label class="f">Brief</label><textarea name="brief" required style="min-height:140px" placeholder="Who is it for, which product or offer, what tone?"></textarea></div>
        <button class="btn primary">Write it</button>
        <div class="hint">Drafts are for you to review and post. Nothing is published automatically.</div>
    </form>
</div>
@endsection
