{{-- Studio "rail" menu: the everyday screens as icon + short name, everything else behind More. --}}
@php
    $names = ['myday' => 'My day', 'office' => 'Office', 'inbox' => 'Chats', 'questions' => 'AI asks', 'leads' => 'Pipeline', 'orders' => 'Orders', 'accounts' => 'Accounts', 'salesdash' => 'Dashboard',
        'leadfinder' => 'Find leads', 'leadmap' => 'Lead map', 'leadbank' => 'Lead Bank', 'approvals' => 'Approvals', 'tickets' => 'Support', 'broadcasts' => 'Broadcast', 'followups' => 'Follow-ups', 'ads' => 'Ads', 'content' => 'Content',
        'overview' => 'Overview', 'tasks' => 'Tasks', 'dataroom' => 'Data room', 'reports' => 'Reports', 'team' => 'Team', 'catalog' => 'Catalogue', 'knowledge' => 'Knowledge',
        'channels' => 'WhatsApp', 'settings' => 'Settings', 'staff' => 'Staff', 'sellbird' => 'Sellbird'];
    $all = collect($nav)->flatten(1)->keyBy(0);
    // The person's own menu (Customize), or the default everyday screens.
    $chosen = is_array($prefs['rail'] ?? null) && $prefs['rail'] ? $prefs['rail'] : ['myday', 'office', 'inbox', 'questions', 'leads', 'orders', 'accounts', 'salesdash'];
    $short = collect($chosen)->filter(fn ($r) => $all->has($r))->unique()->mapWithKeys(fn ($r) => [$r => $names[$r] ?? \Illuminate\Support\Str::limit($all[$r][1], 10, '')])->all();
    $railItems = collect(array_keys($short))->map(fn ($r) => $all[$r])->values();
    $desc = [
        'leadfinder' => 'Upload a sheet or search Google for new buyers', 'leadmap' => 'Say what and where; watch the map find and pin new buyers', 'leadbank' => 'Every lead you saved: lists, status, filters, Excel import', 'approvals' => 'Messages and actions waiting for your OK', 'broadcasts' => 'One message to many customers',
        'followups' => 'Reminders, payment and reorder messages', 'sellbird' => 'Cold email: find decision makers, write, send, handle replies', 'ads' => 'Meta and Google ad results', 'content' => 'Posts and creatives',
        'overview' => 'Live numbers for the office', 'tasks' => 'Work given to the team', 'tickets' => 'Complaints and returns', 'dataroom' => 'Saved files, reports and lists',
        'reports' => 'Daily reports from the team', 'team' => 'People, AI employees and roles', 'catalog' => 'Products, prices and price lists', 'knowledge' => 'What the AI knows about you',
        'myday' => 'Your plan: who to reply to, call and chase today', 'office' => 'The 3D office and live activity',
        'channels' => 'Linked WhatsApp numbers', 'settings' => 'Business, AI, security, appearance', 'salesdash' => 'Leads, sales, money and targets',
    ];
    // Every screen not on the rail, grouped. The everyday screens that were taken off the rail come back under "Every day".
    $more = ['Every day' => [], 'Sales' => collect(['leadbank', 'leadfinder', 'leadmap', 'approvals', 'tickets'])->filter(fn ($r) => $all->has($r) && ! isset($short[$r]))->map(fn ($r) => $all[$r])->values()->all()];
    foreach ($navMain as $i) { if (! isset($short[$i[0]]) && ! in_array($i[0], ['leadbank', 'leadfinder', 'leadmap', 'approvals'], true)) { $more['Every day'][] = $i; } }
    foreach ($navMore as $g => $items) {
        $left = array_values(array_filter($items, fn ($i) => ! isset($short[$i[0]]) && ! in_array($i[0], ['tickets'], true)));
        if ($left) { $more[$g] = $left; }
    }
    $more = array_filter($more);
    $moreOn = collect($more)->flatten(1)->contains(fn ($i) => $isOn($i[0]));
    $aiOn = \App\Pilot\Settings::get('ai_replies', '1') === '1';
