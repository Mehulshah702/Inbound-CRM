@extends('layouts.app')
@section('title', 'Settings')
@section('subtitle', 'Business, team rules, connections, and how Pilot looks for you')

@php
    $may = auth()->user()->allows('settings');
    $prefs = auth()->user()->prefs();
    $tabs = array_filter([
        'business' => $may ? ['Business', 'office'] : null, 'ai' => $may ? ['AI and automation', 'bolt'] : null, 'whatsapp' => $may ? ['WhatsApp', 'whatsapp'] : null,
        'payments' => $may ? ['Payments and orders', 'rupee'] : null, 'rules' => $may ? ['Working rules', 'followup'] : null, 'floor' => $may ? ['Office floor', 'cube'] : null, 'data' => $may ? ['Data room and Drive', 'knowledge'] : null,
        'security' => auth()->user()->is_director ? ['Security', 'approve'] : null,
        'sep' => ['', ''], 'appearance' => ['Appearance', 'sun'], 'workspace' => ['Workspace', 'tasks'], 'account' => ['Your account', 'user'],
    ]);
@endphp

@section('content')
<form method="post" action="{{ route('settings.save') }}" class="settings" id="settings-form">
    @csrf
    <nav class="card set-nav" aria-label="Settings sections">
        @foreach ($tabs as $key => [$label, $icon])
            @if ($key === 'sep')<div class="sep"></div>@else<button type="button" data-set="{{ $key }}"><x-icon :name="$icon" /> {{ $label }}</button>@endif
        @endforeach
    </nav>

    <div>
        @if ($may)
        <section class="set-panel" data-panel="business">
    <div class="card">
        <div class="card-h"><span class="ico"><x-icon name="office" /></span><h2>Business</h2></div>
        <div class="fields">
            <div><label class="f">Business name</label><input type="text" name="business_name" value="{{ $s['business_name'] }}" required></div>
            <div><label class="f">Assistant name (shown to customers)</label><input type="text" name="assistant_name" value="{{ $s['assistant_name'] }}" required></div>
            <div><label class="f">Business phone</label><input type="text" name="business_phone" value="{{ $s['business_phone'] }}" placeholder="919876543210"></div>
            <div><label class="f">Website</label><input type="text" name="business_website" value="{{ $s['business_website'] }}"></div>
            <div class="full"><label class="f">About the business</label><textarea name="business_about">{{ $s['business_about'] }}</textarea></div>
            <div class="full"><label class="f">Languages to reply in</label><input type="text" name="languages" value="{{ $s['languages'] }}"></div>
            <div><label class="f">Claims the AI may make</label><textarea name="approved_claims" placeholder="Only what you can prove and are allowed to say">{{ $s['approved_claims'] }}</textarea></div>
            <div><label class="f">Things the AI must never say</label><textarea name="banned_claims">{{ $s['banned_claims'] }}</textarea></div>
        </div>
    </div>
        </section>

        <section class="set-panel" data-panel="ai">
    @php
        $apOn = ($s['ai_replies'] ?? '1') === '1';
        $apChan = \App\Models\Channel::where('is_active', true)->where('driver', 'walite')->first();
        $apConnected = $apChan && $apChan->status === 'connected';
        $apKeyOk = $s['ai_provider'] === 'local' || ($s['ai_api_key'] && (!$aiError));
        $apChats = \App\Models\Lead::where('mode', 'ai')->whereNotIn('stage', ['won', 'lost'])->count();
        $apWaiting = \App\Models\Approval::where('status', 'pending')->count() + (class_exists(\App\Models\Question::class) ? \App\Models\Question::where('status', 'open')->count() : 0);
    @endphp
    <div class="card" id="autopilot">
        <div class="card-h"><span class="ico"><x-icon name="bolt" /></span><div><h2>WhatsApp Autopilot</h2><div class="tiny muted">The AI runs your WhatsApp like a trusted salesperson — answering, quoting dealer and bulk prices, and taking orders on your behalf. It only comes to you for the few things below.</div></div></div>
        <button type="button" id="ap-power" class="ap-power {{ $apOn ? 'on' : '' }}" data-url="{{ route('ai.replies') }}" aria-pressed="{{ $apOn ? 'true' : 'false' }}">
            <span class="ap-power-dot"></span>
            <span class="ap-power-txt"><b data-on="Autopilot is ON" data-off="Autopilot is PAUSED">{{ $apOn ? 'Autopilot is ON' : 'Autopilot is PAUSED' }}</b><small data-on="Answering WhatsApp on your behalf. Tap to pause while you handle it yourself." data-off="Not replying automatically. Tap to let the AI take over your WhatsApp.">{{ $apOn ? 'Answering WhatsApp on your behalf. Tap to pause while you handle it yourself.' : 'Not replying automatically. Tap to let the AI take over your WhatsApp.' }}</small></span>
            <span class="ap-power-act" data-on="Pause" data-off="Turn on">{{ $apOn ? 'Pause' : 'Turn on' }}</span>
        </button>
        <p class="tiny muted" style="margin:8px 2px 0">This is the same switch as the <b>AI replies</b> toggle in the top bar and the sidebar — one control everywhere. When you're at the PC, turn it on to let the AI reply; pause it to answer yourself.</p>
        <div class="ap-grid">
            <div class="ap-stat {{ $apConnected ? 'ok' : 'bad' }}"><span>WhatsApp</span><b>{{ $apConnected ? 'Connected' : ($apChan ? 'Reconnecting' : 'Not linked') }}</b><small>{{ $apChan ? ($apChan->name ?: $apChan->phone) : 'Add a number below' }}</small></div>
            <div class="ap-stat {{ $apKeyOk ? 'ok' : 'bad' }}"><span>AI</span><b>{{ $s['ai_provider'] === 'local' ? 'Rule-based' : ($apKeyOk ? 'Ready' : 'Check key') }}</b><small>{{ $s['ai_provider'] === 'local' ? 'No key — basic replies' : ($apKeyOk ? 'Natural conversations' : 'See AI brain below') }}</small></div>
            <div class="ap-stat"><span>On AI now</span><b>{{ $apChats }}</b><small>live chats handled</small></div>
            <a class="ap-stat {{ $apWaiting ? 'warn' : '' }}" href="{{ route('approvals') }}"><span>Waiting for you</span><b>{{ $apWaiting }}</b><small>{{ $apWaiting ? 'needs your confirmation →' : 'nothing pending' }}</small></a>
        </div>
        <div class="ap-two">
            <div class="ap-col"><h3>It handles on its own</h3><ul class="ap-list yes">
                <li>Answers questions and quotes dealer, bulk and wholesale prices from your price list</li>
                <li>Negotiates within your discount limit and takes the full order</li>
                <li>Reads photos, PDFs and voice notes; sends your brochure or price list</li>
                <li>Follows up when a customer goes quiet, in your working hours</li>
            </ul></div>
            <div class="ap-col"><h3>It comes to you only for</h3><ul class="ap-list ask">
                <li><b>Confirm</b> — a discount above your {{ $s['max_discount_percent'] }}% limit, or a payment a customer says they made</li>
                <li><b>Answer</b> — a price or detail that isn't in your Knowledge yet (it keeps the customer waiting warmly)</li>
                <li><b>Take over</b> — a complaint it can't settle, or a customer who insists on a person</li>
            </ul>
            <p class="tiny muted">These reach you here and in the bell at the top. Set how much it can discount itself under <b>Sales</b>, and your Knowledge answers on the <a href="{{ route('knowledge') }}">Knowledge</a> page.</p></div>
        </div>
        <div class="full" style="margin-top:14px">
            <input type="hidden" name="autopilot_keep_after_owner" value="0">
            <label class="switch"><input type="checkbox" name="autopilot_keep_after_owner" value="1" @checked(($s['autopilot_keep_after_owner'] ?? '0') === '1')><i></i> Keep the AI on a chat even after I reply from my phone</label>
            <div class="hint">On: after you type from your own phone, the AI reads what you said and carries on when the customer writes next. Off: that chat moves to you until you hand it back.</div>
        </div>
    </div>

    <div class="card" id="ai">
        <div class="card-h"><span class="ico"><x-icon name="bolt" /></span><h2>AI brain</h2></div>
        <div class="fields">
            <div><label class="f">AI service</label>
                <select name="ai_provider">
                    <option value="local" @selected($s['ai_provider'] === 'local')>Rule-based mode (no AI key needed)</option>
                    <option value="anthropic" @selected($s['ai_provider'] === 'anthropic')>Claude (Anthropic)</option>
                    <option value="openai" @selected($s['ai_provider'] === 'openai')>OpenAI</option>
                    <option value="gemini" @selected($s['ai_provider'] === 'gemini')>Gemini (Google)</option>
                </select>
                <div class="hint">Rule-based mode follows fixed rules and your Knowledge page. An AI service gives natural conversations in any language.</div>
            </div>
            <div class="full"><label class="switch"><input type="checkbox" name="ai_web_fallback" value="1" @checked(($s['ai_web_fallback'] ?? '1') !== '0')><i></i> When Knowledge has no answer, look it up on the internet and reply with the real answer</label>
                <div class="hint">General facts only (what a product does, how to use it); never your prices or promises. Each answer found is saved in Knowledge as a suggestion for you to check and switch on.</div></div>
            <div><label class="f">API key</label><input type="text" class="secret" name="ai_api_key" autocomplete="off" autocapitalize="off" spellcheck="false" data-lpignore="true" data-1p-ignore placeholder="{{ $s['ai_api_key'] ? 'Saved. Leave empty to keep it' : 'Paste your key' }}"></div>
            <div class="full"><label class="f">Model name (optional)</label><input type="text" name="ai_model" value="{{ $s['ai_model'] }}" placeholder="Default: {{ implode(' / ', $models) }}"><div class="hint">Leave empty to use the default for the chosen service. Best left empty: Pilot asks the service which models your key can use and picks one. A wrong name here is ignored.</div></div>
        </div>
        <div class="row wrap" style="margin-top:14px"><button class="btn primary" formaction="{{ route('settings.test') }}" formnovalidate>Save and test the AI connection</button><span class="small muted">Paste the key, press this once. It saves the key and makes one real call.</span></div>
        <div class="ai-status {{ $aiError ? 'bad' : ($s['ai_provider'] !== 'local' && $s['ai_api_key'] ? ($aiTest && $aiTest['ok'] ? 'ok' : '') : '') }}" style="margin-top:14px">
            <div><span>Service</span><b>{{ ['local' => 'None (rule-based mode)', 'anthropic' => 'Claude', 'openai' => 'OpenAI', 'gemini' => 'Gemini'][$s['ai_provider']] ?? $s['ai_provider'] }}</b></div>
            <div><span>Key</span><b>{{ $s['ai_api_key'] ? 'Saved, ends with …'.substr($s['ai_api_key'], -4) : 'Not saved' }}</b></div>
            <div><span>Model in use</span><b>{{ $s['ai_model'] ?: ($aiModel ?: 'Decided on first call') }}</b></div>
            <div><span>Last test</span><b>{{ $aiTest ? ($aiTest['ok'] ? 'Passed' : 'Failed').' · '.\Carbon\Carbon::parse($aiTest['at'])->diffForHumans() : 'Not tested yet' }}</b></div>
            @if (! empty($aiTest['steps']))
                <ol class="ai-steps">@foreach ($aiTest['steps'] as $st)<li class="{{ $st['ok'] ? 'ok' : 'bad' }}"><b>{{ $st['ok'] ? '✓' : '✕' }} {{ $st['label'] }}</b><span>{{ $st['detail'] }}</span></li>@endforeach</ol>
            @elseif ($aiError || ($aiTest && ! $aiTest['ok']))<p>{{ $aiError ?: $aiTest['text'] }}</p>@endif
            @php
                $k = (string) $s['ai_api_key'];
                $looks = str_starts_with($k, 'sk-ant-') ? 'anthropic' : (str_starts_with($k, 'AIza') ? 'gemini' : (str_starts_with($k, 'sk-') ? 'openai' : null));
            @endphp
            @if ($k && $looks && $s['ai_provider'] !== 'local' && $looks !== $s['ai_provider'])<p>This key looks like a {{ ['anthropic' => 'Claude', 'openai' => 'OpenAI', 'gemini' => 'Gemini'][$looks] }} key, but the service is set to {{ ['anthropic' => 'Claude', 'openai' => 'OpenAI', 'gemini' => 'Gemini'][$s['ai_provider']] }}. Choose the matching service.</p>@endif
        </div>
    </div>
            <div class="card">
                <div class="card-h"><span class="ico"><x-icon name="leads" /></span><h2>Works with or without AI</h2></div>
                <div class="opt-row"><div><b>Rule-based mode</b><p>With no AI key, the team still replies, takes orders, follows up and reports, using fixed rules and your Knowledge page.</p></div><span class="chip {{ $s['ai_provider'] === 'local' ? 'mint' : '' }}">{{ $s['ai_provider'] === 'local' ? 'In use now' : 'Backup if AI fails' }}</span></div>
                <div class="opt-row"><div><b>AI mode</b><p>With an AI key, conversations are natural in any language. If the service fails, rule-based mode takes over until it recovers.</p></div><span class="chip {{ $s['ai_provider'] !== 'local' && $s['ai_api_key'] ? 'mint' : '' }}">{{ $s['ai_provider'] !== 'local' && $s['ai_api_key'] ? 'In use now' : 'Add a key above' }}</span></div>
                <div class="opt-row"><div><b>Research on the live web</b><p>Tasks like "collect 10 shops in Vadodara" use the AI service's own web search (Claude, OpenAI and Gemini each have one). With no key such tasks are not invented: the employee says it could not do them.</p></div><span class="chip {{ $canSearch ? 'mint' : 'amber' }}">{{ $canSearch ? 'Available' : 'Needs an AI key' }}</span></div>
                <div class="opt-row"><div><b>People</b><p>Add real team members under Team. Chats the AI hands over go to the right person, and anyone can take over a chat from the Inbox.</p></div><a class="btn sm" href="{{ route('team') }}">Open Team</a></div>
            </div>
    <div class="card" id="skills" style="margin-top:16px">
        <div class="card-h"><span class="ico"><x-icon name="leads" /></span><h2>Sales skills</h2></div>
        <p class="small muted" style="margin:-6px 0 12px">How your AI team understands customers and sells. Before every reply it reads what it knows about the customer (who they are, what they need, how they like to talk) and picks the skills below that fit the moment. It also looks at photos, reads documents and listens to voice messages customers send{{ in_array($s['ai_provider'], ['openai', 'gemini']) ? '' : ' (voice messages need an OpenAI or Gemini key)' }}.</p>
        <input type="hidden" name="skills_sent" value="1">
        @php $off = array_filter(explode(',', (string) ($s['skills_off'] ?? ''))); @endphp
        <div class="skill-grid">
            @foreach (\App\Pilot\Ai\Skills::PLAYBOOKS as $k => [$title, $when, $text])
                <label class="skill {{ $k === 'mirror' ? 'locked' : '' }}" title="{{ $text }}">
                    <input type="checkbox" name="skills[]" value="{{ $k }}" @checked(! in_array($k, $off)) @disabled($k === 'mirror')>
                    <span><b>{{ $title }}</b><small>{{ $when }}</small></span>
                </label>
            @endforeach
        </div>
        <div style="margin-top:14px"><label class="f" for="sales_rules">Your own sales rules (optional)</label>
            <textarea id="sales_rules" name="sales_rules" rows="4" maxlength="3000" placeholder="For example: Always offer the 5 L pack to farmers with more than 2 acres. Never promise delivery dates. Call dealers &quot;bhai&quot;.">{{ $s['sales_rules'] ?? '' }}</textarea>
            <div class="hint">The AI follows these in every chat, on top of the skills.</div></div>
    </div>
    <div class="card" id="maps" style="margin-top:16px">
        <div class="card-h"><span class="ico"><x-icon name="pin" /></span><h2>Maps (Lead map)</h2></div>
        <input type="hidden" name="map_sent" value="1">
        <p class="small muted" style="margin:-6px 0 12px">The Lead map works without any key, on OpenStreetMap. Add a Google Maps key to see the real Google map and to find businesses on Google Maps, with their phone numbers, ratings and exact locations.</p>
        <div class="fields">
            <div><label class="f">Map look</label><select name="map_style">
                @foreach (['osm' => 'OpenStreetMap (free, no key)', 'light' => 'Light, clean (free, no key)', 'satellite' => 'Satellite (free, no key)', 'google' => 'Google Maps (needs the key below)'] as $mk => $ml)<option value="{{ $mk }}" @selected(($s['map_style'] ?? 'osm') === $mk)>{{ $ml }}</option>@endforeach
            </select></div>
            <div><label class="f">Google Maps API key (optional)</label><input type="text" class="secret" name="google_maps_key" autocomplete="off" autocapitalize="off" spellcheck="false" data-lpignore="true" data-1p-ignore placeholder="{{ ($s['google_maps_key'] ?? '') ? 'Saved, ends with …'.substr($s['google_maps_key'], -4).'. Leave empty to keep it' : 'AIza…' }}"></div>
            <div class="full"><label class="check"><input type="checkbox" name="map_google_places" value="1" @checked(($s['map_google_places'] ?? '1') === '1')> Also search Google Maps for businesses when a key is saved</label>
                <label class="check"><input type="checkbox" name="map_osm" value="1" @checked(($s['map_osm'] ?? '0') === '1')> Also search OpenStreetMap listings (free, but few Indian shops and often slow)</label>
                @if ($s['google_maps_key'] ?? '')<label class="check"><input type="checkbox" name="google_maps_key_remove" value="1"> Remove the saved Google key</label>@endif</div>
        </div>
        <details class="hint" style="margin-top:10px"><summary>How to get a Google Maps key (5 minutes)</summary>
            <ol style="margin:8px 0 0;padding-left:18px;line-height:1.7">
                <li>Open <b>console.cloud.google.com</b>, sign in, and create a project (for example "Pilot").</li>
                <li>Billing → link a billing account. Google gives a free monthly allowance; small use usually costs nothing, but Google may charge beyond it.</li>
                <li>APIs &amp; Services → Library → enable <b>Map Tiles API</b>, <b>Places API (New)</b> and <b>Geocoding API</b>.</li>
                <li>APIs &amp; Services → Credentials → Create credentials → API key. Copy it and paste it above.</li>
                <li>Recommended: edit the key → API restrictions → allow only those three APIs, and set a daily quota limit.</li>
            </ol>
        </details>
    </div>
        </section>

        <section class="set-panel" data-panel="whatsapp">
    <div class="card" id="whatsapp">
        <div class="card-h"><span class="ico"><x-icon name="whatsapp" /></span><h2>WhatsApp gateway (wa-gateway)</h2></div>
        <div class="fields">
            <div class="full"><label class="f">Gateway URL</label><input type="text" name="gateway_url" value="{{ $s['gateway_url'] }}"></div>
            <div><label class="f">Gateway API key</label><input type="text" class="secret" name="gateway_key" autocomplete="off" autocapitalize="off" spellcheck="false" data-lpignore="true" data-1p-ignore placeholder="{{ $s['gateway_key'] ? 'Saved. Leave empty to keep it' : 'Same as GATEWAY_API_KEY in wa-gateway/.env' }}"></div>
            <div><label class="f">Webhook secret</label><input type="text" class="secret" name="webhook_secret" autocomplete="off" autocapitalize="off" spellcheck="false" data-lpignore="true" data-1p-ignore placeholder="{{ $s['webhook_secret'] ? 'Saved. Leave empty to keep it' : 'Same as WEBHOOK_SECRET in wa-gateway/.env' }}"></div>
            <div class="full"><label class="f">Put this in wa-gateway/.env as CRM_WEBHOOK_URL</label>
                <div class="row"><input type="text" readonly value="{{ $webhook }}"><button type="button" class="btn icon" data-copy="{{ $webhook }}"><x-icon name="copy" /></button></div>
                <div class="hint">One gateway sends to one webhook address. To run Pilot and SetuCRM together, start a second copy of wa-gateway on another port (for example 3101) with its own data folder.</div>
            </div>
        </div>
    </div>
        </section>

        <section class="set-panel" data-panel="payments">
    <div class="card">
        <div class="card-h"><span class="ico"><x-icon name="rupee" /></span><h2>Payments, shipping and discounts</h2></div>
        <div class="fields">
            <div><label class="f">UPI ID</label><input type="text" name="upi_id" value="{{ $s['upi_id'] }}" placeholder="yourname@bank"><div class="hint">Customers get this with a tap-to-pay link. You confirm the payment under Approvals or Orders.</div></div>
            <div><label class="f">UPI payee name</label><input type="text" name="upi_name" value="{{ $s['upi_name'] }}"></div>
            <div><label class="f">Shipping fee (₹)</label><input type="number" step="1" name="shipping_fee" value="{{ $s['shipping_fee'] }}"></div>
            <div><label class="f">Free shipping above (₹, 0 = never)</label><input type="number" step="1" name="free_shipping_above" value="{{ $s['free_shipping_above'] }}"></div>
            <div><label class="f">Biggest discount the AI may give (%)</label><input type="number" name="max_discount_percent" value="{{ $s['max_discount_percent'] }}" required><div class="hint">Anything higher comes to you for approval.</div></div>
            <div style="align-self:center"><label class="switch"><input type="checkbox" name="cod_enabled" value="1" @checked($s['cod_enabled'] === '1')><i></i> Offer Cash on Delivery</label></div>
        </div>
    </div>
        </section>

        <section class="set-panel" data-panel="rules">
    <div class="card">
        <div class="card-h"><span class="ico"><x-icon name="followup" /></span><h2>Working rules</h2></div>
        <div class="fields">
            <div><label class="f">Follow-ups and broadcasts start at</label><input type="time" name="work_start" value="{{ $s['work_start'] }}" required></div>
            <div><label class="f">and stop at</label><input type="time" name="work_end" value="{{ $s['work_end'] }}" required><div class="hint">Replies to customers are sent at any hour.</div></div>
            <div><label class="f">Wait before replying (seconds)</label><input type="number" name="reply_delay_seconds" value="{{ $s['reply_delay_seconds'] }}" required></div>
            <div><label class="f">Typing gap between bubbles (seconds)</label><input type="number" name="typing_seconds" value="{{ $s['typing_seconds'] }}" required></div>
            <div><label class="f">Most follow-ups per day</label><input type="number" name="daily_followup_cap" value="{{ $s['daily_followup_cap'] }}" required></div>
            <div><label class="f">Daily report hour (0–23)</label><input type="number" name="report_hour" value="{{ $s['report_hour'] }}" required></div>
            <div><label class="f">Ask for a review after (days from delivery)</label><input type="number" name="review_after_days" value="{{ $s['review_after_days'] }}" required></div>
            <div><label class="f">Reorder reminder after (days from delivery)</label><input type="number" name="reorder_after_days" value="{{ $s['reorder_after_days'] }}" required></div>
            <div><label class="f">Broadcast messages per minute</label><input type="number" name="broadcast_per_minute" value="{{ $s['broadcast_per_minute'] }}" required></div>
            <div><label class="f">Broadcast messages per day</label><input type="number" name="broadcast_per_day" value="{{ $s['broadcast_per_day'] }}" required></div>
        </div>
    </div>
                    <div class="card">
                <div class="card-h"><span class="ico"><x-icon name="bolt" /></span><h2>Quick replies and actions</h2></div>
                <div class="fields">
                    <div class="full"><label class="f" for="quick_replies">Quick replies in the chat box (one per line, type / to use them)</label><textarea id="quick_replies" name="quick_replies" rows="5" placeholder="Leave empty to use the built-in ones">{{ $s['quick_replies'] }}</textarea></div>
                    <div><label class="f" for="act_new_contacts">Messages to numbers that never wrote to us</label><select id="act_new_contacts" name="act_new_contacts"><option value="owner" @selected($s['act_new_contacts'] === 'owner')>Allowed when you gave the instruction; otherwise ask me</option><option value="ask" @selected($s['act_new_contacts'] === 'ask')>Always ask me first</option></select></div>
                    <div><label class="f" for="act_send_cap">Most messages one task may send before asking you</label><input id="act_send_cap" type="number" name="act_send_cap" min="1" max="500" value="{{ $s['act_send_cap'] }}"></div>
                    <div class="full row" style="gap:22px;flex-wrap:wrap">
                        <label class="switch"><input type="checkbox" name="wa_read_receipts" value="1" @checked($s['wa_read_receipts'] !== '0')><i></i> Blue ticks: show customers their messages were read when a chat is opened or answered</label>
                        <label class="switch"><input type="checkbox" name="wa_typing" value="1" @checked($s['wa_typing'] !== '0')><i></i> Show "typing…" before AI replies</label>
                    </div>
                </div>
            </div>
