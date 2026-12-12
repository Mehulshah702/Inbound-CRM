@extends('layouts.app')
@section('title', 'Lead Bank')
@section('subtitle', 'Every lead you saved, from every search, map and sheet. See where each one stands now.')
@section('actions')
    <a class="btn" href="{{ route('leadmap') }}"><x-icon name="pin" /> Find new leads</a>
    <button class="btn" type="button" id="lb-scan-btn" title="Take or upload a photo of a visiting card. Pilot reads it and fills in the lead."><x-icon name="camera" /> Scan card</button>
    <button class="btn" type="button" id="lb-add-btn"><x-icon name="plus" /> Add lead</button>
    <button class="btn primary" type="button" id="lb-imp-btn"><x-icon name="upload" /> Import Excel</button>
@endsection

@push('head')
<link rel="stylesheet" href="{{ asset('assets/leadbank.css') }}?v=6">
@endpush

@section('content')
<div class="lb" id="lb"
     data-urls='{{ json_encode([
        'data' => route('leadbank.data'), 'export' => route('leadbank.export'), 'lists' => route('leadbank.lists'), 'list' => route('leadbank.list'),
        'store' => route('leadbank.store'), 'bulk' => route('leadbank.bulk'), 'lead' => url('lead-bank/lead/__ID__'), 'page' => route('leadbank'),
        'upload' => route('leadfinder.upload'), 'import' => route('leadfinder.import'), 'rename' => url('leadfinder/list/__ID__/rename'), 'remove' => url('leadfinder/list/__ID__/delete'),
        'finder' => url('leadfinder'), 'start' => url('lead-bank/lead/__ID__/start'), 'scan' => route('leadbank.scan'),
     ]) }}'
     data-fields='{{ json_encode($fields) }}'
     data-filters='{{ json_encode((object) $filters) }}'>

    <div class="lb-grid">
        {{-- Lists --}}
        <aside class="lb-lists card pad0" aria-label="Lists">
            <div class="lb-lists-h"><b>Lists</b><button type="button" class="lb-ib" id="lb-newlist" title="New empty list" aria-label="New list"><x-icon name="plus" /></button></div>
            <nav id="lb-listnav">
                <button type="button" class="lb-li" data-list="all"><span class="lb-li-t"><b>All leads</b></span><span class="lb-li-n" data-n="all"></span></button>
                <button type="button" class="lb-li" data-list="recent"><span class="lb-li-t"><b>New this week</b></span><span class="lb-li-n" data-n="week"></span></button>
                <div class="lb-li-sep"></div>
                <div id="lb-listitems">
                    @foreach ($lists as $l)
                        <div class="lb-li" role="button" tabindex="0" data-list="{{ $l['id'] }}">
                            <span class="lb-li-t"><b>{{ $l['name'] }}</b><small>{{ $l['source'] === 'sheet' ? 'Excel' : ($l['source'] === 'manual' ? 'By hand' : 'Search') }}{{ $l['outreach'] === 'sending' ? ' · messaging' : '' }}</small></span>
                            <span class="lb-li-n">{{ $l['count'] }}</span>
                        </div>
                    @endforeach
                </div>
            </nav>
        </aside>

        <section class="lb-main">
            {{-- Where they stand: tap to filter --}}
            <div class="lb-sum" role="group" aria-label="Quick filters">
                <button type="button" data-q="status=" class="on"><b class="num" data-c="all">–</b><span>All</span></button>
                <button type="button" data-q="status=new"><b class="num" data-c="new">–</b><span>Not contacted</span></button>
                <button type="button" data-q="status=pipeline"><b class="num" data-c="pipeline">–</b><span>In the pipeline</span></button>
                <button type="button" data-q="status=won"><b class="num" data-c="won">–</b><span>Customers</span></button>
                <button type="button" data-q="status=nophone"><b class="num" data-c="nophone">–</b><span>No phone</span></button>
            </div>

            <div class="lb-listbar" id="lb-listbar" hidden>
                <b id="lb-listname"></b><span class="muted small" id="lb-listwait"></span><span class="grow"></span>
                <a class="btn sm" id="lb-list-talk" href="#">Messages and progress</a>
                <button type="button" class="btn sm" id="lb-list-rename">Rename</button>
                <button type="button" class="btn sm danger" id="lb-list-del">Delete list</button>
            </div>

            {{-- Filters --}}
            <form class="lb-filters card" id="lb-filters" autocomplete="off" onsubmit="return false">
                <div class="lb-search"><x-icon name="search" /><input type="search" name="q" placeholder="Search name, business, phone, city, notes…" aria-label="Search"></div>
                <select name="status" aria-label="Status"><option value="">Any status</option>@foreach ($statuses as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select>
                <select name="stage" aria-label="Pipeline stage"><option value="">Any stage</option>@foreach ($stages as $st)<option value="{{ $st['key'] }}">{{ $st['label'] }}</option>@endforeach</select>
                <select name="city" aria-label="City"><option value="">Any city</option>@foreach ($cities as $c)<option>{{ $c }}</option>@endforeach</select>
                <select name="category" aria-label="Type"><option value="">Any type</option>@foreach ($categories as $c)<option>{{ $c }}</option>@endforeach</select>
                <button type="button" class="btn sm" id="lb-more-btn" aria-expanded="false"><x-icon name="filter" /> More</button>
                <button type="button" class="btn sm" id="lb-clear" hidden>Clear filters</button>
                <div class="lb-more" id="lb-more" hidden>
                    <label>Came from<select name="source"><option value="">Anywhere</option>@foreach ($sources as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></label>
                    <label>Phone<select name="phone"><option value="">Any</option><option value="yes">Has a phone</option><option value="no">No phone</option></select></label>
                    <label>WhatsApp<select name="wa"><option value="">Any</option><option value="yes">On WhatsApp</option><option value="no">Not on WhatsApp</option><option value="unknown">Not checked</option></select></label>
                    <label>Added<select name="added"><option value="">Any time</option><option value="today">Today</option><option value="7d">Last 7 days</option><option value="30d">Last 30 days</option><option value="90d">Last 90 days</option></select></label>
                    <label>Fit at least<select name="fit"><option value="">Any</option><option value="50">50</option><option value="70">70</option><option value="85">85</option></select></label>
                    <label>Sort<select name="sort"><option value="new">Newest first</option><option value="old">Oldest first</option><option value="name">Name A–Z</option><option value="city">City</option><option value="fit">Best fit</option></select></label>
                    <label>Per page<select name="per"><option>25</option><option selected>50</option><option>100</option><option>200</option></select></label>
                </div>
            </form>

            {{-- Bulk bar --}}
            <div class="lb-bulk" id="lb-bulk" hidden>
                <b id="lb-selinfo">0 chosen</b>
                <button type="button" class="lb-link" id="lb-selall" hidden></button>
                <span class="grow"></span>
                <button type="button" class="btn sm" data-bulk="pipeline"><x-icon name="pipeline" /> Add to pipeline</button>
                <button type="button" class="btn sm primary" data-bulk="talk"><x-icon name="whatsapp" /> Start talking</button>
                <button type="button" class="btn sm" data-bulk="move">Move to list</button>
                <button type="button" class="btn sm" data-bulk="copy">Copy to list</button>
                <button type="button" class="btn sm" data-bulk="export"><x-icon name="download" /> Export</button>
                <button type="button" class="btn sm" data-bulk="skip">Skip</button>
                <button type="button" class="btn sm danger" data-bulk="delete"><x-icon name="trash" /> Delete</button>
                <button type="button" class="lb-ib" id="lb-selx" aria-label="Clear the selection"><x-icon name="x" /></button>
            </div>

            <div class="card pad0 lb-tablecard">
                <table class="table lb-table">
                    <thead><tr>
                        <th class="lb-ck"><input type="checkbox" id="lb-ckall" aria-label="Choose all on this page"></th>
                        <th>Lead</th><th>Phone</th><th>City</th><th>Type</th><th>Status</th><th>List</th><th class="r">Added</th>
                    </tr></thead>
                    <tbody id="lb-rows"><tr><td colspan="8"><div class="lb-skel"></div><div class="lb-skel"></div><div class="lb-skel"></div></td></tr></tbody>
                </table>
            </div>
            <div class="lb-pager" id="lb-pager">
                <span class="muted small" id="lb-total"></span><span class="grow"></span>
                <a class="btn sm" id="lb-export" href="#"><x-icon name="download" /> Export these</a>
                <button type="button" class="btn sm" id="lb-prev" aria-label="Previous page"><x-icon name="left" /></button>
                <span class="small" id="lb-pageinfo"></span>
                <button type="button" class="btn sm" id="lb-next" aria-label="Next page"><x-icon name="right" /></button>
            </div>
        </section>
    </div>

    {{-- Lead details --}}
    <aside class="lb-drawer" id="lb-drawer" aria-label="Lead details" hidden>
        <div class="lb-dr-h"><div class="grow"><h2 id="lb-dr-title">Lead</h2><div id="lb-dr-sub" class="muted small"></div></div>
            <button type="button" class="lb-ib" id="lb-dr-x" aria-label="Close"><x-icon name="x" /></button></div>
        <div class="lb-dr-b" id="lb-dr-b"></div>
    </aside>
</div>

{{-- Import from Excel --}}
<dialog class="lb-dlg wide" id="lb-imp">
    <form method="dialog" class="stack">
        <div class="row between"><h2 style="margin:0">Import leads from Excel or CSV</h2><button class="btn icon sm" value="cancel" aria-label="Close"><x-icon name="x" /></button></div>
        <div id="lb-imp-1">
            <label class="lb-drop" id="lb-drop"><input type="file" id="lb-file" accept=".xlsx,.xls,.csv,.tsv,.txt,.ods" hidden>
                <x-icon name="upload" /><b>Choose a file or drop it here</b><span>Excel (.xlsx), CSV or a sheet exported from Google Sheets. Up to 20 MB.</span></label>
        </div>
        <div id="lb-imp-2" hidden>
            <p class="small" id="lb-imp-intro"></p>
            <div class="lb-imp-top">
                <label class="f">Sheet<select id="lb-imp-sheet"></select></label>
                <label class="f">Skip first rows<input type="number" id="lb-imp-skip" min="0" value="0"></label>
            </div>
            <div class="lb-imp-map" id="lb-imp-map"></div>
            <div class="lb-imp-prev" id="lb-imp-prev"></div>
            <fieldset class="lb-imp-opts">
                <legend>Save into</legend>
                <label class="lb-r"><input type="radio" name="lb-imp-to" value="new" checked> A new list <input type="text" id="lb-imp-name" maxlength="120" placeholder="List name"></label>
                <label class="lb-r"><input type="radio" name="lb-imp-to" value="old"> A list I have <select id="lb-imp-list"></select></label>
            </fieldset>
            <fieldset class="lb-imp-opts">
                <legend>Options</legend>
                <label class="lb-c"><input type="checkbox" class="sw" id="lb-imp-bank" checked> Skip numbers already saved in the Lead Bank</label>
                <label class="lb-c"><input type="checkbox" class="sw" id="lb-imp-nophone"> Keep rows without a phone number</label>
                <label class="lb-c"><input type="checkbox" class="sw" id="lb-imp-pipe"> Also add them to the sales pipeline (no message is sent)</label>
                <label class="lb-c lb-sub" id="lb-imp-agentrow" hidden>Assign to <select id="lb-imp-agent"><option value="">Nobody yet</option>@foreach ($agents as $a)<option value="{{ $a->id }}">{{ $a->name }} · {{ $a->title }}</option>@endforeach</select></label>
                <div class="lb-imp-top">
                    <label class="f">City for rows without one<input type="text" id="lb-imp-city" maxlength="120" placeholder="Optional"></label>
                    <label class="f">Type for rows without one<input type="text" id="lb-imp-cat" maxlength="150" placeholder="e.g. Agro dealer"></label>
                </div>
            </fieldset>
        </div>
        <div class="lb-imp-done" id="lb-imp-3" hidden></div>
        <div class="row" style="gap:8px"><span class="grow"></span><button class="btn" value="cancel" id="lb-imp-cancel">Cancel</button><button type="button" class="btn primary" id="lb-imp-go" hidden>Import</button></div>
    </form>
</dialog>

{{-- Add one lead --}}
<dialog class="lb-dlg" id="lb-add">
    <form method="dialog" class="stack" id="lb-add-form">
        <div class="row between"><h2 style="margin:0">Add a lead</h2><button class="btn icon sm" value="cancel" aria-label="Close"><x-icon name="x" /></button></div>
        <div class="lb-two">
            <label class="f">Name<input name="name" maxlength="150"></label>
            <label class="f">Business / shop<input name="company" maxlength="150"></label>
            <label class="f">Phone<input name="phone" maxlength="40" inputmode="tel" placeholder="98765 43210"></label>
            <label class="f">Email<input name="email" maxlength="150" type="email"></label>
            <label class="f">City / area<input name="city" maxlength="120"></label>
            <label class="f">Type<input name="category" maxlength="150"></label>
        </div>
        <label class="f">Address<input name="address" maxlength="300"></label>
        <label class="f">Notes<textarea name="notes" rows="2" maxlength="2000"></textarea></label>
        <label class="f">List<select name="list_id" id="lb-add-list"></select></label>
        <div class="row" style="gap:8px"><span class="grow"></span><button class="btn" value="cancel">Cancel</button><button type="button" class="btn primary" id="lb-add-go">Save lead</button></div>
    </form>
</dialog>

{{-- Scan a visiting card --}}
<dialog class="lb-dlg wide" id="lb-scan">
    <form method="dialog" class="stack" id="lb-scan-form" onsubmit="return false">
        <div class="row between"><h2 style="margin:0">Scan a visiting card</h2><button class="btn icon sm" value="cancel" aria-label="Close"><x-icon name="x" /></button></div>
        <label class="lb-drop lb-scan-drop" id="lb-scan-drop">
            <input type="file" id="lb-scan-file" accept="image/*" capture="environment" multiple hidden>
            <x-icon name="camera" />
            <b>Take a photo or choose one</b>
            <span class="muted small">Visiting cards, shop boards, letterheads or screenshots. You can pick several photos. You can also drop or paste them here.</span>
        </label>
        <div class="lb-scan-list" id="lb-scan-list"></div>
        <div class="row lb-scan-foot" id="lb-scan-foot" hidden>
            <label class="f lb-scan-to">Save into<select id="lb-scan-to"></select></label>
            <span class="grow"></span>
            <button type="button" class="btn" id="lb-scan-save">Save</button>
            <button type="button" class="btn primary" id="lb-scan-start" title="Save, then the AI starts a WhatsApp conversation with each one"><x-icon name="whatsapp" /> Save and start talking</button>
        </div>
    </form>
</dialog>

{{-- Choose a list (move / copy) or who gets the pipeline leads --}}
<dialog class="lb-dlg" id="lb-pick">
    <form method="dialog" class="stack">
        <h2 style="margin:0" id="lb-pick-title">Move to a list</h2>
        <div id="lb-pick-list">
            <label class="lb-r"><input type="radio" name="lb-pick-to" value="old" checked> A list I have <select id="lb-pick-sel"></select></label>
            <label class="lb-r"><input type="radio" name="lb-pick-to" value="new"> A new list <input type="text" id="lb-pick-name" maxlength="120" placeholder="List name"></label>
        </div>
        <div id="lb-pick-agent" hidden>
            <label class="f">Assign the new pipeline leads to<select id="lb-pick-agentsel"><option value="">Nobody yet</option>@foreach ($agents as $a)<option value="{{ $a->id }}">{{ $a->name }} · {{ $a->title }}</option>@endforeach</select></label>
            <p class="hint">They appear in the pipeline as new leads. Nobody is messaged.</p>
        </div>
        <div class="row" style="gap:8px"><span class="grow"></span><button class="btn" value="cancel">Cancel</button><button type="button" class="btn primary" id="lb-pick-go">Move</button></div>
    </form>
</dialog>
@endsection

@push('scripts')
<script src="{{ asset('assets/leadbank.js') }}?v=6" defer></script>
@endpush
