@extends('layouts.app')
@section('title', 'Lead map')
@section('subtitle', 'Say what you sell to and where. The map finds the businesses and pins them.')

@section('content')
<div class="lm" id="lm" data-start="{{ route('leadmap.start') }}" data-listings="{{ route('leadmap.listings') }}" data-web="{{ route('leadmap.web') }}"
     data-locate="{{ route('leadmap.locate') }}" data-run="{{ route('leadmap.run') }}" data-searches="{{ url('leadmap/searches') }}" data-history="{{ route('leadmap.history') }}" data-launch="{{ route('leadmap.launch') }}" data-preview="{{ route('leadmap.preview') }}" data-resume="{{ $resume }}" data-save="{{ route('leadmap.save') }}" data-bank="{{ route('leadbank') }}" data-customers="{{ route('leadmap.customers') }}" data-city="{{ route('leadmap.city') }}" data-here="{{ route('leadmap.here') }}" data-ai="{{ $ai ? '1' : '0' }}" data-google="{{ $google ? route('leadmap.google') : '' }}" data-style="{{ $style }}" data-settings="{{ route('settings') }}#ai">
    <aside class="lm-side">
        <form class="lm-ask" id="lm-form" autocomplete="off" novalidate>
            <div class="lm-top"><label for="lm-q" class="lm-lbl">Who should we find?</label><span class="grow"></span>
                <button type="button" class="lm-newbtn" id="lm-new" hidden title="Clear these results and start a new search"><x-icon name="plus" /> New search</button>
                <a class="lm-ib" href="{{ route('leadbank') }}" title="Lead Bank: every lead you saved" aria-label="Lead Bank"><x-icon name="folder" /></a>
                <button type="button" class="lm-ib" id="lm-hist-btn" title="Past searches" aria-label="Past searches"><x-icon name="clock" /></button>
                <button type="button" class="lm-ib" id="lm-min" title="Hide this panel to see the whole map" aria-label="Hide panel"><x-icon name="left" /></button></div>
            <div class="lm-qbox">
                <x-icon name="search" />
                <input id="lm-q" name="q" maxlength="300" placeholder="e.g. pesticide dealers in Vadodara" required>
                <button type="button" class="lm-qx" id="lm-qx" hidden aria-label="Clear the search box" title="Clear"><x-icon name="x" /></button>
                <button type="submit" class="btn primary" id="lm-go">Find</button>
            </div>
            @if ($googleError)<p class="lm-gerr"><b>Google map not working:</b> {{ $googleError }} <a href="{{ route('settings') }}#maps">Settings</a></p>@endif
            @if (! $google && ! $googleError)<p class="lm-gtip">Want the real Google map and Google Maps businesses? <a href="{{ route('settings') }}#maps">Add a Google Maps key</a></p>@endif
            <div class="lm-opts">
                @if ($google)<label><input type="checkbox" id="lm-src-google" class="sw" checked> Google Maps <span>phone, rating, exact pin</span></label>@endif
                @if ($osm)<label><input type="checkbox" id="lm-src-map" class="sw" checked> OpenStreetMap <span>free map listings</span></label>@endif
                <label><input type="checkbox" id="lm-src-web" class="sw" {{ $ai ? 'checked' : 'disabled' }}> Web search <span>{{ $ai ? 'Google, company websites' : 'needs an AI key' }}</span></label>
                <label><input type="checkbox" id="lm-src-dir" class="sw" {{ $ai ? '' : 'disabled' }}> Business directories <span>{{ $ai ? 'IndiaMART, JustDial, TradeIndia' : 'needs an AI key' }}</span></label>
                <label><input type="checkbox" id="lm-src-gov" class="sw" {{ $ai ? '' : 'disabled' }}> Government lists <span>{{ $ai ? 'data.gov.in, dealer licences, MCA, GeM, FPOs' : 'needs an AI key' }}</span></label>
            </div>
            <details class="lm-more" id="lm-more">
                <summary>Sources and options <span class="lm-more-on" id="lm-more-on"></span></summary>
                <div class="lm-more-b">
                    @if ($google)<label class="lm-num">From Google Maps <input type="number" id="lm-gcount" min="20" max="300" step="20" value="60"><span>up to 300</span></label>
                    <p class="lm-note">Above 60, Pilot searches the area square by square. Each square is one Google search, which uses your Google credit.</p>@endif
                    <label class="lm-num">From the web <input type="number" id="lm-count" min="5" max="40" step="5" value="20"><span>up to 40</span></label>
                    <label class="lm-chk"><input type="checkbox" class="sw" id="lm-f-phone"> Show only businesses with a phone number</label>
                    <label class="lm-chk"><input type="checkbox" class="sw" id="lm-f-known"> Hide businesses already in my contacts</label>
                    <label class="lm-chk"><input type="checkbox" class="sw" id="lm-f-bank"> Hide businesses already saved in the Lead Bank</label>
                    <label class="lm-num">Minimum Google rating <select id="lm-f-rating"><option value="0">Any</option><option value="3.5">3.5+</option><option value="4">4.0+</option><option value="4.5">4.5+</option></select></label>
                </div>
            </details>
        </form>

        <div class="lm-hist" id="lm-hist" hidden><div class="lm-hist-h"><b>Past searches</b><button type="button" class="lm-ib" id="lm-hist-x" aria-label="Close"><x-icon name="x" /></button></div><div class="lm-hist-list" id="lm-hist-list"></div></div>
        <button type="button" class="lm-sum" id="lm-sum" hidden aria-expanded="false"><span class="lm-sum-t"></span><svg viewBox="0 0 24 24"><path d="M6 9l6 6 6-6"/></svg></button>
        <ol class="lm-steps" id="lm-steps" hidden>
            <li data-step="read"><i></i><span>Reading what you need</span><em></em></li>
            <li data-step="place"><i></i><span>Finding the area on the map</span><em></em></li>
            <li data-step="google"><i></i><span>Searching Google Maps</span><em></em></li>
            @if ($osm)<li data-step="map"><i></i><span>Scanning OpenStreetMap</span><em></em></li>@endif
            <li data-step="web"><i></i><span>Searching the web</span><em></em></li>
            <li data-step="dir"><i></i><span>Reading business directories</span><em></em></li>
            <li data-step="gov"><i></i><span>Reading government lists</span><em></em></li>
            <li data-step="pin"><i></i><span>Pinning addresses</span><em></em></li>
        </ol>
        <div class="lm-feed" id="lm-feed" hidden aria-live="polite"></div>

        <div class="lm-stats" id="lm-stats" hidden>
            <div><b class="num" data-stat="all">0</b><span>found</span></div>
            <div><b class="num" data-stat="phone">0</b><span>with phone</span></div>
            <div><b class="num" data-stat="known">0</b><span>already yours</span></div>
        </div>

        <div class="lm-tabs" id="lm-tabs" role="tablist" hidden>
            <button type="button" class="on" data-f="all">All</button>
            <button type="button" data-f="phone">With phone</button>
            @if ($google)<button type="button" data-f="google">Google</button>@endif
            @if ($osm)<button type="button" data-f="map">OSM</button>@endif
            <button type="button" data-f="web">Web</button>
            <button type="button" data-f="dir">Directories</button>
            <button type="button" data-f="gov">Govt</button>
            <button type="button" data-f="known">Yours</button>
        </div>

        <div class="lm-list" id="lm-list">
            <div class="lm-hello">
                <div class="lm-hello-art" aria-hidden="true"><span></span><span></span><span></span></div>
                <b>Find buyers anywhere in India</b>
                <p>Type who and where, like <em>"pesticide dealers in Vadodara"</em>. Pilot finds the area, scans the map listings and searches the web, then pins every business it finds. Save the ones you like as a lead list, check their WhatsApp and send an intro.</p>
            </div>
        </div>

        <div class="lm-saved" id="lm-saved" hidden></div>
        <footer class="lm-foot" id="lm-foot" hidden>
            <label class="lm-all"><input type="checkbox" id="lm-all" checked> <span id="lm-selcount">0 chosen</span></label>
            <span class="grow"></span>
            <button type="button" class="btn icon" id="lm-route" title="Plan a visit route: the shortest round of the chosen businesses" aria-label="Plan a visit route"><x-icon name="pin" /></button>
            <button type="button" class="btn" id="lm-save" title="Save the chosen businesses in the Lead Bank (no message yet)"><x-icon name="folder" /> Save</button>
            <button type="button" class="btn primary" id="lm-start" title="Add them as leads, and choose who talks to them and what to say"><x-icon name="plus" /> Add leads</button>
        </footer>
    </aside>

    <section class="lm-map-wrap">
        <div id="lm-map" class="lm-map" aria-label="Map"></div>
        <button type="button" class="lm-show" id="lm-show" hidden><x-icon name="right" /> Show search</button>
        <div class="lm-radar" id="lm-radar" hidden aria-hidden="true"><i></i></div>
        <div class="lm-hud" id="lm-hud" hidden><span class="lm-hud-dot"></span><b id="lm-hud-text">Scanning…</b></div>
        <div class="lm-cards"><div class="lm-place" id="lm-place" hidden></div><div class="lm-here" id="lm-here" hidden></div><div class="lm-wx" id="lm-wx" hidden></div><div class="lm-routebox" id="lm-routebox" hidden></div></div>
        <div class="lm-styles" role="radiogroup" aria-label="Map look">@foreach ($styles as $sk => $st)<button type="button" role="radio" data-style="{{ $sk }}" aria-checked="{{ $sk === $style ? 'true' : 'false' }}">{{ $st['name'] }}</button>@endforeach</div>
        <div class="lm-layers" role="group" aria-label="Map layers">
            <button type="button" class="lm-layer" id="lm-l-cust" aria-pressed="false" title="Where your customers are"><span class="lm-dot known"></span>My customers</button>
            <button type="button" class="lm-layer" id="lm-l-wx" aria-pressed="true" title="Rain and temperature for the searched place"><svg viewBox="0 0 24 24"><path d="M7 18a4 4 0 1 1 .9-7.9A5 5 0 0 1 17.6 9 3.5 3.5 0 1 1 17 18z"/></svg>Weather</button>
        </div>
        <div class="lm-legend">@if ($google)<span><i class="lm-dot google"></i>Google Maps</span>@endif @if ($osm)<span><i class="lm-dot map"></i>OpenStreetMap</span>@endif<span><i class="lm-dot web"></i>Web</span><span><i class="lm-dot dir"></i>Directories</span><span><i class="lm-dot gov"></i>Government</span><span><i class="lm-dot known"></i>Already yours</span><span><i class="lm-dot approx"></i>Area only</span></div>
    </section>