</section>

        @if (auth()->user()->is_director)
        <section class="set-panel" data-panel="security">
            <div class="card">
                <div class="card-h"><span class="ico"><x-icon name="approve" /></span><h2>Data center passcode</h2></div>
                <p class="muted" style="margin:-4px 0 12px">The data center (Data room) opens only with this passcode, for {{ \App\Pilot\DataCenter::MINUTES }} minutes at a time. {{ \App\Pilot\DataCenter::isDefault() ? 'It is still the starting passcode: change it now.' : '' }} Who may enter is set per role (Team → Roles → "Enter the data center").</p>
                <div class="fields">
                    <div><label class="f" for="dc-current">Current passcode</label><input type="password" id="dc-current" name="current" form="dc-code-form" inputmode="numeric" maxlength="8" autocomplete="off"></div>
                    <div></div>
                    <div><label class="f" for="dc-new">New passcode (4 to 8 digits)</label><input type="password" id="dc-new" name="code" form="dc-code-form" inputmode="numeric" maxlength="8" autocomplete="new-password"></div>
                    <div><label class="f" for="dc-new2">New passcode again</label><input type="password" id="dc-new2" name="code_confirmation" form="dc-code-form" inputmode="numeric" maxlength="8" autocomplete="new-password"></div>
                </div>
                <div class="row" style="justify-content:flex-end;margin-top:12px"><button class="btn primary" form="dc-code-form">Change passcode</button></div>
            </div>
            <div class="card">
                <div class="card-h"><span class="ico"><x-icon name="whatsapp" /></span><h2>Your personal assistant on WhatsApp</h2></div>
                <p class="muted" style="margin:-4px 0 12px">Messages from your own number to the business WhatsApp are treated as instructions, not as a customer. Write "Leaving, back at 5", "I'm back", "Status", or any task ("Send the price list to Ramesh 98765 43210") and the assistant replies there.</p>
                <input type="hidden" name="owner_phones_sent" value="1" data-default="1">
                <div class="fields">
                    <div><label class="f" for="owner_phones">Your own WhatsApp number(s)</label><input id="owner_phones" type="text" name="owner_phones" value="{{ old('owner_phones', $s['owner_phones'] ?? '') }}" placeholder="98765 43210" inputmode="tel" autocomplete="off">
                        <div class="hint">Not the business number. Separate two numbers with a comma.</div></div>
                    <div style="align-self:center"><label class="switch"><input type="checkbox" name="away_forward_urgent" value="1" @checked(($s['away_forward_urgent'] ?? '1') !== '0')><i></i> While I'm away, send urgent customer messages to my number</label></div>
                </div>
            </div>
        </section>
        @endif

        <section class="set-panel" data-panel="data">
            <div class="card">
                <div class="card-h"><span class="ico"><x-icon name="knowledge" /></span><h2>Where results are saved</h2></div>
                <p class="small muted" style="margin-bottom:12px">Every finished task is filed in the <a href="{{ route('dataroom') }}" style="color:var(--mint)">Data room</a>. You can also keep a copy outside Pilot in either of these ways.</p>
                <div class="fields">
                    <div class="full"><label class="f" for="drive_folder">1. Save copies to a folder on this computer</label><input id="drive_folder" type="text" name="drive_folder" value="{{ old('drive_folder', $s['drive_folder']) }}" placeholder="/Users/you/Library/CloudStorage/GoogleDrive-you@gmail.com/My Drive/Pilot Data Room">
                        <div class="hint">Easiest way to reach Google Drive: install "Google Drive for desktop", then put the path of a folder inside your Drive here. Each result is written as a .md file, and lists also as .csv (opens in Google Sheets or Excel). Any other folder works too.</div></div>
                </div>
            </div>
            <div class="card">
                <div class="card-h"><span class="ico"><x-icon name="copy" /></span><h2>2. Connect Google Drive directly</h2><span class="chip {{ $googleOn ? 'mint' : '' }} right">{{ $googleOn ? 'Connected' : 'Not connected' }}</span></div>
                <p class="small muted" style="margin-bottom:12px">For a live server, or if you do not use Google Drive for desktop. Results are uploaded as Google Docs into a Drive folder called "Pilot Data Room". Pilot can only see the files it creates.</p>
                <div class="fields">
                    <div><label class="f" for="google_client_id">Google client ID</label><input id="google_client_id" type="text" name="google_client_id" value="{{ $s['google_client_id'] }}" autocomplete="off" spellcheck="false"></div>
                    <div><label class="f" for="google_client_secret">Google client secret</label><input id="google_client_secret" type="text" class="secret" name="google_client_secret" autocomplete="off" spellcheck="false" data-lpignore="true" placeholder="{{ $s['google_client_secret'] ? 'Saved. Leave empty to keep it' : '' }}"></div>
                    <div class="full"><label class="f">Redirect address to enter in Google Cloud</label><div class="row"><input type="text" readonly value="{{ $googleRedirect }}" aria-label="Redirect address"><button type="button" class="btn icon" data-copy="{{ $googleRedirect }}" aria-label="Copy"><x-icon name="copy" /></button></div>
                        <div class="hint">One-time setup in Google Cloud Console: create a project → enable "Google Drive API" → OAuth consent screen (add your own email as a test user) → Credentials → Create OAuth client ID → Web application → add the address above under "Authorised redirect URIs". Paste the client ID and secret here, press Save settings, then Connect.</div></div>
                </div>
                <div class="row wrap" style="margin-top:14px">
                    @if ($googleOn)<button class="btn sm danger" formaction="{{ route('google.disconnect') }}" formnovalidate>Disconnect Google Drive</button>
                    @else<a class="btn sm primary" href="{{ route('google.connect') }}">Connect Google Drive</a>@endif
                </div>
            </div>
        </section>

        <section class="set-panel" data-panel="floor">
            <div class="card">
                <div class="card-h"><span class="ico"><x-icon name="cube" /></span><h2>Office floor</h2></div>
                <div class="fields">
                    <div><label class="f" for="office_columns">Offices per row</label>
                        <select id="office_columns" name="office_columns">@foreach ([2, 3, 4, 5] as $n)<option value="{{ $n }}" @selected((int) $s['office_columns'] === $n)>{{ $n }} offices in a row</option>@endforeach</select>
                        <div class="hint">Fewer per row makes a deeper floor, more per row makes a wider one.</div></div>
                    <div class="full"><label class="f">Shared areas on the floor</label>
                        <div class="row wrap" style="gap:8px 18px">@foreach (['reception' => 'Reception and client waiting area', 'pantry' => 'Pantry (coffee, tea, snacks, water)', 'lounge' => 'Lounge', 'meeting' => 'Meeting room with TV', 'play' => 'Play area', 'dataroom' => 'Data room'] as $k => $v)<label class="switch"><input type="checkbox" name="office_zones[]" value="{{ $k }}" @checked(in_array($k, $zones))><i></i> {{ $v }}</label>@endforeach</div>
                        <div class="hint">The company name on the reception wall comes from Business → Business name.</div></div>
                    <div><label class="f">Offices, employees and roles</label><a class="btn" href="{{ route('team') }}">Open the team builder</a><div class="hint">Add rooms and people there. The floor rebuilds itself.</div></div>
                </div>
            </div>
            <div class="card">
                <div class="card-h"><span class="ico"><x-icon name="broadcast" /></span><h2>Live office feed (API)</h2></div>
                <p class="small muted" style="margin-bottom:10px">A read-only address that returns the live office as JSON: every employee, what they are doing, today's numbers, notices and recent activity. Use it for a wall screen or to connect another system. Anyone with this address can read it, so share it carefully.</p>
                <div class="row"><input type="text" readonly value="{{ $liveUrl }}" aria-label="Live office feed address"><button type="button" class="btn icon" data-copy="{{ $liveUrl }}" title="Copy" aria-label="Copy the address"><x-icon name="copy" /></button><a class="btn sm" href="{{ $liveUrl }}" target="_blank" rel="noopener">Open</a><button class="btn sm" formaction="{{ route('settings.token') }}" formnovalidate data-ask="Create a new address? The current one stops working.">New address</button></div>
            </div>
        </section>
        @endif

        <section class="set-panel" data-panel="appearance">
            <div class="card">
                <div class="card-h"><span class="ico"><x-icon name="sun" /></span><h2>Appearance</h2><span class="small muted right">Saved to your login as you change it</span></div>
                @php $uiNow = \App\Support\Ui::current(); @endphp
                <div class="opt-row"><div><b>Interface</b><p>Studio is the new interface: cleaner menu, search with ⌘K, a New menu and five styles, including Kommo CRM. Classic is the earlier look.</p></div>
                    <div class="seg" data-pref="ui" data-reload="1">@foreach (['auto' => 'Company default ('.(\App\Support\Ui::companyUi() === 'studio' ? 'Studio' : 'Classic').')', 'studio' => 'Studio', 'classic' => 'Classic'] as $k => $v)<button type="button" data-v="{{ $k }}" class="{{ $prefs['ui'] === $k ? 'on' : '' }}">{{ $v }}</button>@endforeach</div></div>
                <div class="opt-row st-only"><div><b>Menu</b><p>Compact: the everyday screens as icons with short names, everything else under More. Full list: every screen by name.</p></div>
                    <div class="seg" data-pref="menu" data-reload="1">@foreach (['rail' => 'Compact', 'panel' => 'Full list'] as $k => $v)<button type="button" data-v="{{ $k }}" class="{{ ($prefs['menu'] ?? 'rail') === $k ? 'on' : '' }}">{{ $v }}</button>@endforeach</div></div>
                <div class="opt-row st-styles-row"><div><b>Style</b><p>Colours of the Studio interface. Light or dark comes with the style.</p></div>
                    <div class="st-styles" data-pref="style" data-reload="1">
                        <button type="button" data-v="auto" class="st-style {{ $prefs['style'] === 'auto' ? 'on' : '' }}"><span class="st-sw">@foreach (\App\Support\Ui::STYLES[\App\Support\Ui::companyStyle()]['swatch'] as $c)<i style="background:{{ $c }}"></i>@endforeach</span><b>Company default</b><small>{{ \App\Support\Ui::STYLES[\App\Support\Ui::companyStyle()]['label'] }}</small></button>
                        @foreach (\App\Support\Ui::STYLES as $k => $st)
                            <button type="button" data-v="{{ $k }}" class="st-style {{ $prefs['style'] === $k ? 'on' : '' }}"><span class="st-sw">@foreach ($st['swatch'] as $c)<i style="background:{{ $c }}"></i>@endforeach</span><b>{{ $st['label'] }}</b><small>{{ $st['desc'] }}</small></button>
                        @endforeach
                    </div></div>
                <div class="opt-row"><div><b>Animations</b><p>Full: pages glide in and controls spring. Calm: gentle fades only. Off: no movement at all.</p></div>
                    <div class="seg" data-pref="motion" data-reload="1">@foreach (['full' => 'Full', 'calm' => 'Calm', 'off' => 'Off'] as $k => $v)<button type="button" data-v="{{ $k }}" class="{{ $prefs['motion'] === $k ? 'on' : '' }}">{{ $v }}</button>@endforeach</div></div>
                @if (auth()->user()->is_director)
                <div class="opt-row st-company"><div><b>Company default</b><p>For everyone who chooses "Company default", and for the sign-in screen.</p></div>
                    <div class="row wrap" style="gap:8px">
                        <select id="ui-default" aria-label="Default interface"><option value="studio" @selected(\App\Support\Ui::companyUi() === 'studio')>Studio</option><option value="classic" @selected(\App\Support\Ui::companyUi() === 'classic')>Classic</option></select>
                        <select id="ui-style-default" aria-label="Default style">@foreach (\App\Support\Ui::STYLES as $k => $st)<option value="{{ $k }}" @selected(\App\Support\Ui::companyStyle() === $k)>{{ $st['label'] }}</option>@endforeach</select>
                        <button type="button" class="btn sm" id="ui-default-save" data-url="{{ route('settings.ui') }}">Save for the company</button>
                    </div></div>
                @endif
                <div class="opt-row classic-only"><div><b>View</b><p>Light, dark, or follow this computer.</p></div><div class="seg" data-pref="theme">@foreach (['light' => 'Light', 'dark' => 'Dark', 'system' => 'Auto'] as $k => $v)<button type="button" data-v="{{ $k }}" class="{{ $prefs['theme'] === $k ? 'on' : '' }}">{{ $v }}</button>@endforeach</div></div>
                <div class="opt-row classic-only"><div><b>Accent colour</b><p>Used for buttons, highlights and the office glass.</p></div><div class="accents" data-pref="accent">@foreach (['blue' => '#54c8ff', 'violet' => '#b49cff', 'emerald' => '#4fe0a6', 'amber' => '#ffb95e', 'rose' => '#ff8fa3'] as $k => $c)<button type="button" data-v="{{ $k }}" style="--c:{{ $c }}" class="{{ $prefs['accent'] === $k ? 'on' : '' }}" title="{{ ucfirst($k) }}" aria-label="{{ ucfirst($k) }}"></button>@endforeach</div></div>
                <div class="opt-row"><div><b>Background</b><p>The backdrop behind the glass — pick what looks best to you.</p></div><div class="bg-swatches" id="bg-swatches">
                    <button type="button" class="bg-sw" data-bg="aurora" title="Aurora" aria-label="Aurora background"></button>
                    <button type="button" class="bg-sw" data-bg="warm" title="Warm" aria-label="Warm background"></button>
                    <button type="button" class="bg-sw" data-bg="ocean" title="Ocean" aria-label="Ocean background"></button>
                    <button type="button" class="bg-sw" data-bg="mint" title="Mint" aria-label="Mint background"></button>
                    <button type="button" class="bg-sw" data-bg="sunset" title="Sunset" aria-label="Sunset background"></button>
                    <button type="button" class="bg-sw" data-bg="plain" title="Plain" aria-label="Plain background"></button>
                </div></div>
                <script>(function(){var h=document.documentElement,w=document.getElementById('bg-swatches');if(!w)return;function mark(){w.querySelectorAll('.bg-sw').forEach(function(b){b.classList.toggle('on',b.dataset.bg===(h.dataset.bg||'aurora'));});}mark();w.querySelectorAll('.bg-sw').forEach(function(b){b.addEventListener('click',function(){h.dataset.bg=b.dataset.bg;try{localStorage.setItem('pilot-bg',b.dataset.bg);}catch(e){}mark();});});})();</script>
                <div class="opt-row"><div><b>Screen size</b><p>Makes text and controls smaller or bigger everywhere.</p></div><div class="seg" data-pref="scale">@foreach ([80, 90, 100, 110, 125] as $n)<button type="button" data-v="{{ $n }}" class="{{ (int) $prefs['scale'] === $n ? 'on' : '' }}">{{ $n }}%</button>@endforeach</div></div>
                <div class="opt-row"><div><b>Spacing</b><p>Compact fits more on the screen.</p></div><div class="seg" data-pref="density">@foreach (['comfortable' => 'Comfortable', 'compact' => 'Compact'] as $k => $v)<button type="button" data-v="{{ $k }}" class="{{ $prefs['density'] === $k ? 'on' : '' }}">{{ $v }}</button>@endforeach</div></div>
            </div>
            <div class="card">
                <div class="card-h"><span class="ico"><x-icon name="cube" /></span><h2>3D office</h2></div>
                <div class="opt-row"><div><b>Speech bubbles</b><p>Show what each working employee is doing above their head.</p></div><label class="switch"><input type="checkbox" data-pref-bool="office_bubbles" @checked($prefs['office_bubbles'])><i></i><span class="sr">Speech bubbles</span></label></div>
                <div class="opt-row"><div><b>Name tags</b><p>Show every employee's name in the office.</p></div><label class="switch"><input type="checkbox" data-pref-bool="office_names" @checked($prefs['office_names'])><i></i><span class="sr">Name tags</span></label></div>
                <div class="opt-row"><div><b>Movement</b><p>Employees walk to the pantry, play area and meeting room. Turn off for a still office.</p></div><label class="switch"><input type="checkbox" data-pref-bool="office_motion" @checked($prefs['office_motion'])><i></i><span class="sr">Movement</span></label></div>
            </div>
        </section>

        <section class="set-panel" data-panel="workspace">
            <div class="card">
                <div class="card-h"><span class="ico"><x-icon name="tasks" /></span><h2>Workspace</h2></div>
                <div class="opt-row"><div><b>Screen tabs</b><p>Keep the screens you open as tabs under the top bar, with Split view to put two screens side by side.</p></div><label class="switch"><input type="checkbox" data-pref-bool="tab_bar" data-reload="1" @checked($prefs['tab_bar'])><i></i><span class="sr">Screen tabs</span></label></div>
                <div class="opt-row classic-only"><div><b>Side menu</b><p>Full menu with names, or a slim icon rail. Shortcut: press [</p></div><div class="seg" data-pref="side">@foreach (['full' => 'Full', 'mini' => 'Icons only'] as $k => $v)<button type="button" data-v="{{ $k }}" class="{{ $prefs['side'] === $k ? 'on' : '' }}">{{ $v }}</button>@endforeach</div></div>
                <div class="opt-row"><div><b>Full screen</b><p>Hide the browser bars. Shortcut: press F. The office has its own full-screen button too.</p></div><button type="button" class="btn sm" onclick="pilot.fullscreen()">Enter full screen</button></div>
                <div class="opt-row"><div><b>Reset this browser's layout</b><p>Closes all tabs and the split view on this browser.</p></div><button type="button" class="btn sm" id="reset-layout">Reset</button></div>
            </div>
        </section>

        <section class="set-panel" data-panel="account">
    <div class="card">
        <div class="card-h"><span class="ico"><x-icon name="user" /></span><h2>Your account</h2></div>
        <div class="fields">
            <div><label class="f">Login email</label><input type="email" name="owner_email" value="{{ auth()->user()->email }}"></div>
            <div><label class="f">New password</label><input type="password" name="new_password" autocomplete="new-password" placeholder="Leave empty to keep the current one"><div class="hint">At least 8 characters. Change the starter password before going live.</div></div>
        </div>
    </div>
@php($meU = auth()->user())
@php($myKeys = \App\Models\Passkey::where('user_id', $meU->id)->latest('id')->get())
    <div class="card" id="quick-signin" data-pin="{{ route('security.pin') }}" data-pin-remove="{{ route('security.pin.remove') }}" data-opts="{{ route('security.passkey.options') }}" data-add="{{ route('security.passkey') }}" data-remove="{{ url('security/passkey/__ID__/remove') }}"
         data-secure="{{ \App\Support\WebAuthn::available() ? 1 : 0 }}" data-alt="{{ \App\Support\WebAuthn::altUrl() }}">
        <div class="card-h"><span class="ico"><x-icon name="lock" /></span><h2>Quick sign-in</h2></div>
        <div class="qs-row">
            <div><b>Passcode</b><p class="small muted" style="margin:2px 0 0" id="qs-pin-state">{{ $meU->pin_hash ? 'On: '.$meU->pin_length.' digits. Sign in on the lock screen with the keypad.' : 'Off. Set 4 to 8 digits to sign in with a keypad instead of your password.' }}</p></div>
            <div class="row" style="gap:8px"><button type="button" class="btn sm" id="qs-pin-open">{{ $meU->pin_hash ? 'Change' : 'Set passcode' }}</button>@if ($meU->pin_hash)<button type="button" class="btn sm danger" id="qs-pin-off">Turn off</button>@endif</div>
        </div>
        <div class="qs-pinform" id="qs-pinform" hidden>
            <div class="fields">
                <div><label class="f" for="qs-pass">Your password</label><input type="password" id="qs-pass" autocomplete="current-password"></div>
                <div></div>
                <div><label class="f" for="qs-pin1">New passcode</label><input type="password" id="qs-pin1" inputmode="numeric" maxlength="8" autocomplete="new-password" placeholder="4 to 8 digits"></div>
                <div><label class="f" for="qs-pin2">Passcode again</label><input type="password" id="qs-pin2" inputmode="numeric" maxlength="8" autocomplete="new-password"></div>
            </div>
            <div class="row" style="justify-content:flex-end;gap:8px;margin-top:10px"><button type="button" class="btn sm" id="qs-pin-cancel">Cancel</button><button type="button" class="btn sm primary" id="qs-pin-save">Save passcode</button></div>
        </div>
        <div class="qs-row">
            <div><b>Fingerprint and face</b><p class="small muted" style="margin:2px 0 0">Use Touch ID, Face ID, Windows Hello or your phone's fingerprint to sign in. Add each computer or phone you use.@if (! \App\Support\WebAuthn::available()) <br><span style="color:var(--amber)">This address can't use it (browsers need https or localhost).@if (\App\Support\WebAuthn::altUrl()) <a href="{{ preg_replace('#/login$#', '/settings#account', \App\Support\WebAuthn::altUrl()) }}" style="color:var(--mint)">Open Pilot at localhost</a> and add it there.@endif</span>@endif</p></div>
            <button type="button" class="btn sm primary" id="qs-key-add" @disabled(! \App\Support\WebAuthn::available())><x-icon name="plus" /> Add this device</button>
        </div>
        <div class="qs-keys" id="qs-keys">
            @foreach ($myKeys as $k)<div class="qs-key" data-id="{{ $k->id }}"><span class="qs-fp"></span><div><b>{{ $k->name }}</b><small>Added {{ $k->created_at?->format('d M Y') }}{{ $k->last_used_at ? ' · used '.$k->last_used_at->diffForHumans() : '' }}</small></div><button type="button" class="btn sm" data-key-remove>Remove</button></div>@endforeach
        </div>
    </div>
        </section>

        <div class="row" id="save-row" style="position:sticky;bottom:14px;justify-content:flex-end;margin-top:16px"><button class="btn primary" style="padding:12px 26px">Save settings</button></div>
    </div>
</form>
<form method="post" action="{{ route('datacenter.code') }}" id="dc-code-form">@csrf</form>
@endsection

@push('scripts')
<script src="{{ asset('assets/security.js') }}?v=1" defer></script>
@endpush
@push('head')
<style>
.qs-row { display: flex; align-items: center; justify-content: space-between; gap: 14px; padding: 12px 0; border-top: 1px solid var(--line); }
.qs-row:first-of-type { border-top: 0; }
.qs-pinform { padding: 4px 0 12px; }
.qs-keys { display: flex; flex-direction: column; gap: 6px; }
.qs-key { display: flex; align-items: center; gap: 10px; padding: 8px 10px; border: 1px solid var(--line); border-radius: 10px; }
.qs-key > div { flex: 1; } .qs-key b { display: block; font-size: 13px; } .qs-key small { font-size: 12px; color: var(--muted); }
.qs-fp { width: 28px; height: 28px; border-radius: 8px; background: color-mix(in srgb, var(--ok) 14%, transparent) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64' fill='none' stroke='%2322c55e' stroke-width='4' stroke-linecap='round'%3E%3Cpath d='M18 26a14 14 0 0 1 28 0v4M24 44c2-4 3-9 3-14a5 5 0 0 1 10 0c0 6-1 12-4 17M32 30c0 8-2 15-6 21'/%3E%3C/svg%3E") center/18px no-repeat; }
.st-styles { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 10px; width: min(640px, 100%); }
.st-style { display: flex; flex-direction: column; align-items: flex-start; gap: 4px; padding: 10px; border-radius: 12px; border: 1px solid var(--line); background: var(--panel); color: var(--ink); text-align: left; cursor: pointer; font: inherit; }
.st-style:hover { border-color: var(--line-2); }
.st-style.on { border-color: var(--mint); box-shadow: 0 0 0 2px rgb(var(--acc) / .25); }
.st-style b { font-size: 13px; font-weight: 600; } .st-style small { font-size: 11.5px; color: var(--muted); line-height: 1.35; }
.st-sw { display: flex; width: 100%; height: 30px; border-radius: 8px; overflow: hidden; border: 1px solid var(--line); margin-bottom: 4px; }
.st-sw i { flex: 1; } .st-sw i:nth-child(3) { flex: .6; }
.st-styles-row { align-items: flex-start; }
html[data-ui="classic"] .st-styles-row, html[data-ui="classic"] [data-pref="motion"] { opacity: .75; }

/* WhatsApp Autopilot card */
.ap-power { display: flex; align-items: center; gap: 14px; width: 100%; margin: 14px 0 0; padding: 14px 16px; border-radius: 14px; cursor: pointer; text-align: left; border: 1.5px solid var(--line); background: var(--panel); color: var(--ink); transition: border-color .2s, background .2s, box-shadow .2s; }
.ap-power:hover { border-color: var(--muted); }
.ap-power.on { border-color: color-mix(in srgb, var(--ok) 60%, transparent); background: color-mix(in srgb, var(--ok) 8%, var(--panel)); }
.ap-power-dot { flex: none; width: 14px; height: 14px; border-radius: 50%; background: var(--muted); box-shadow: 0 0 0 4px color-mix(in srgb, var(--muted) 18%, transparent); }
.ap-power.on .ap-power-dot { background: var(--ok); box-shadow: 0 0 0 4px color-mix(in srgb, var(--ok) 22%, transparent); animation: ap-pulse 2s ease-out infinite; }
@keyframes ap-pulse { 0% { box-shadow: 0 0 0 0 color-mix(in srgb, var(--ok) 55%, transparent); } 100% { box-shadow: 0 0 0 10px transparent; } }
.ap-power-txt { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 1px; }
.ap-power-txt b { font-size: 15px; } .ap-power-txt small { font-size: 12px; color: var(--muted); }
.ap-power-act { flex: none; padding: 8px 18px; border-radius: 999px; font-size: 13px; font-weight: 600; background: var(--ink); color: var(--bg); }
.ap-power.on .ap-power-act { background: color-mix(in srgb, var(--rose) 14%, transparent); color: var(--rose); }
@media (prefers-reduced-motion: reduce) { .ap-power.on .ap-power-dot { animation: none; } }

.ap-grid { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 10px; margin: 14px 0 4px; }
@media (max-width: 760px) { .ap-grid { grid-template-columns: repeat(2, 1fr); } }
.ap-stat { display: flex; flex-direction: column; gap: 1px; padding: 11px 13px; border: 1px solid var(--line); border-radius: 12px; background: var(--panel); color: var(--ink); text-decoration: none; }
.ap-stat span { font-size: 11px; color: var(--muted); text-transform: uppercase; letter-spacing: .04em; }
.ap-stat b { font-size: 18px; font-weight: 700; letter-spacing: -.01em; }
.ap-stat small { font-size: 11.5px; color: var(--muted); }
.ap-stat.ok b { color: var(--ok); } .ap-stat.bad b { color: var(--rose); } .ap-stat.warn { border-color: color-mix(in srgb, var(--amber) 55%, transparent); }
.ap-stat.warn b { color: var(--amber); } .ap-stat.off b { color: var(--muted); }
a.ap-stat:hover { border-color: var(--mint); }
.ap-two { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; margin-top: 16px; }
@media (max-width: 760px) { .ap-two { grid-template-columns: 1fr; } }
.ap-col h3 { margin: 0 0 8px; font-size: 13px; }
.ap-list { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 7px; }
.ap-list li { position: relative; padding-left: 22px; font-size: 13px; line-height: 1.4; }
.ap-list li::before { position: absolute; left: 0; top: 0; font-weight: 700; }
.ap-list.yes li::before { content: "\2713"; color: var(--ok); }
.ap-list.ask li::before { content: "\2192"; color: var(--amber); }
.ap-list.ask li b { color: var(--ink); }
</style>
@endpush

@push('scripts')
<script>
(function () {
  const form = document.getElementById('settings-form');
  const buttons = [...form.querySelectorAll('[data-set]')], panels = [...form.querySelectorAll('[data-panel]')];
  const alias = { ai: 'ai', whatsapp: 'whatsapp', account: 'account' };
  const noSave = ['appearance', 'workspace'];
  const show = (key) => {
    if (!panels.some((p) => p.dataset.panel === key)) key = panels[0].dataset.panel;
    buttons.forEach((b) => b.classList.toggle('on', b.dataset.set === key));
    panels.forEach((p) => p.classList.toggle('on', p.dataset.panel === key));
    document.getElementById('save-row').hidden = noSave.includes(key);
    history.replaceState(null, '', '#' + key);
  };
  buttons.forEach((b) => b.addEventListener('click', () => show(b.dataset.set)));
  show(alias[location.hash.slice(1)] || location.hash.slice(1));
  // A field that fails validation may sit in a hidden section: open that section first.
  form.addEventListener('invalid', (e) => { const p = e.target.closest('[data-panel]'); if (p) show(p.dataset.panel); }, true);

  const setters = { theme: (v) => pilot.setTheme(v), accent: (v) => pilot.setAccent(v), scale: (v) => pilot.setScale(v), density: (v) => pilot.setDensity(v), side: (v) => pilot.setSide(v === 'mini') };
  form.querySelectorAll('[data-pref]').forEach((group) => group.addEventListener('click', (e) => {
    const b = e.target.closest('button[data-v]'); if (!b) return;
    group.querySelectorAll('button').forEach((x) => x.classList.toggle('on', x === b));
    if (setters[group.dataset.pref]) setters[group.dataset.pref](b.dataset.v);
    else pilot.post(document.body.dataset.prefsUrl, { [group.dataset.pref]: b.dataset.v }).then(() => { if (group.dataset.reload) location.reload(); });
  }));
  document.getElementById('ui-default-save')?.addEventListener('click', async (e) => {
    const res = await pilot.post(e.currentTarget.dataset.url, { ui: document.getElementById('ui-default').value, style: document.getElementById('ui-style-default').value });
    pilot.toast(res.ok ? 'Saved. The sign-in screen and everyone on "Company default" use it now.' : 'Could not save.', !res.ok);
    if (res.ok) setTimeout(() => location.reload(), 900);
  });
  form.querySelectorAll('[data-pref-bool]').forEach((c) => c.addEventListener('change', () => {
    pilot.pref({ [c.dataset.prefBool]: c.checked });
    if (c.dataset.reload) setTimeout(() => location.reload(), 350);
  }));
  document.getElementById('reset-layout').addEventListener('click', () => {
    try { localStorage.removeItem('pilot-tabs'); localStorage.removeItem('pilot-split'); } catch (e) { /* nothing stored */ }
    location.reload();
  });
})();
</script>
@endpush

@push('scripts')
<script>
(function(){
  const btn=document.getElementById('ap-power'); if(!btn) return;
  btn.addEventListener('click', async ()=>{
    const on = btn.getAttribute('aria-pressed')!=='true';
    btn.disabled=true;
    try{
      const r=await pilot.post(btn.dataset.url,{on});
      const d=await r.json().catch(()=>({})); if(!r.ok) throw new Error(d.message||'Could not switch Autopilot.');
      const now=!!d.on;
      btn.setAttribute('aria-pressed',String(now)); btn.classList.toggle('on',now);
      btn.querySelector('b').textContent=btn.querySelector('b').dataset[now?'on':'off'];
      btn.querySelector('small').textContent=btn.querySelector('small').dataset[now?'on':'off'];
      btn.querySelector('.ap-power-act').textContent=btn.querySelector('.ap-power-act').dataset[now?'on':'off'];
      // keep the top-bar / sidebar switches in step
      const top=document.querySelector('#ai-sw [role=switch]'); if(top){ top.setAttribute('aria-checked',String(now)); top.closest('.ai-sw')?.classList.toggle('on',now); }
      const rail=document.getElementById('rail-ai'); if(rail){ rail.setAttribute('aria-checked',String(now)); rail.classList.toggle('is-on',now); }
      pilot.toast(now?'Autopilot on. The AI answers your WhatsApp again.':'Autopilot paused. You handle chats until you turn it back on.');
    }catch(e){ pilot.toast(e.message,true); }
    btn.disabled=false;
  });
})();
</script>
@endpush
