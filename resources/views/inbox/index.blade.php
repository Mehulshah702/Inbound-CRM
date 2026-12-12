@extends('layouts.app')
@section('title', 'Chats')
@section('subtitle', 'Your WhatsApp, shared by the AI team and the people in it')

@push('head')
    <link rel="stylesheet" href="{{ asset('assets/chats.css') }}?v=10">
@endpush

@section('content')
<div class="wa" id="wa" data-mode="list" data-leads="{{ url('leads') }}">
    {{-- Chat list --}}
    <aside class="wa-list" aria-label="Chats">
        <div class="wa-list-h">
            <h2>Chats</h2>
            <button type="button" class="btn icon sm" id="wa-new-btn" title="New chat" aria-label="Start a new chat"><x-icon name="plus" /></button>
        </div>
        <div class="wa-search"><svg class="i" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="M20 20l-4.200-4.200"/></svg><input type="search" id="wa-q" placeholder="Search name, number or message" aria-label="Search chats"></div>
        <div class="wa-filters" id="wa-filters" role="tablist" aria-label="Filter chats"></div>
        <div class="wa-chats" id="wa-chats" role="listbox" aria-label="Chat list"><div class="wa-loading">Loading chats…</div></div>
        @if ($boot['testOnly'])<a class="wa-test-note" href="{{ route('channels') }}">No real WhatsApp number is linked yet. Chats here are from the test phone. Link a number →</a>@endif
    </aside>

    {{-- Conversation --}}
    <section class="wa-main" aria-label="Conversation">
        <div class="wa-empty" id="wa-empty">
            <div class="wa-empty-art" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M21 12a8 8 0 0 1-11.600 7.100L4 20l1-4.600A8 8 0 1 1 21 12z"/><path d="M9 11h6M9 14h4"/></svg></div>
            <h3>Pick a chat</h3>
            <p>The AI team answers new messages on its own. Open any chat to read along, reply yourself, or give it to someone.</p>
        </div>

        <div class="wa-conv" id="wa-conv" hidden>
            <header class="wa-conv-h">
                <button type="button" class="btn icon sm wa-back" id="wa-back" aria-label="Back to chats"><svg class="i" viewBox="0 0 24 24"><path d="M14.500 6l-6 6 6 6"/></svg></button>
                <span class="wa-av" id="wa-h-av"></span>
                <button type="button" class="wa-h-who" id="wa-h-who" title="Contact details"><b id="wa-h-name"></b><span id="wa-h-sub"></span></button>
                <div class="wa-stage" id="wa-stage" hidden>
                    <button type="button" class="wa-stage-btn" id="wa-stage-btn" aria-haspopup="menu" aria-expanded="false" title="Lead stage: click to move"><i class="dot"></i><span id="wa-stage-label"></span><svg class="i" viewBox="0 0 24 24"><path d="M6 9l6 6 6-6"/></svg></button>
                    <div class="wa-stage-menu" id="wa-stage-menu" role="menu" hidden></div>
                </div>
                <a class="btn sm wa-lead-btn" id="wa-lead-btn" hidden title="Open the full lead card"><x-icon name="leads" /><span>Lead</span></a>
                <div class="wa-handler" role="group" aria-label="Who answers this chat">
                    <button type="button" data-mode="ai" title="The AI team answers this chat">AI</button>
                    <button type="button" data-mode="human" title="You answer this chat; the AI stays quiet">Me</button>
                </div>
                <button type="button" class="btn icon sm" id="wa-ask-btn" title="Ask an AI employee to do something about this chat" aria-label="Ask an AI employee"><x-icon name="tasks" /></button>
                <button type="button" class="btn icon sm" id="wa-more-btn" title="More: search, pin, archive, export, block, delete" aria-label="More chat options" aria-haspopup="menu"><svg class="i" viewBox="0 0 24 24"><circle cx="12" cy="5.500" r="1.400"/><circle cx="12" cy="12" r="1.400"/><circle cx="12" cy="18.500" r="1.400"/></svg></button>
                <button type="button" class="btn icon sm" id="wa-remove-btn" title="Remove this chat or lead from Pilot" aria-label="Remove chat or lead"><svg class="i" viewBox="0 0 24 24"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 12a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2l1-12M9 7V4h6v3"/></svg></button>
                <button type="button" class="btn icon sm" id="wa-info-btn" title="Contact details" aria-label="Contact details"><svg class="i" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.010"/></svg></button>
            </header>
            <div class="wa-banner" id="wa-banner" hidden></div>
            <div class="wa-brief" id="wa-brief" hidden></div>
            <div class="wa-find" id="wa-find" hidden>
                <input type="search" id="wa-find-q" placeholder="Search in this chat" aria-label="Search in this chat">
                <span class="small muted" id="wa-find-n"></span>
                <button type="button" class="btn icon sm" id="wa-find-up" aria-label="Previous match">↑</button>
                <button type="button" class="btn icon sm" id="wa-find-down" aria-label="Next match">↓</button>
                <button type="button" class="btn icon sm" id="wa-find-x" aria-label="Close search">✕</button>
            </div>
            <div class="wa-msgs" id="wa-msgs" aria-live="polite"></div>
            <div class="wa-typing" id="wa-typing" hidden><span></span><span></span><span></span><em id="wa-typing-who"></em></div>
            <div class="wa-quick" id="wa-quick" hidden role="listbox" aria-label="Quick replies"></div>
            <div class="wa-reply" id="wa-reply" hidden></div>
            <div class="wa-att" id="wa-att" hidden></div>
            <form class="wa-compose" id="wa-compose" autocomplete="off">
                <div class="wa-attach-wrap">
                    <button type="button" class="btn icon sm" id="wa-attach" title="Attach a photo, video or document" aria-label="Attach a file" aria-haspopup="menu"><x-icon name="clip" /></button>
                    <div class="wa-att-menu" id="wa-att-menu" role="menu" hidden>
                        <button type="button" role="menuitem" id="wa-att-pc"><x-icon name="upload" /> Photo, video or document from this computer</button>
                        <button type="button" role="menuitem" id="wa-att-kb"><x-icon name="knowledge" /> File from Knowledge (brochure, price list…)</button>
                    </div>
                    <input type="file" id="wa-file" hidden>
                </div>
                <button type="button" class="btn icon sm" id="wa-quick-btn" title="Quick replies ( / )" aria-label="Quick replies"><x-icon name="bolt" /></button>
                <textarea id="wa-text" rows="1" placeholder="Type a message" aria-label="Message"></textarea>
                <button type="button" class="btn sm" id="wa-suggest" title="Let the AI draft a reply for you to check"><svg class="i" viewBox="0 0 24 24"><path d="M12 3l1.800 4.700L18.500 9.500 13.800 11.300 12 16l-1.800-4.700L5.500 9.500l4.700-1.800z"/><path d="M19 15l.800 2 2 .800-2 .800-.800 2-.800-2-2-.800 2-.800z"/></svg> Suggest</button>
                <button class="btn icon wa-send" id="wa-send" aria-label="Send"><svg class="i" viewBox="0 0 24 24"><path d="M4 12l16-8-6 16-2.500-6.500z"/></svg></button>
            </form>
            <div class="wa-compose-note" id="wa-note"></div>
        </div>
    </section>

    {{-- Contact and lead --}}
    <aside class="wa-info" id="wa-info" hidden aria-label="Contact details">
        <div class="wa-info-h"><h3>Contact</h3><button type="button" class="btn icon sm" id="wa-info-close" aria-label="Close"><x-icon name="x" /></button></div>
        <div class="wa-info-body" id="wa-info-body"></div>
    </aside>
