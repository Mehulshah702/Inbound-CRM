<!DOCTYPE html>
@php
    $me = auth()->user();
    $prefs = $me->prefs();
    // A screen opened inside the split view is shown bare: no menu, no top bar.
    $embed = request()->header('Sec-Fetch-Dest') === 'iframe' || request()->boolean('embed');
    // Sales first: the screens used all day are always in view; everything else sits in one "All tools" menu.
    $nav = [
        'main' => [['myday', 'My day', 'sun'], ['office', 'Office', 'cube'], ['inbox', 'Chats', 'inbox', 'unread'], ['questions', 'AI asks you', 'ask', 'questions'], ['leads', 'Sales pipeline', 'pipeline'], ['leadfinder', 'Find leads', 'search'], ['leadmap', 'Lead map', 'pin'], ['leadbank', 'Lead Bank', 'folder'], ['orders', 'Orders', 'orders'], ['accounts', 'Accounts', 'rupee'], ['approvals', 'Approvals', 'approve', 'approvals']],
        'Marketing' => [['broadcasts', 'Broadcasts', 'broadcast'], ['followups', 'Follow-ups', 'followup'], ['sellbird', 'Sellbird email outreach', 'send'], ['ads', 'Ads', 'ads'], ['content', 'Content studio', 'content']],
        'Work' => [['salesdash', 'Sales dashboard', 'chart'], ['overview', 'Overview', 'office'], ['tasks', 'Tasks', 'tasks'], ['tickets', 'Support', 'support'], ['dataroom', 'Data room', 'knowledge'], ['reports', 'Reports', 'report']],
        'Setup' => [['team', 'Team', 'leads'], ['catalog', 'Catalogue', 'catalog'], ['knowledge', 'Knowledge', 'knowledge'], ['channels', 'WhatsApp', 'whatsapp'], ['settings', 'Settings', 'settings']],
    ];
    // Show only what this person's role may open (Settings stays: appearance and password are personal).
    foreach ($nav as $group => $items) {
        $nav[$group] = array_values(array_filter($items, fn ($i) => $i[0] === 'settings' || $me->allows(\App\Http\Middleware\PilotAccess::area($i[0]) ?? 'office')));
    }
    $nav = array_filter($nav);
    $navMain = $nav['main'] ?? [];
    $navMore = array_diff_key($nav, ['main' => 1]);
    $isOn = fn ($r) => request()->routeIs($r) || request()->routeIs($r.'.*');
    $moreOpen = collect($navMore)->flatten(1)->contains(fn ($i) => $isOn($i[0]));
    $brainMode = \App\Pilot\Ai\LlmClient::provider();
    $brainLabel = ['local' => 'Rule-based mode', 'anthropic' => 'Claude', 'openai' => 'OpenAI', 'gemini' => 'Gemini'][$brainMode];
    $aiError = \App\Pilot\Ai\LlmClient::lastError();
    $counts = ['unread' => (int) \App\Models\Conversation::sum('unread_count'), 'approvals' => \App\Models\Approval::where('status', 'pending')->count(), 'questions' => rescue(fn () => \App\Models\Question::where('status', 'open')->count(), 0, false)];
    $pageTitle = trim($__env->yieldContent('title', 'Office'));
    $ui = \App\Support\Ui::current();
    $studio = $ui['ui'] === 'studio';
    // Breadcrumb: the menu group this screen belongs to.
    $crumbGroup = 'Pilot';
    foreach ($nav as $g => $items) { foreach ($items as $i) { if ($isOn($i[0])) { $crumbGroup = $g === 'main' ? 'Every day' : $g; } } }
    if (request()->routeIs('settings*')) { $crumbGroup = 'Setup'; }
