@extends('layouts.app')
@section('title', 'Find leads')
@section('subtitle', 'Bring in leads, then let your AI start the conversation')
@section('actions')
    <a class="btn" href="{{ route('leadbank') }}"><x-icon name="folder" /> Lead Bank</a>
    <a class="btn" href="{{ route('leadmap') }}"><x-icon name="pin" /> Find on the map</a>
    <button class="btn primary" type="button" data-lf-new><x-icon name="plus" /> Get leads</button>
@endsection

@push('head')
<link rel="stylesheet" href="{{ asset('assets/leadfinder.css') }}?v=2">
@endpush

@section('content')
<div class="lf" id="lf"
     data-urls='{{ json_encode([
        'upload' => route('leadfinder.upload'), 'import' => route('leadfinder.import'), 'google' => route('leadfinder.google'),
        'show' => url('leadfinder/list/__ID__'), 'base' => url('leadfinder/list/__ID__'), 'prospect' => url('leadfinder/prospect/__ID__'),
        'page' => route('leadfinder'), 'settings' => route('settings'),
     ]) }}'
     data-fields='{{ json_encode($fields) }}'
     data-current="{{ $current?->id }}"
     data-ai-on="{{ $aiOn ? 1 : 0 }}" data-can-search="{{ $canSearch ? 1 : 0 }}"
     data-drive='{{ json_encode($drive) }}'>

    @if (! $hasAbout)
        <div class="card lf-note"><x-icon name="alert" />
            <p class="small">Tell Pilot what you sell so Google searches, fit scores and first messages match your business: <a href="{{ route('settings') }}#business">Settings → Business → About the business</a>.</p></div>
    @endif

    <div class="lf-grid">
        {{-- Lists --}}
        <aside class="lf-lists card pad0" aria-label="Lead lists">
            <div class="lf-lists-h"><b>Lead lists</b><span class="muted small">{{ $lists->count() }}</span></div>
            <nav id="lf-listnav">
                @forelse ($lists as $l)
                    <a href="{{ route('leadfinder') }}?list={{ $l->id }}" data-list="{{ $l->id }}" class="lf-li {{ $current && $current->id === $l->id ? 'on' : '' }}">
                        <span class="lf-li-ico"><x-icon name="{{ $l->source === 'google' ? 'globe' : 'file' }}" /></span>
                        <span class="lf-li-t"><b>{{ $l->name }}</b>
                            <span class="small muted">{{ $l->prospects_count }} leads · {{ $l->contacted_count }} contacted</span></span>
                        @if ($l->outreach === 'sending')<span class="dot live" title="Sending"></span>@elseif ($l->outreach === 'paused')<span class="dot warn" title="Paused"></span>@endif
                    </a>
                @empty
                    <p class="small muted lf-pad">Your lists show up here.</p>
                @endforelse
            </nav>
        </aside>

        {{-- Workspace --}}
        <section class="lf-main">
            @if (! $current)
                <div class="card lf-start" id="lf-start">
                    <h2>Where do your leads come from?</h2>
                    <p class="muted">Start with a sheet you already have, or let the AI search Google for businesses that buy what you sell.</p>
                    @include('leadfinder.partials.get', ['first' => true])
                    <ol class="lf-flow">
                        <li><b>Get leads</b><span>Excel / CSV, or Google</span></li>
                        <li><b>Clean up</b><span>Duplicates gone, WhatsApp checked, AI scores the fit</span></li>
                        <li><b>Save</b><span>Google Sheet on your Drive, or Excel</span></li>
                        <li><b>Start conversations</b><span>Your AI sends a first message, slowly, and handles replies</span></li>
                    </ol>
                </div>
            @else
                <div class="lf-head">
                    <div class="lf-title">
                        <h2 id="lf-name" title="Click to rename" tabindex="0">{{ $current->name }}</h2>
                        <span class="small muted" id="lf-sub">{{ $current->source === 'google' ? 'Google: '.$current->query : 'From '.$current->query }} · {{ $current->created_at->format('d M Y') }}</span>
                    </div>
                    <div class="lf-out" id="lf-out"></div>
                </div>

                <div class="lf-stats" id="lf-stats" aria-live="polite"></div>

                <div class="lf-bar">
                    <div class="seg" id="lf-filter" role="tablist">
                        <button type="button" class="on" data-f="all">All</button>
                        <button type="button" data-f="new">To contact</button>
                        <button type="button" data-f="contacted">Contacted</button>
                        <button type="button" data-f="replied">Replied</button>
                        <button type="button" data-f="other">Skipped</button>
                    </div>
                    <input type="search" id="lf-q" placeholder="Search name, business, city, phone" aria-label="Search leads">
                    <span class="lf-sel small muted" id="lf-sel"></span>
                    <div class="lf-actions">
                        <details class="lf-dl lf-acts"><summary class="btn sm"><x-icon name="more" /> Actions <x-icon name="down" /></summary>
                            <div class="menu lf-menu">
                                <h6>Check</h6>
                                <a href="#" data-act="check"><x-icon name="whatsapp" /><span><b>Check WhatsApp</b><small>Find which numbers are on WhatsApp</small></span></a>
                                <a href="#" data-act="score"><x-icon name="bolt" /><span><b>Score with AI</b><small>Rate how well each lead fits your business</small></span></a>
                                <h6>Save</h6>
                                <a href="#" data-act="drive"><x-icon name="upload" /><span><b>{{ ! $drive['connected'] && $drive['folder'] ? 'Save to folder' : 'Save to Drive' }}</b><small>{{ $drive['connected'] ? 'As a Google Sheet in your Drive' : ($drive['folder'] ? 'As Excel in '.$drive['folder'] : 'Google Drive or a folder on this computer') }}</small></span></a>
                                <a href="#" data-dl="xlsx"><x-icon name="download" /><span><b>Download Excel</b><small>The selected leads, or all of them</small></span></a>
                                <a href="#" data-dl="csv"><x-icon name="file" /><span><b>Download CSV</b></span></a>
                                <h6>Edit</h6>
                                <a href="#" data-act="add"><x-icon name="plus" /><span><b>Add a lead by hand</b></span></a>
                                <a href="#" data-act="more"><x-icon name="leads" /><span><b>Add more leads to this list</b></span></a>
                                <a href="#" data-act="skip"><x-icon name="x" /><span><b>Skip selected</b></span></a>
                                <a href="#" data-act="restore"><x-icon name="refresh" /><span><b>Put selected back to “To contact”</b></span></a>
                                <a href="#" data-act="delete" class="danger"><x-icon name="trash" /><span><b>Delete selected</b></span></a>
                                <a href="#" data-act="dellist" class="danger"><x-icon name="trash" /><span><b>Delete this list</b></span></a>
                            </div></details>
                        <button class="btn sm primary" type="button" data-act="outreach"><x-icon name="send" /> Start conversations</button>
                    </div>
                </div>

                <div class="card pad0 lf-tablewrap">
                    <table class="table lf-table" id="lf-table">
                        <thead><tr>
                            <th class="lf-ck"><input type="checkbox" id="lf-all" aria-label="Select all"></th>
                            <th>Lead</th><th>Phone</th><th>City</th><th class="num">Fit</th><th>Status</th><th></th>
                        </tr></thead>
                        <tbody><tr><td colspan="7"><div class="empty">Loading…</div></td></tr></tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>
