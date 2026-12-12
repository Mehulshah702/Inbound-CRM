@extends('layouts.app')
@section('title', 'Live work')
@section('subtitle', 'What the office is doing right now. Keep this open in its own tab; it updates every few seconds.')
@section('actions')
    <a class="btn" href="{{ route('live') }}" target="_blank" rel="noopener" title="Open in a new tab"><x-icon name="share" /> New tab</a>
@endsection
@push('head')
<link rel="stylesheet" href="{{ asset('assets/live.css') }}?v=1">
@endpush
@section('content')
<div class="lv" id="lv" data-url="{{ route('live.data') }}">
    <div class="lv-strip">
        <div class="lv-s"><span class="fx-live off" id="lv-beat"></span><div><b id="lv-engine">Checking…</b><small id="lv-engine-sub">Background engine</small></div></div>
        <div class="lv-s"><div><b id="lv-ai">–</b><small>AI replies</small></div></div>
        <div class="lv-s"><div><b id="lv-hours">–</b><small id="lv-work">Working hours</small></div></div>
        <div class="lv-s"><div><b class="num" id="lv-due">0</b><small>Chats waiting for an AI reply</small></div></div>
        <div class="lv-s lv-clock"><div><b id="lv-now">–</b><small>Updated live</small></div></div>
    </div>

    <div class="lv-grid">
        <div class="lv-col">
            <section class="card lv-card"><h2>AI employees at work</h2><div id="lv-working" class="lv-list"></div></section>
            <section class="card lv-card"><h2>Lead searches</h2><div id="lv-searches" class="lv-list"></div></section>
            <section class="card lv-card"><h2>Sending first messages</h2><div id="lv-outreach" class="lv-list"></div></section>
            <section class="card lv-card"><h2>AI picking up chats <span class="muted small" id="lv-kick-n"></span></h2><div id="lv-kick" class="lv-list"></div></section>
            <section class="card lv-card"><h2>Tasks</h2><div id="lv-tasks" class="lv-list"></div></section>
        </div>
        <section class="card lv-card lv-feedcard"><h2><span class="fx-live"></span> Live activity</h2><ol id="lv-feed" class="lv-feed"></ol></section>
    </div>
</div>
@endsection
@push('scripts')
<script src="{{ asset('assets/live.js') }}?v=2" defer></script>
@endpush
