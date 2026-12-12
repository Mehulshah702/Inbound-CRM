@extends('layouts.app')
@section('title', 'Sellbird')
@section('subtitle', 'Cold email outreach: Sellbird finds businesses, the person who decides and their email, writes to them and handles the replies. Nothing sends until you approve it.')
@section('actions')
    <a class="btn" href="{{ route('sellbird.open') }}" title="Open Sellbird's own app, signed in. Its Back to Pilot button brings you here."><x-icon name="share" /> Open Sellbird</a>
@endsection
@push('head')
<link rel="stylesheet" href="{{ asset('assets/sellbird.css') }}?v=1">
@endpush
@section('content')
@php
    $urls = ['api' => url('sellbird/api'), 'status' => route('sellbird.status'), 'start' => route('sellbird.start'), 'import' => route('sellbird.import'),
        'push' => route('sellbird.push'), 'open' => route('sellbird.open'), 'leadbank' => route('leadbank')];
@endphp
<div class="sb" id="sb" data-urls='@json($urls)'>
    @if (session('error'))<div class="sb-alert bad">{{ session('error') }}</div>@endif

    <div class="sb-strip">
        <div class="sb-s"><span class="fx-live {{ $running ? '' : 'off' }}" id="sb-dot"></span><div><b id="sb-state">{{ $running ? 'Running' : ($installed ? 'Stopped' : 'Not installed') }}</b><small>Sellbird app on this Mac</small></div></div>
        <div class="sb-s"><div><b id="sb-engine">–</b><small>Outreach engine</small></div></div>
        <div class="sb-s"><div><b id="sb-sending">–</b><small>Sending</small></div></div>
        <div class="sb-s"><div><b class="num" id="sb-waiting">0</b><small>Emails waiting for your OK</small></div></div>
        <div class="sb-s sb-btns">
            <button class="btn primary sm" id="sb-start" type="button" @if ($running) hidden @endif>Start Sellbird</button>
            <button class="btn sm" id="sb-engine-btn" type="button" hidden>Start outreach</button>
            <button class="btn sm" id="sb-pause" type="button" hidden>Pause sending</button>
        </div>
    </div>

    @if (! $installed)
    <section class="card sb-card">
        <h2>Install Sellbird</h2>
        <p>Pilot looks for Sellbird in <code>{{ $home }}</code>. To install it there, open Terminal and run:</p>
        <pre class="sb-pre">brew install python@3.13