</div>

{{-- Get leads (sheet or Google) --}}
<dialog id="dlg-get" class="lf-dlg">
    <div class="dh"><h2>Get leads</h2><button type="button" class="btn icon right" data-close><x-icon name="x" /></button></div>
    <div class="db">@include('leadfinder.partials.get', ['first' => false])</div>
</dialog>

{{-- Column mapping --}}
<dialog id="dlg-map" class="lf-dlg wide">
    <div class="dh"><h2>Which column is which?</h2><button type="button" class="btn icon right" data-close><x-icon name="x" /></button></div>
    <div class="db stack">
        <p class="small muted" id="map-intro"></p>
        <div class="row" id="map-sheet-row" hidden><label class="f" for="map-sheet">Sheet</label><select id="map-sheet"></select></div>
        <div class="lf-map" id="map-fields"></div>
        <div><label class="f">First rows</label><div class="lf-sample" id="map-sample"></div></div>
        <div class="row lf-map-opts">
            <label class="f" for="map-name">List name</label><input type="text" id="map-name" maxlength="120">
            <label class="check"><input type="checkbox" id="map-nophone"> Keep rows without a phone number</label>
        </div>
    </div>
    <div class="df"><button type="button" class="btn" data-close>Cancel</button><button type="button" class="btn primary" id="map-go">Import leads</button></div>
</dialog>