</div>
<dialog class="lm-dlg" id="lm-savedlg">
    <form method="dialog" class="stack">
        <div class="row between"><h2 style="margin:0">Save <span id="lm-sv-n">0</span> to the Lead Bank</h2><button class="btn icon sm" value="cancel" aria-label="Close"><x-icon name="x" /></button></div>
        <div class="lm-modes" role="radiogroup">
            <label><input type="radio" name="lm-sv-mode" value="new" checked><span><b>A new list</b><input type="text" id="lm-sv-name" maxlength="120" placeholder="List name"></span></label>
            <label><input type="radio" name="lm-sv-mode" value="old" {{ $lists->isEmpty() ? 'disabled' : '' }}><span><b>Add to a list I have</b>
                <select id="lm-sv-list">@forelse ($lists as $l)<option value="{{ $l->id }}">{{ $l->name }} ({{ $l->prospects_count }})</option>@empty<option value="">No lists yet</option>@endforelse</select></span></label>
        </div>
        <label class="lm-chk"><input type="checkbox" class="sw" id="lm-sv-dupes" checked> Skip businesses already saved in another list</label>
        <p class="hint">Nobody is messaged. You can filter them, add them to the pipeline or start talking from the Lead Bank any time.</p>
        <div class="row" style="gap:8px"><span class="grow"></span><button class="btn" value="cancel">Cancel</button><button type="button" class="btn primary" id="lm-sv-go">Save</button></div>
    </form>