</div>

<dialog id="dlg-wa-new">
    <form id="wa-new-form">
        <div class="dh"><h2>New chat</h2><button type="button" class="btn icon right" data-close aria-label="Close"><x-icon name="x" /></button></div>
        <div class="db fields">
            <div><label class="f" for="wn-phone">WhatsApp number</label><input id="wn-phone" name="phone" required inputmode="tel" placeholder="98765 43210"></div>
            <div><label class="f" for="wn-name">Name (optional)</label><input id="wn-name" name="name" maxlength="120"></div>
            <div class="full"><label class="f" for="wn-msg">First message</label><textarea id="wn-msg" name="message" required maxlength="4000" placeholder="Namaste! This is … from {{ \App\Pilot\Settings::get('business_name') }}."></textarea></div>
            <div class="full"><label class="switch"><input type="checkbox" name="ai" value="1" checked><i></i> Let the AI team answer when they reply</label></div>
            <div class="full hint">A lead is created for the number. Message people only if they expect to hear from you: unwanted messages can get a WhatsApp number blocked.</div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Send</button></div>
    </form>
</dialog>

<dialog id="dlg-wa-kb">
    <div class="dh"><h2>Send a file from Knowledge</h2><button type="button" class="btn icon right" data-close aria-label="Close"><x-icon name="x" /></button></div>
    <div class="db wa-kb-list" id="wa-kb-list"></div>
</dialog>

<dialog id="dlg-wa-ask">
    <form id="wa-ask-form">
        <div class="dh"><h2>Ask an AI employee</h2><button type="button" class="btn icon right" data-close aria-label="Close"><x-icon name="x" /></button></div>
        <div class="db fields">
            <div class="full"><label class="f" for="wa-ask-who">Who</label><select id="wa-ask-who" name="agent_id"></select></div>
            <div class="full"><label class="f" for="wa-ask-text">What should they do about this chat?</label><textarea id="wa-ask-text" name="text" required maxlength="1000" placeholder="e.g. Send him the price list, and follow up on Monday if he does not reply"></textarea></div>
            <div class="full hint">They read the chat first, then act: messages, follow-ups, orders, notes. Everything they do is listed in the contact panel.</div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Give the task</button></div>
    </form>
</dialog>

<dialog id="dlg-wa-remove">
    <form id="wa-remove-form">
        <div class="dh"><h2 id="wa-remove-title">Remove from Pilot</h2><button type="button" class="btn icon right" data-close aria-label="Close"><x-icon name="x" /></button></div>
        <div class="db fields">
            <div class="full"><label class="switch"><input type="checkbox" name="chat" checked><i></i> Remove this chat and its messages from Pilot</label></div>
            <div class="full wa-indent"><label class="switch"><input type="checkbox" name="phone"><i></i> Also delete the chat on my phone</label></div>
            <div class="full" id="wa-remove-lead-row"><label class="switch"><input type="checkbox" name="lead" checked><i></i> Remove the lead from the Sales pipeline</label></div>
            <div class="full hint">Older messages from the phone will not bring a removed chat back. If this person writes again, a new chat starts, and the AI treats them as a new lead. To stop all messages to them, use “Do not message this person” in the contact panel instead.</div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn danger" id="wa-remove-go">Remove</button></div>
    </form>
</dialog>
<script type="application/json" id="wa-pipes">{!! json_encode(collect(\App\Pilot\Pipeline::all())->mapWithKeys(fn ($p) => [$p['key'] => $p['stages']]), JSON_HEX_TAG) !!}</script>
@endsection

@push('scripts')
<script>window.PILOT_CHATS = {!! json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS) !!};</script>
<script src="{{ asset('assets/chats.js') }}?v=15"></script>
@endpush