@endphp
@if ($studio)
<html lang="en" data-ui="studio" data-navstyle="{{ ($prefs['menu'] ?? 'rail') === 'panel' ? 'panel' : 'rail' }}" data-style="{{ $ui['style'] }}" data-motion="{{ $ui['motion'] }}" data-theme="{{ $ui['theme'] }}" data-theme-pref="{{ $ui['theme'] }}" data-density="{{ $prefs['density'] }}" @if ($prefs['side'] === 'mini') data-side="mini" @endif style="--z: {{ $prefs['scale'] / 100 }}">
@else
<html lang="en" data-ui="classic" data-theme="{{ $prefs['theme'] === 'light' ? 'light' : 'dark' }}" data-theme-pref="{{ $prefs['theme'] }}" data-accent="{{ $prefs['accent'] }}" data-density="{{ $prefs['density'] }}"
      @if ($prefs['side'] === 'mini') data-side="mini" @endif style="--z: {{ $prefs['scale'] / 100 }}">
@endif
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="pilot-ping" content="{{ route('session.ping') }}">
    @auth<meta name="pilot-transcribe" content="{{ route('office.transcribe') }}">@endauth
    <script src="{{ asset('assets/session.js') }}?v=1"></script>
    <title>{{ $pageTitle }} · Pilot Business Suite</title>
    <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='8' fill='%230a84ff'/%3E%3Cpath d='M7 15.500L25 7l-6.500 18-3.500-7.500L7 15.500z' fill='%23ffffff'/%3E%3C/svg%3E">
    <script>(function(){var h=document.documentElement;if(h.dataset.themePref==='system'){h.dataset.theme=window.matchMedia&&matchMedia('(prefers-color-scheme: light)').matches?'light':'dark'}if(/PilotMac\//.test(navigator.userAgent))h.classList.add('mac-app');try{if(h.dataset.style)localStorage.setItem('pilot-style',h.dataset.style)}catch(e){}try{h.dataset.bg=localStorage.getItem('pilot-bg')||'aurora';}catch(e){h.dataset.bg='aurora';}})();</script>
    <link rel="stylesheet" href="{{ asset('assets/pilot.css') }}?v=27">
    @stack('head')
    <link rel="stylesheet" href="{{ asset('assets/design.css') }}?v=7">
    <link rel="stylesheet" href="{{ asset('assets/fx.css') }}?v=1">
    @if ($studio)<link rel="stylesheet" href="{{ asset('assets/studio.css') }}?v=17">@endif
</head>
<body class="{{ $embed ? 'embed' : '' }} {{ $prefs['tab_bar'] ? 'with-tabs' : '' }}" data-command="{{ route('command') }}" data-work-start="{{ \App\Pilot\Settings::get('work_start', '09:00') }}" data-pulse="{{ route('pulse') }}" data-prefs-url="{{ route('prefs') }}" data-page="{{ Route::currentRouteName() }}" data-title="{{ $pageTitle }}"
      data-prefs='{{ json_encode($prefs) }}'>
<div class="shell">
    @if (! $embed && $studio && ($prefs['menu'] ?? 'rail') !== 'panel')
        @include('layouts._rail')
    @endif
    @unless ($embed || ($studio && ($prefs['menu'] ?? 'rail') !== 'panel'))
    <aside class="side" id="side">
        <div class="brand">
            <button type="button" class="brand-mark" id="brand-toggle" title="Minimise or expand the menu  ( [ )" aria-label="Minimise or expand the menu" aria-controls="side"><x-icon name="pilot" /></button>
            <a class="brand-text" href="{{ $me->allows('office') ? route('office') : route('settings') }}"><b>Pilot</b><span>{{ \Illuminate\Support\Str::limit(\App\Pilot\Settings::get('business_name'), 22) }}</span></a>
        </div>
        <nav class="nav" aria-label="Main menu">
            @php $link = function ($item) use ($isOn, $counts) { return view('layouts._navlink', ['item' => $item, 'on' => $isOn($item[0]), 'counts' => $counts])->render(); }; @endphp
            @if ($studio)<div class="st-section st-only">Every day</div>@endif
            @foreach ($navMain as $item){!! $link($item) !!}@endforeach
            @if ($studio)
                {{-- Studio: every group is its own section that remembers whether it is open --}}
                @foreach ($navMore as $group => $items)
                    @php $groupOn = collect($items)->contains(fn ($i) => $isOn($i[0])); @endphp
                    <details class="nav-more st-group" data-group="{{ $group }}" @if ($groupOn) open data-auto @endif>
                        <summary data-nav="{{ $group }}" title="{{ $group }}"><span class="lbl">{{ $group }}</span><span class="nav-chev"><x-icon name="down" /></span></summary>
                        <div class="nav-more-body">@foreach ($items as $item){!! $link($item) !!}@endforeach</div>
                    </details>
                @endforeach
            @elseif ($navMore)
                <details class="nav-more" id="nav-more" @if ($moreOpen) open data-auto @endif>
                    <summary title="All tools" data-nav="All tools"><x-icon name="apps" /> <span class="lbl">All tools</span><span class="nav-chev"><x-icon name="chevron" /></span></summary>
                    <div class="nav-more-body">
                        @foreach ($navMore as $group => $items)
                            <div class="nav-label">{{ $group }}</div>
                            @foreach ($items as $item){!! $link($item) !!}@endforeach
                        @endforeach
                    </div>
                </details>
            @endif
        </nav>
        @if ($studio)
            @php $aiOnSide = \App\Pilot\Settings::get('ai_replies', '1') === '1'; $aiWho = \App\Models\Agent::where('type', 'ai')->where('enabled', true)->orderBy('id')->limit(2)->pluck('name')->implode(' and '); @endphp
            <div class="st-ai st-only {{ $aiOnSide ? '' : 'off' }}" id="st-ai" data-on="{{ $aiWho ? $aiWho.' answer chats and follow up by themselves.' : 'The AI team answers chats and follows up.' }}">
                <div class="st-ai-row"><x-icon name="bolt" /><span class="st-ai-t">AI replies {{ $aiOnSide ? 'on' : 'off' }}</span><button type="button" class="st-switch" role="switch" aria-checked="{{ $aiOnSide ? 'true' : 'false' }}" aria-label="AI replies"></button></div>
                <p class="st-ai-d">{{ $aiOnSide ? ($aiWho ? $aiWho.' answer chats and follow up by themselves.' : 'The AI team answers chats and follows up.') : 'Nobody is answering automatically. Chats wait for you.' }}</p>
            </div>
        @endif
        <a class="me" href="{{ route('settings') }}#account" title="{{ $me->name }} · {{ $me->is_director ? 'Director' : ($me->role?->name ?? 'Team member') }}">
            <span class="orb sm" style="--c:{{ $me->agent?->color ?? '#FFD27A' }}">{{ mb_strtoupper(mb_substr($me->name, 0, 1)) }}</span>
            <span class="lbl"><b class="truncate">{{ $me->name }}</b><small>{{ $me->is_director ? 'Director' : ($me->role?->name ?? 'Team member') }}</small></span>
        </a>
    </aside>
    {{-- The dock handle: slide the menu down to an icon rail and back. Shortcut: [ --}}
    <button type="button" class="side-handle" id="side-collapse" title="Minimise or expand the menu  ( [ )" aria-label="Minimise or expand the menu" aria-controls="side"><span></span><span></span><span></span></button>
    @endunless

    <main class="main">
        @unless ($embed)
@php ob_start(); @endphp
            @if ($me->allows('tasks'))
            <form class="cmd" id="cmd" role="search" aria-label="Tell your team">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l1.800 4.700L18.500 9.500 13.800 11.300 12 16l-1.800-4.700L5.500 9.500l4.700-1.800z"/></svg>
                <input type="text" name="text" maxlength="1000" placeholder="Tell your team… e.g. add Ramesh 98765 43210 and send him our intro" aria-label="Instruction for your team">
                <button type="button" class="mic" data-dictate="#cmd input[name=text]" data-dictate-send aria-label="Say it instead of typing" title="Say it"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5.5 11a6.500 6.500 0 0013 0M12 17.500V21"/></svg></button>
                <button aria-label="Give the instruction"><svg viewBox="0 0 24 24"><path d="M4 12l16-8-6 16-2.500-6.500z"/></svg></button>
            </form>
            @endif
@php $cmdHtml = ob_get_clean(); @endphp
@php ob_start(); @endphp
            @if (! request()->routeIs('live'))<a class="pill fx-livebtn" href="{{ route('live') }}" target="_blank" rel="noopener" title="Live work: what the office is doing now (opens in a new tab)" aria-label="Live work, opens in a new tab"><span class="fx-live"></span><span>Live</span></a>@endif
            @if ($me?->allows('office') && ! request()->routeIs('office'))<a class="pill office-pill" href="{{ route('office', ['embed' => 1]) }}" title="Open the 3D office (Shift + O)" aria-label="Open the 3D office"><x-icon name="cube" /><span>3D office</span></a>@endif
            <span class="pill live-dot" title="Office live: the team works while Pilot is running"><span class="dot" id="live-dot"></span><span id="live-text" class="sr-only">Office live</span></span>
            {{-- Health strip: is Pilot actually working right now? WhatsApp, AI and the office engine at a glance. Fed by the existing pulse poll. --}}
            <div class="rep-wrap health-wrap">
                <button type="button" class="pill health-pill" id="health-pill" data-state="ok" aria-haspopup="dialog" aria-expanded="false" title="Is Pilot working? WhatsApp, AI and the office engine">
                    <span class="hdot" id="health-dot"></span><span class="pill-x" id="health-label">Checking…</span>
                </button>
                <div class="rep-pop card health-pop" id="health-pop" hidden role="dialog" aria-label="Is Pilot working?">
                    <h3>Is Pilot working?</h3>
                    <ul class="health-list">
                        <li data-h="whatsapp"><span class="hdot"></span><b>WhatsApp</b><span class="hmsg muted small"></span></li>
                        <li data-h="ai"><span class="hdot"></span><b>AI replies</b><span class="hmsg muted small"></span></li>
                        <li data-h="engine"><span class="hdot"></span><b>Office engine</b><span class="hmsg muted small"></span></li>
                    </ul>
                    <p class="muted small health-foot">Updates on its own every few seconds. Red means something needs you.</p>
                </div>
            </div>
            <style>
            .health-pill{display:inline-flex;align-items:center;gap:7px;cursor:pointer}
            .health-pill[data-state="down"]{border-color:color-mix(in srgb,var(--rose) 55%,transparent)}
            .health-pill[data-state="warn"]{border-color:color-mix(in srgb,var(--amber) 50%,transparent)}
            .hdot{width:9px;height:9px;border-radius:50%;background:var(--muted);flex:none;box-shadow:0 0 0 3px transparent;transition:background .3s,box-shadow .3s}
            .hdot.ok{background:var(--ok);box-shadow:0 0 0 3px color-mix(in srgb,var(--ok) 22%,transparent)}
            .hdot.warn{background:var(--amber);box-shadow:0 0 0 3px color-mix(in srgb,var(--amber) 22%,transparent)}
            .hdot.down{background:var(--rose);box-shadow:0 0 0 3px color-mix(in srgb,var(--rose) 26%,transparent);animation:hpulse 1.6s ease-out infinite}
            @keyframes hpulse{0%{box-shadow:0 0 0 0 color-mix(in srgb,var(--rose) 55%,transparent)}100%{box-shadow:0 0 0 8px transparent}}
            .health-pop{min-width:270px}
            .health-list{list-style:none;margin:8px 0 0;padding:0;display:flex;flex-direction:column;gap:11px}
            .health-list li{display:grid;grid-template-columns:auto auto 1fr;align-items:center;gap:8px}
            .health-list li b{font-size:13px}
            .health-list .hmsg{grid-column:1 / -1;text-align:left;margin-left:17px;margin-top:-6px}
            .health-foot{margin-top:12px}
            @media (prefers-reduced-motion: reduce){.hdot.down{animation:none}}
            </style>
            <script>
            (function(){
              var pill=document.getElementById('health-pill'); if(!pill) return;
              var dot=document.getElementById('health-dot'), label=document.getElementById('health-label'), pop=document.getElementById('health-pop');
              var words={ok:'All systems go',warn:'Needs a look',down:'Action needed',off:'Partly paused'};
              function setDot(el,state){ if(el) el.className='hdot '+(state||'off'); }
              function apply(h){
                if(!h) return;
                setDot(dot,h.overall); label.textContent=words[h.overall]||'—'; pill.dataset.state=h.overall||'ok';
                ['whatsapp','ai','engine'].forEach(function(key){
                  var li=pop.querySelector('[data-h="'+key+'"]'); if(!li||!h[key]) return;
                  setDot(li.querySelector('.hdot'),h[key].state);
                  var m=li.querySelector('.hmsg'); if(m) m.textContent=h[key].label||'';
                });
              }
              document.addEventListener('pilot:pulse',function(e){ apply(e.detail&&e.detail.health); });
              pill.addEventListener('click',function(){ var open=pop.hidden; pop.hidden=!open; pill.setAttribute('aria-expanded',String(open)); });
              document.addEventListener('click',function(e){ if(!pop.hidden && !pop.contains(e.target) && !pill.contains(e.target)){ pop.hidden=true; pill.setAttribute('aria-expanded','false'); } });
            })();
            </script>
            @php $presence = \App\Pilot\Presence::state($me?->agent); @endphp
            @if ($me?->agent)
            <div class="rep-wrap pres-wrap">
                <button type="button" class="pill pres-btn {{ $presence['away'] ? 'away' : '' }}" id="pres-btn" data-url="{{ route('presence') }}" aria-haspopup="dialog" aria-expanded="false" title="Tell the assistant when you leave or come back">
                    <span class="dot"></span><span id="pres-text">{!! $presence['away'] ? 'Away<span class="pill-x"> · back '.e($presence['back']).'</span>' : 'In office' !!}</span>
                </button>
                <div class="rep-pop card pres-pop" id="pres-pop" hidden role="dialog" aria-label="In office or away">
                    <div id="pres-out" @if ($presence['away']) hidden @endif>
                        <h3>Leaving the office?</h3>
                        <p class="muted small">The AI looks after your chats, tells customers when you are back and takes messages for you.</p>
                        <div class="pres-quick">
                            <button type="button" class="chip" data-note="Out for lunch" data-in="60">Lunch · 1 h</button>
                            <button type="button" class="chip" data-note="In a meeting" data-in="120">Meeting · 2 h</button>
                            <button type="button" class="chip" data-note="Gone for the day" data-day="1">Off for the day</button>
                        </div>
                        <div class="pres-row">
                            <label>Back at <input type="time" id="pres-time"></label>
                            <select id="pres-day" aria-label="Day"><option value="today">today</option><option value="tomorrow">tomorrow</option></select>
                        </div>
                        <input type="text" id="pres-note" maxlength="140" placeholder="Note for customers (optional), e.g. At the factory">
                        <button type="button" class="btn primary" id="pres-leave">I'm leaving</button>
                        <p class="muted small">Tip: you can also type "leaving, back at 5" in the box above{{ $me->is_director ? ', or message your business WhatsApp from your own number (set it in Settings → Security)' : '' }}.</p>
                    </div>
                    <div id="pres-in" @unless ($presence['away']) hidden @endunless>
                        <h3>You are out of the office</h3>
                        <p class="muted small" id="pres-info">{{ $presence['away'] ? 'Away for '.$presence['since'].'. The AI is covering '.$presence['covered'].' chat(s); '.$presence['waiting'].' message(s) waiting for you.' : '' }}</p>
                        <button type="button" class="btn primary" id="pres-back">I'm back in the office</button>
                    </div>
                </div>
            </div>
            @endif
            <div class="rep-wrap">
                <button type="button" class="btn icon rep-btn" id="rep-btn" data-url="{{ route('director.reports') }}" data-read="{{ route('director.reports.read') }}" title="Reports from your team" aria-label="Reports from your team" aria-haspopup="dialog" aria-expanded="false">
                    <svg class="i" viewBox="0 0 24 24"><path d="M6 8a6 6 0 1 1 12 0c0 7 3 8 3 8H3s3-1 3-8M10 20a2 2 0 0 0 4 0"/></svg><em id="rep-n" hidden></em>
                </button>
                <div class="rep-pop card" id="rep-pop" hidden role="dialog" aria-label="Reports from your team">
                    <div class="row between"><h3>Team reports</h3><button type="button" class="btn sm" id="rep-all">Mark all read</button></div>
                    <div class="rep-list" id="rep-list"><p class="muted small">Loading…</p></div>
                </div>
            </div>
            @php $aiOn = \App\Pilot\Settings::get('ai_replies', '1') === '1'; $canAi = $me->is_director || $me->can_do('settings'); @endphp
            <div class="ai-sw {{ $aiOn ? 'on' : '' }}" id="ai-sw">
                <a class="ai-sw-ico" href="{{ route('settings') }}#ai" title="{{ $aiError ?: ($brainMode === 'local' ? 'No AI key: replies follow your rules and Knowledge page.' : 'AI service: '.$brainLabel) }} (open AI settings)"><x-icon name="bolt" style="width:14px;height:14px;color:var(--{{ $aiError ? 'rose' : ($brainMode === 'local' ? 'amber' : 'ok') }})" /></a>
                <button type="button" role="switch" aria-checked="{{ $aiOn ? 'true' : 'false' }}" data-url="{{ route('ai.replies') }}" @disabled(! $canAi)
                    title="{{ $canAi ? ($aiOn ? 'AI replies are on: the AI team answers chats and follows up by itself. Click to stop.' : 'AI replies are off: no automatic replies or follow-ups. Click to turn on.') : 'Only the Director can switch AI replies' }}">
                    <span class="ai-sw-t">AI replies</span><span class="ai-knob" aria-hidden="true"></span>
                </button>
            </div>
            <div class="rep-wrap view-wrap">
                <button type="button" class="btn icon" id="view-btn" title="{{ $studio ? $me->name.': appearance, text size, sign out' : 'Text size, full screen, theme, sign out' }}" aria-label="View options" aria-haspopup="dialog" aria-expanded="false">@if ($studio)<span class="st-avatar" style="--c:{{ $me->agent?->color ?? '#0E9F9E' }}">{{ mb_strtoupper(mb_substr($me->name, 0, 1)) }}</span>@else<x-icon name="sliders" />@endif</button>
                <div class="rep-pop card view-pop" id="view-pop" hidden role="dialog" aria-label="View options">
            @if ($studio)<div class="st-me st-only"><b>{{ $me->name }}</b><small>{{ $me->email }}</small><a href="{{ route('settings') }}#appearance">Interface and style</a></div>@endif
            <div class="tools" role="group" aria-label="Screen controls">
                <button class="btn icon" type="button" id="size-down" title="Make everything smaller" aria-label="Make everything smaller"><svg class="i" viewBox="0 0 24 24"><path d="M4 18l4.500-12h1L14 18M5.600 14h6.800M17 12h5"/></svg></button>
                <button class="btn icon" type="button" id="size-up" title="Make everything bigger" aria-label="Make everything bigger"><svg class="i" viewBox="0 0 24 24"><path d="M4 18l4.500-12h1L14 18M5.600 14h6.800M17 12h5M19.500 9.500v5"/></svg></button>
                <button class="btn icon" type="button" id="fullscreen" title="Full screen  ( F )" aria-label="Full screen"><svg class="i" viewBox="0 0 24 24"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg></button>
                <button class="btn icon theme-btn" type="button" id="theme-toggle" title="Switch between light and dark" aria-label="Switch between light and dark"><x-icon name="moon" class="i-moon" /><x-icon name="sun" class="i-sun" /></button>
            </div>
            <form method="post" action="{{ route('logout') }}" class="view-out">@csrf<button class="btn sm" title="Log out"><x-icon name="logout" /> Sign out</button></form>
                </div>
            </div>
@php $toolsHtml = ob_get_clean(); @endphp
        <header class="top">
            @if ($studio)
            <div class="st-bar st-only">
                <nav class="st-crumb" aria-label="You are here"><span>{{ $crumbGroup }}</span><span aria-hidden="true">/</span><b>{{ $pageTitle }}</b></nav>
                <button type="button" class="st-search" id="st-jump" title="Search screens and actions ( ⌘K )"><x-icon name="search" /><span>Search screens, leads, chats, actions</span><kbd>⌘K</kbd></button>
                <div class="rep-wrap st-new-wrap">
                    <button type="button" class="btn primary st-new" id="st-new" aria-haspopup="menu" aria-expanded="false"><x-icon name="plus" /> New <x-icon name="down" /></button>
                    <div class="rep-pop card st-new-pop" id="st-new-pop" hidden role="menu">
                        @if ($me->allows('inbox'))<a role="menuitem" href="{{ route('inbox') }}?new=1"><x-icon name="chat" /><span><b>WhatsApp chat</b><small>Message a number</small></span></a>@endif
                        @if ($me->allows('sales'))<a role="menuitem" href="{{ route('leads') }}?add=1"><x-icon name="leads" /><span><b>Lead</b><small>Add someone to the pipeline</small></span></a>
                        <a role="menuitem" href="{{ route('leadfinder') }}"><x-icon name="search" /><span><b>Lead list</b><small>From a sheet or Google</small></span></a>@endif
                        @if ($me->allows('orders'))<a role="menuitem" href="{{ route('orders') }}"><x-icon name="orders" /><span><b>Order</b><small>Record a sale</small></span></a>@endif
                        @if ($me->allows('accounts'))<a role="menuitem" href="{{ route('accounts') }}#pi"><x-icon name="rupee" /><span><b>Proforma invoice</b><small>Quote with GST, send on WhatsApp</small></span></a>@endif
                        @if ($me->allows('tasks'))<a role="menuitem" href="{{ route('tasks') }}?new=1"><x-icon name="tasks" /><span><b>Task</b><small>Give work to the team</small></span></a>@endif
                    </div>
                </div>
                {!! $toolsHtml !!}
            </div>
            @endif
            <div class="grow">
                <h1>{{ $pageTitle }}</h1>
                <div class="sub">@yield('subtitle')</div>
            </div>
            @if ($studio)
                {!! $cmdHtml !!}<div class="top-actions">@yield('actions')</div>
            @else
                {!! $cmdHtml !!}<div class="top-actions">@yield('actions')</div>{!! $toolsHtml !!}
            @endif
        </header>

        @if ($prefs['tab_bar'])
        <div class="tabs" id="tabs" aria-label="Open screens">
            <div class="tab-list" id="tab-list"></div>
            <div class="tab-tools">
                <div class="menu-wrap">
                    <button type="button" class="btn sm" id="split-open" aria-haspopup="true" aria-expanded="false" title="Open a second screen side by side"><svg class="i" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="16" rx="3"/><path d="M12 4v16"/></svg> Split view</button>
                    <div class="menu" id="split-menu" hidden></div>
                </div>
            </div>
        </div>
        @endif
        @endunless

        @if ($errors->any())
            <div class="card flat" style="border-color:rgba(242,123,107,.4);margin-bottom:16px"><b>Please check:</b> {{ $errors->first() }}</div>
        @endif

        <div class="work" id="work">
            <div class="pane" id="pane-main">@yield('content')</div>
            @unless ($embed)
            <div class="splitter" id="splitter" hidden role="separator" aria-orientation="vertical" title="Drag to resize"></div>
            <div class="pane pane-side" id="pane-side" hidden>
                <div class="pane-bar"><select id="split-pick" aria-label="Screen shown in the second window"></select><button type="button" class="btn icon sm" id="split-swap" title="Open this screen as the main window" aria-label="Open this screen as the main window"><svg class="i" viewBox="0 0 24 24"><path d="M7 7h11l-3-3M17 17H6l3 3"/></svg></button><button type="button" class="btn icon sm" id="split-close" title="Close the second window" aria-label="Close the second window"><x-icon name="x" /></button></div>
                <iframe id="split-frame" title="Second window"></iframe>
            </div>
            @endunless
        </div>
    </main>
</div>

@if (session('ok'))<div class="toast" data-toast>{{ session('ok') }}</div>@endif
@if (session('err'))<div class="toast err" data-toast>{{ session('err') }}</div>@endif

<script src="{{ asset('assets/motion.js') }}?v=4"></script>
<script src="{{ asset('assets/fx.js') }}?v=1" defer></script>
<script src="{{ asset('assets/handback.js') }}?v=1"></script>
<script src="{{ asset('assets/pilot.js') }}?v=23"></script>
@if ($studio)<script src="{{ asset('assets/studio.js') }}?v=10"></script>@endif
@stack('scripts')
</body>
</html>