{{-- Edit one lead --}}
<dialog id="dlg-edit" class="lf-dlg">
    <form id="edit-form">
        <div class="dh"><h2 id="edit-title">Lead</h2><button type="button" class="btn icon right" data-close><x-icon name="x" /></button></div>
        <div class="db stack">
            <div class="lf-two"><div><label class="f">Contact person</label><input name="name"></div><div><label class="f">Business</label><input name="company"></div></div>
            <div class="lf-two"><div><label class="f">Phone</label><input name="phone" inputmode="tel"></div><div><label class="f">City / area</label><input name="city"></div></div>
            <div><label class="f">Email</label><input name="email" type="email"></div>
            <div><label class="f">Notes</label><textarea name="notes" rows="3"></textarea></div>
            <div id="edit-msg-wrap"><label class="f">First message (leave empty to write it when sending)</label><textarea name="message" rows="3"></textarea></div>
            <div class="small muted" id="edit-meta"></div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Save</button></div>
    </form>
</dialog>

{{-- Start conversations --}}
<dialog id="dlg-out" class="lf-dlg wide">
    <div class="dh"><h2>Start sales conversations</h2><button type="button" class="btn icon right" data-close><x-icon name="x" /></button></div>
    <div class="db stack">
        <p class="small" id="out-who"></p>
        <div class="lf-two">
            <div><label class="f" for="out-ch">Send from</label>
                <select id="out-ch">@forelse ($channels as $c)<option value="{{ $c->id }}" {{ $c->status !== 'connected' && $c->driver === 'walite' ? 'data-off=1' : '' }}>{{ $c->name }}{{ $c->phone ? ' (+'.$c->phone.')' : '' }}{{ $c->driver === 'simulator' ? ' – test phone' : ($c->status !== 'connected' ? ' – not connected' : '') }}</option>@empty<option value="">No WhatsApp number yet</option>@endforelse</select></div>
            <div><label class="f" for="out-ag">Talks to them</label>
                <select id="out-ag">@foreach ($agents as $a)<option value="{{ $a->id }}">{{ $a->name }}{{ $a->title ? ' – '.$a->title : '' }}</option>@endforeach</select></div>
        </div>
        <div><label class="f" for="out-goal">What should the first message achieve?</label>
            <input id="out-goal" maxlength="400" placeholder="e.g. Offer our bio-stimulants to agro dealers and share the dealer price list"></div>
        <div>
            <label class="f">Message</label>
            <div class="seg" id="out-mode"><button type="button" class="on" data-m="ai">AI writes each one</button><button type="button" data-m="template">Same message for all</button></div>
            <textarea id="out-tpl" rows="3" maxlength="1000" placeholder="{{ $template }}"></textarea>
            <div class="hint" id="out-tpl-hint">Blanks you can use: {name} {company} {city} {in_city} {agent} {business}. With “AI writes each one”, this is a sample the AI follows and personalises.</div>
        </div>
        <div class="lf-two">
            <div><label class="f" for="out-day">First messages per day</label><input id="out-day" type="number" min="1" max="100" value="30">
                <div class="hint">Spread through your work hours ({{ \App\Pilot\Settings::get('work_start') }}–{{ \App\Pilot\Settings::get('work_end') }}), a few minutes apart.</div></div>
            <div><label class="check lf-pad-top"><input type="checkbox" id="out-skip" checked> Skip people already in my chats</label></div>
        </div>
        <div>
            <div class="row"><label class="f">Preview</label><button type="button" class="btn sm right" id="out-prev"><x-icon name="refresh" /> Write previews</button></div>
            <div id="out-samples" class="lf-samples"><p class="small muted">See exactly what the first three leads will get. You can edit each one.</p></div>
        </div>
        <div class="card lf-warn"><x-icon name="alert" />
            <p class="small">Your number is linked like WhatsApp Web, not the official business API. Messaging many people who do not know you can get a number restricted. Keep it slow (30 a day is a safe start), make the first message useful and personal, and stop anyone who says no. Nothing is sent while <b>AI replies</b> is switched off.</p></div>
    </div>
    <div class="df"><button type="button" class="btn" data-close>Cancel</button><button type="button" class="btn primary" id="out-go"><x-icon name="send" /> Start</button></div>
</dialog>
@endsection

@push('scripts')
<script src="{{ asset('assets/leadfinder.js') }}?v=4"></script>
@endpush