git clone https://github.com/ethanplusai/sellbird.git ~/Sellbird
cd ~/Sellbird && python3.13 -m venv .venv && .venv/bin/pip install -e .
cp .env.example .env</pre>
        <p class="muted small">Then reload this page and press Start Sellbird.</p>
    </section>
    @endif

    <nav class="sb-tabs" role="tablist">
        <button type="button" role="tab" data-tab="today" class="on">Today</button>
        <button type="button" role="tab" data-tab="outbox">Waiting for you <span class="sb-n" id="sb-n-outbox"></span></button>
        <button type="button" role="tab" data-tab="replies">Replies <span class="sb-n" id="sb-n-replies"></span></button>
        <button type="button" role="tab" data-tab="people">People found</button>
        <button type="button" role="tab" data-tab="leads">Leads both ways</button>
        <button type="button" role="tab" data-tab="setup">Set up <span class="sb-n" id="sb-n-setup"></span></button>
    </nav>

    <section class="sb-pane on" data-pane="today">
        <div class="sb-grid">
            <div class="card sb-card"><h2>Needs you</h2><div id="sb-today" class="sb-list"><p class="sb-empty">Loading…</p></div></div>
            <div class="card sb-card"><h2>Pipeline</h2><div id="sb-funnel" class="sb-funnel"></div><h2 class="sb-mt">Recent log</h2><pre id="sb-logs" class="sb-pre sb-logs">–</pre></div>
        </div>
    </section>

    <section class="sb-pane" data-pane="outbox">
        <div class="sb-bar"><p class="muted small">Every cold email and reply Sellbird wrote waits here. Approve sends it within your daily limit and the person's office hours.</p>
            <button class="btn sm" id="sb-approve-all" type="button">Approve all</button></div>
        <div id="sb-outbox" class="sb-cards"><p class="sb-empty">Loading…</p></div>
    </section>

    <section class="sb-pane" data-pane="replies">
        <div id="sb-replies" class="sb-cards"><p class="sb-empty">Loading…</p></div>
    </section>

    <section class="sb-pane" data-pane="people">
        <div class="sb-bar"><p class="muted small">People and companies Sellbird found. Bring them into the Lead Bank to call them or message them on WhatsApp from Pilot.</p>
            <span class="sb-grow"></span>
            <label class="sb-check"><input type="checkbox" id="sb-only-new" checked> Only ones not brought in yet</label>
            <button class="btn primary sm" id="sb-import" type="button">Bring into Lead Bank</button></div>
        <input class="input sb-search" id="sb-people-q" type="search" placeholder="Search people, companies, emails">
        <div class="sb-tablewrap"><table class="sb-table"><thead><tr><th><input type="checkbox" id="sb-all" aria-label="Choose all"></th><th>Person</th><th>Company</th><th>Email</th><th>Phone</th><th>Stage</th></tr></thead><tbody id="sb-people"><tr><td colspan="6" class="sb-empty">Loading…</td></tr></tbody></table></div>
    </section>

    <section class="sb-pane" data-pane="leads">
        <div class="sb-grid">
            <div class="card sb-card">
                <h2>Send a Lead Bank list to Sellbird</h2>
                <p class="muted small">Each person with an email becomes a Sellbird lead. Sellbird drafts a first email to each one, and it waits under "Waiting for you" until you approve it.</p>
                <div class="sb-form">
                    <select class="input" id="sb-push-list">
                        @forelse ($lists as $l)<option value="{{ $l->id }}">{{ $l->name }} ({{ $l->prospects_count }})</option>@empty<option value="">No lists in the Lead Bank yet</option>@endforelse
                    </select>
                    <label class="sb-check"><input type="checkbox" id="sb-push-email" checked> Only people with an email</label>
                    <button class="btn primary sm" id="sb-push" type="button" @if ($lists->isEmpty()) disabled @endif>Send to Sellbird</button>
                </div>
            </div>
            <div class="card sb-card">
                <h2>Add one lead to Sellbird</h2>
                <form id="sb-addlead" class="sb-form">
                    <input class="input" name="name" placeholder="Name">
                    <input class="input" name="company" placeholder="Business">
                    <input class="input" name="email" type="email" placeholder="Email">
                    <input class="input" name="phone" placeholder="Phone with country code, e.g. +91 98250 11111">
                    <textarea class="input" name="message" rows="2" placeholder="What they asked for (optional)"></textarea>
                    <button class="btn primary sm" type="submit">Add lead</button>
                </form>
            </div>
        </div>
        <div class="card sb-card sb-mt"><h2>Sellbird's leads</h2><div id="sb-leads" class="sb-list"><p class="sb-empty">Loading…</p></div></div>
    </section>

    <section class="sb-pane" data-pane="setup">
        <div class="card sb-card">
            <h2>Before Sellbird can send <span class="muted small" id="sb-setup-pct"></span></h2>
            <p class="muted small">These steps are done in Sellbird's own app: your mailbox, an address-checking key, and what you sell. Your keys stay on this Mac.</p>
            <div id="sb-setup" class="sb-list"><p class="sb-empty">Loading…</p></div>
            <p class="sb-mt"><a class="btn primary sm" href="{{ route('sellbird.open', ['page' => 'setup']) }}">Open Sellbird's Set up</a></p>
        </div>
        <div class="card sb-card sb-mt">
            <h2>How Pilot and Sellbird work together</h2>
            <ul class="sb-ul">
                <li>Sellbird runs on this Mac on port {{ $port }}, from <code>{{ $home }}</code>. Pilot talks to it with Sellbird's own key, read on the Mac; the key never goes to the browser.</li>
                <li>Approving, rejecting and editing emails here does exactly what it does in Sellbird.</li>
                <li>People Sellbird found can be brought into the Lead Bank, and from there into the pipeline or a WhatsApp list.</li>
                <li>Sellbird thinks with the Claude app signed in on this Mac (your Claude plan), not Pilot's AI key.</li>
                <li>If Sellbird stops after the Mac restarts, press Start Sellbird here.</li>
            </ul>
        </div>
    </section>
</div>
@endsection
@push('scripts')
<script src="{{ asset('assets/sellbird.js') }}?v=2" defer></script>
@endpush