</dialog>
<dialog class="lm-dlg" id="lm-dlg">
    <form method="dialog" class="stack">
        <div class="row between"><h2 style="margin:0">Add <span id="lm-dlg-n">0</span> leads</h2><button class="btn icon sm" value="cancel" aria-label="Close"><x-icon name="x" /></button></div>
        <div class="lm-modes" role="radiogroup">
            <label><input type="radio" name="lm-mode" value="talk" checked><span><b>Add and start talking</b><small>An AI employee sends the first WhatsApp message and carries on the chat.</small></span></label>
            <label><input type="radio" name="lm-mode" value="pipeline"><span><b>Only add to the pipeline</b><small>They appear as new leads tagged "lead map". Nobody is messaged yet.</small></span></label>
        </div>
        <div class="lm-talk" id="lm-talk">
            <div class="lm-two">
                <label class="f">Who talks to them<select id="lm-agent">@foreach ($agents as $a)<option value="{{ $a->id }}">{{ $a->name }} · {{ $a->title }}</option>@endforeach</select></label>
                <label class="f">From which WhatsApp<select id="lm-channel">@forelse ($channels as $ch)<option value="{{ $ch->id }}" {{ $ch->status !== 'connected' ? 'disabled' : '' }}>{{ $ch->name ?: ($ch->phone ? '+'.$ch->phone : 'WhatsApp') }}{{ $ch->status !== 'connected' ? ' (not connected)' : '' }}</option>@empty<option value="">No WhatsApp number connected</option>@endforelse</select></label>
            </div>
            <label class="f">What should the first message talk about?</label>
            <textarea id="lm-goal" rows="2" maxlength="400" placeholder="e.g. Introduce our hydrogel for farmers and ask if they would like to stock it. Offer a free sample.">{{ $about ? 'Introduce '.\Illuminate\Support\Str::limit($about, 120).' and ask if they would like to stock it.' : '' }}</textarea>
            <div class="lm-chips" id="lm-goal-ideas">
                <button type="button" data-goal="Introduce our products and ask if they would like our dealer price list.">Dealer price list</button>
                <button type="button" data-goal="Offer a free sample and ask for the best address to send it.">Free sample</button>
                <button type="button" data-goal="Ask which brands they sell now and whether they are open to a better margin.">Better margin</button>
                <button type="button" data-goal="Invite them to become our dealer in their area.">Become a dealer</button>
            </div>
            <div class="lm-two">
                <label class="f">How to write it<select id="lm-msgmode"><option value="ai">AI writes a personal message for each business</option><option value="template">Use my own message</option></select></label>
                <label class="f">At most per day<input type="number" id="lm-perday" min="1" max="100" value="30"></label>
            </div>
            <textarea id="lm-template" rows="3" maxlength="1000" hidden>{{ \App\Pilot\Leads\Outreach::DEFAULT_TEMPLATE }}</textarea><p class="hint" id="lm-tpl-hint" hidden>Blanks: {name} {company} {city} {agent} {business} {goal}</p>
            <div class="lm-prev"><button type="button" class="btn sm" id="lm-prev-btn">Preview the first message</button><p id="lm-prev-text" hidden></p></div>
            <p class="hint">Messages go out slowly (a few minutes apart), only in your working hours, and never to people already in your chats. Replies are answered by the employee you chose.</p>
        </div>
        <div class="row" style="gap:8px"><span class="grow"></span><button class="btn" value="cancel">Cancel</button><button type="button" class="btn primary" id="lm-go2">Add leads</button></div>
    </form>
</dialog>
<script type="application/json" id="lm-styles">{!! json_encode($styles, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) !!}</script>
@endsection

@push('head')
<link rel="stylesheet" href="{{ asset('assets/vendor/leaflet/leaflet.css') }}">
<link rel="stylesheet" href="{{ asset('assets/leadmap.css') }}?v=14">
@endpush
@push('scripts')
<script src="{{ asset('assets/vendor/leaflet/leaflet.js') }}"></script>
<script src="{{ asset('assets/leadmap.js') }}?v=13" defer></script>
@endpush