@endphp
<aside class="side rail" id="side" aria-label="Main menu">
    <button type="button" id="side-collapse" class="rail-logo" title="Pilot — click to minimise or expand the menu  ( [ )" aria-label="Minimise or expand the menu"><span class="rail-logo-mark"><x-icon name="pilot" /></span><span class="rail-logo-txt"><b>Pilot</b><small>{{ \Illuminate\Support\Str::limit(\App\Pilot\Settings::get('business_name') ?: 'Workspace', 18) }}</small></span></button>
    <nav class="rail-nav">
        @foreach ($railItems as $item)
            @php $on = $isOn($item[0]); $b = $item[3] ?? null; @endphp
            <a href="{{ route($item[0]) }}" class="rail-item {{ $on ? 'on' : '' }}" data-route="{{ $item[0] }}" @if ($item[0] === 'accounts') data-drop-lead="pi" @endif data-nav="{{ $item[1] }}" title="{{ $item[1] }}" @if ($on) aria-current="page" @endif>
                <span class="rail-ico"><x-icon :name="$item[2]" />@if ($b)<span class="badge {{ in_array($b, ['approvals', 'questions']) ? 'warn' : '' }}" data-badge="{{ $b }}" @if (! $counts[$b]) hidden @endif>{{ $counts[$b] > 99 ? '99+' : $counts[$b] }}</span>@endif</span>
                <span class="rail-lbl">{{ $short[$item[0]] }}</span>
                <span class="rail-x" role="button" aria-label="Remove {{ $item[1] }} from the menu" title="Take off the menu">−</span>
            </a>
        @endforeach
        <button type="button" class="rail-item {{ $moreOn ? 'on' : '' }}" id="rail-more" aria-haspopup="dialog" aria-expanded="false" aria-controls="rail-fly" title="All tools">
            <span class="rail-ico"><x-icon name="apps" /><span class="badge warn" data-badge="approvals" @if (! $counts['approvals']) hidden @endif>{{ $counts['approvals'] }}</span></span>
            <span class="rail-lbl">More</span>
        </button>
    </nav>
    <div class="rail-foot">
        <button type="button" class="rail-item rail-ai {{ $aiOn ? 'is-on' : '' }}" id="rail-ai" role="switch" aria-checked="{{ $aiOn ? 'true' : 'false' }}" title="AI replies: {{ $aiOn ? 'on — the AI answers chats and follows up' : 'off — chats wait for you' }}">
            <span class="rail-ico"><x-icon name="bolt" /><i class="rail-dot"></i></span><span class="rail-lbl">AI {{ $aiOn ? 'on' : 'off' }}</span>
        </button>
        <a class="rail-me" href="{{ route('settings') }}#account" title="{{ $me->name }} · {{ $me->is_director ? 'Director' : ($me->role?->name ?? 'Team member') }} — your account">
            <span class="orb sm" style="--c:{{ $me->agent?->color ?? '#FFD27A' }}">{{ mb_strtoupper(mb_substr($me->name, 0, 1)) }}</span>
            <span class="rail-me-txt"><b>{{ \Illuminate\Support\Str::limit($me->name, 18) }}</b><small>{{ $me->is_director ? 'Director' : ($me->role?->name ?? 'Team member') }}</small></span>
        </a>
    </div>
</aside>
<div class="rail-fly card" id="rail-fly" role="dialog" aria-label="All tools" hidden>
    <div class="rail-fly-h">
        <label class="rail-find"><x-icon name="search" /><input type="search" placeholder="Find a tool" aria-label="Find a tool" data-rail-find></label>
        <button type="button" class="btn sm" id="rail-edit" title="Drag tools onto the side menu, reorder or remove them"><x-icon name="sliders" /> Customize</button>
        <button type="button" class="btn sm" id="rail-panel" title="Show the full menu list instead">Full list</button>
    </div>
    <div class="rail-edit-tip" hidden><span class="rail-edit-txt">Press <b class="rail-plus">+</b> or drag a tool onto the side menu. Drag menu items to reorder them, or drag one back here to take it off.</span><button type="button" class="btn sm primary" id="rail-done">Done</button> <button type="button" class="btn sm" id="rail-reset">Reset</button></div>
    <div class="rail-groups">
        @foreach ($more as $g => $items)
            @continue(! $items)
            <section class="rail-group"><h4>{{ $g }}</h4>
                @foreach ($items as $item)
                    @php $b = $item[3] ?? null; @endphp
                    <a href="{{ route($item[0]) }}" class="rail-tool {{ $isOn($item[0]) ? 'on' : '' }}" draggable="true" data-route="{{ $item[0] }}" data-short="{{ $names[$item[0]] ?? $item[1] }}" data-name="{{ strtolower($item[1].' '.($desc[$item[0]] ?? '')) }}">
                        <span class="rail-tool-ico"><x-icon :name="$item[2]" /></span>
                        <span class="grow"><b>{{ $item[1] }}</b>@if ($b && $counts[$b])<span class="badge warn">{{ $counts[$b] }}</span>@endif<small>{{ $desc[$item[0]] ?? '' }}</small></span>
                        <span class="rail-pin" role="button" title="Add to the side menu" aria-label="Add {{ $item[1] }} to the side menu">+</span>
                    </a>
                @endforeach
            </section>
        @endforeach
    </div>
</div>
