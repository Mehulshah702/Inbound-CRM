@extends('layouts.app')
@php
    use App\Pilot\Pipeline;
    use App\Pilot\Sales\LeadCard;
    $name = $c?->name ?: ('+'.$c?->phone);
    $openStages = array_values(array_filter($stages, fn ($s) => ! in_array($s['key'], Pipeline::CLOSED, true)));
    $pos = collect($openStages)->search(fn ($x) => $x['key'] === $lead->stage);
    $closed = in_array($lead->stage, Pipeline::CLOSED, true);
    $customDef = collect($cfg['custom'])->keyBy('key');
    $cv = (array) $lead->custom;
    $f30 = fn ($d) => now()->addDays($d)->setTime(10, 0)->format('Y-m-d\TH:i');
@endphp
@section('title', $name)
@section('subtitle', 'Lead #'.$lead->id.' · '.Pipeline::name($pipe).' · '.Pipeline::label($lead->stage, $pipe))

@section('content')
<div class="lc d-{{ $cfg['density'] }}" id="lc" data-id="{{ $lead->id }}" data-update="{{ route('leads.update', $lead) }}" data-leads="{{ url('leads') }}" data-stage-url="{{ route('leads.stage', $lead) }}"
     data-note="{{ route('leads.note', $lead) }}" data-task="{{ route('leads.task', $lead) }}" data-done-url="{{ route('leads.task.done', $lead) }}" data-custom="{{ route('leads.custom', $lead) }}"
     data-send="{{ $conv ? route('inbox.send', $conv) : '' }}" data-mode-url="{{ $conv ? route('inbox.mode', $conv) : '' }}" data-config="{{ route('leadcard.config') }}" data-del-url="{{ route('leads.delete', $lead) }}" data-back="{{ route('leads', $pipe === Pipeline::MAIN ? [] : ['p' => $pipe]) }}">
    {{-- ===== Left: details ===== --}}
    <aside class="lc-side">
        <div class="lc-top">
            <div class="lc-nav">
                <a class="lc-back" href="{{ route('leads', $pipe === Pipeline::MAIN ? [] : ['p' => $pipe]) }}" title="Back to the pipeline"><x-icon name="left" /><span>{{ Pipeline::name($pipe) }}</span></a>
                <span class="grow"></span>
                <span class="lc-saved" data-saved aria-live="polite"></span>
                <button type="button" class="lc-ib danger" data-lc-delete title="Delete this lead" aria-label="Delete this lead"><x-icon name="trash" /></button>
                @if ($canCustomize)<button type="button" class="lc-ib" id="lc-custom-btn" title="Customize this card" aria-label="Customize this card"><x-icon name="sliders" /></button>@endif
                <a class="lc-ib {{ $prev ? '' : 'off' }}" @if ($prev) href="{{ route('leads.show', $prev) }}" @endif title="Previous lead" aria-label="Previous lead"><x-icon name="left" /></a>
                <a class="lc-ib {{ $nextId ? '' : 'off' }}" @if ($nextId) href="{{ route('leads.show', $nextId) }}" @endif title="Next lead" aria-label="Next lead"><x-icon name="right" /></a>
            </div>
            <div class="lc-title">
                <span class="lc-av" style="--c:{{ ['#54C8FF', '#7BE0A4', '#F2B36B', '#E58BB5', '#B79CF5', '#6BC5F2'][$lead->id % 6] }}">{{ mb_strtoupper(mb_substr($c?->name ?: '#', 0, 1)) }}</span>
                <div class="grow">
                    <input class="lc-name" data-f="name" value="{{ $c?->name }}" placeholder="Add a name" maxlength="120" aria-label="Name">
                    <div class="lc-meta">@if ($c?->phone)<a href="tel:+{{ $c->phone }}">+{{ $c->phone }}</a> · @endif#{{ $lead->id }} · {{ $lead->created_at?->format('d M Y') }}</div>
                </div>
            </div>
            <div class="lc-acts">
                @if ($conv)<a class="lc-act" href="{{ route('inbox', ['c' => $conv->id]) }}"><x-icon name="chat" /><span>Chat</span></a>@endif
                @if ($c?->phone)<a class="lc-act" href="tel:+{{ $c->phone }}"><x-icon name="phone" /><span>Call</span></a>@endif
                @if ($canMoney)<a class="lc-act" href="{{ route('accounts', ['make' => 'pi', 'lead' => $lead->id]) }}"><x-icon name="rupee" /><span>PI</span></a>@endif
                @if ($conv)
                    <div class="lc-who-seg" role="group" aria-label="Who answers this chat" title="Who answers this customer on WhatsApp">
                        <button type="button" data-chatmode="ai" class="{{ $lead->mode !== 'human' ? 'on' : '' }}">AI</button><button type="button" data-chatmode="human" class="{{ $lead->mode === 'human' ? 'on' : '' }}">Me</button>
                    </div>
                @endif
            </div>

            <div class="lc-stagebox">
                <div class="lc-steps" role="radiogroup" aria-label="Stage">
                    @foreach ($openStages as $i => $s)
                        <button type="button" role="radio" aria-checked="{{ $s['key'] === $lead->stage ? 'true' : 'false' }}" class="lc-step {{ ! $closed && $pos !== false && $i <= $pos ? 'on' : '' }}" data-c="{{ $s['color'] }}" data-stage="{{ $s['key'] }}" title="Move to {{ $s['label'] }}"></button>
                    @endforeach
                </div>
                <div class="lc-stagenow">
                    <span class="lc-stage-pill" data-c="{{ Pipeline::color($lead->stage, $pipe) }}"><i class="dot"></i><b data-stage-label>{{ Pipeline::label($lead->stage, $pipe) }}</b></span>
                    <span class="lc-since">{{ $lead->stage_at ? $lead->stage_at->diffForHumans(null, true) : '' }}</span>
                    <span class="grow"></span>
                    <button type="button" class="lc-wl {{ $lead->stage === 'won' ? 'won' : '' }}" data-stage="won">Won</button>
                    <button type="button" class="lc-wl {{ $lead->stage === 'lost' ? 'lost' : '' }}" data-stage="lost">Lost</button>
                </div>
                @if (! $closed)
                <div class="lc-win w-{{ \App\Pilot\Sales\WinChance::tone($win[0]) }}" title="{{ implode(' · ', $win[1]) }}">
                    <span class="lc-win-l">Chance to buy</span><span class="lc-win-bar"><i style="width:{{ $win[0] }}%"></i></span><b class="num">{{ $win[0] }}%</b>
                </div>
                @if ($win[1])<div class="lc-why">{{ implode(' · ', $win[1]) }}</div>@endif
                @endif
                <select class="lc-pipe" data-f="pipe" aria-label="Pipeline">@foreach ($pipelines as $p)<option value="{{ $p['key'] }}" @selected($p['key'] === $pipe)>Pipeline: {{ $p['name'] }}</option>@endforeach</select>
            </div>

            @if ($openTask)
                <div class="lc-task" id="lc-open-task"><x-icon name="clock" /><span class="grow"><b>{{ $lead->next_followup_at->isPast() ? 'Overdue task' : 'Task' }}</b>{{ $openTask->text }}</span><button type="button" class="btn sm" data-task-done>Done</button></div>
            @elseif ($cfg['next_step'] && $next)
                <div class="lc-next k-{{ $next[1] }} u{{ $next[2] }}"><x-icon name="zap" /><span><b>Next step</b>{{ $next[0] }}</span></div>
            @endif
        </div>

        @if ($cfg['ai_tab'])
            <div class="lc-tabs" role="tablist">
                <button type="button" role="tab" class="on" data-tab="main" aria-selected="true">Details</button>
                <button type="button" role="tab" data-tab="ai" aria-selected="false">What AI knows</button>
            </div>
        @endif

        <div class="lc-scroll">
            <section class="lc-pane" data-pane="main">
                <dl class="lc-fields">
                @foreach ($cfg['fields'] as $fd)
                    @continue(! $fd['show'])
                    @php $k = $fd['key']; $label = LeadCard::label($k, $cfg); @endphp
                    @switch($k)
                        @case('assigned_agent_id')<dt>{{ $label }}</dt><dd><select data-f="assigned_agent_id"><option value="">AI team</option>@foreach ($people as $p)<option value="{{ $p->id }}" @selected($lead->assigned_agent_id === $p->id)>{{ $p->name }}{{ $p->type === 'ai' ? ' (AI)' : '' }}</option>@endforeach</select></dd>@break
                        @case('value')<dt>{{ $label }}</dt><dd><div class="lc-money"><span>Rs</span><input type="number" min="0" step="1" inputmode="numeric" data-f="value" value="{{ $lead->value ? (int) $lead->value : '' }}" placeholder="0"></div></dd>@break
                        @case('interest')<dt>{{ $label }}</dt><dd><input data-f="interest" value="{{ $lead->interest }}" placeholder="Product or need" maxlength="200"></dd>@break
                        @case('temperature')<dt>{{ $label }}</dt><dd><div class="lc-seg" data-seg="temperature">@foreach (['hot' => 'Hot', 'warm' => 'Warm', 'cold' => 'Cold'] as $tk => $tl)<button type="button" data-v="{{ $tk }}" class="{{ $lead->temperature === $tk ? 'on' : '' }} t-{{ $tk }}">{{ $tl }}</button>@endforeach</div></dd>@break
                        @case('next_followup_at')<dt>{{ $label }}</dt><dd class="lc-fu"><input type="datetime-local" data-f="next_followup_at" value="{{ $lead->next_followup_at?->format('Y-m-d\TH:i') }}"><span class="lc-quick">@foreach (['Tmrw' => 1, '3d' => 3, '1w' => 7] as $ql => $qd)<button type="button" data-fu="{{ $f30($qd) }}" title="Follow up {{ $qd === 1 ? 'tomorrow' : 'in '.$qd.' days' }}, 10 am">{{ $ql }}</button>@endforeach</span></dd>@break
                        @case('source')<dt>{{ $label }}</dt><dd><select data-f="source"><option value="">Not known</option>@foreach (\App\Models\Lead::SOURCES as $sk => $sl)<option value="{{ $sk }}" @selected($lead->source === $sk)>{{ $sl }}</option>@endforeach</select></dd>@break
                        @case('customer_type')<dt>{{ $label }}</dt><dd><select data-f="customer_type"><option value="">Normal price</option>@foreach (\App\Models\Product::TYPES as $pk => $pl)<option value="{{ $pk }}" @selected($c?->customer_type === $pk)>{{ $pl }}</option>@endforeach</select></dd>@break
                        @case('labels')<dt>{{ $label }}</dt><dd><div class="tag-edit lc-tags" data-tags>@foreach ((array) $lead->labels as $t)<span class="tag-chip">{{ $t }}<button type="button" data-untag aria-label="Remove tag {{ $t }}">✕</button></span>@endforeach<input data-tag-input placeholder="+ tag" maxlength="30" list="lc-tag-list"></div></dd>@break
                        @case('phone')<dt>{{ $label }}</dt><dd class="lc-ro">@if ($c?->phone)<a href="tel:+{{ $c->phone }}">+{{ $c->phone }}</a><button type="button" class="lc-mini" data-copy="+{{ $c->phone }}">Copy</button>@else — @endif</dd>@break
                        @case('city')<dt>{{ $label }}</dt><dd><input data-f="city" value="{{ $c?->city }}" maxlength="120" placeholder="Add city"></dd>@break
                        @case('address')<dt>{{ $label }}</dt><dd><input data-f="address" value="{{ $c?->address }}" maxlength="300" placeholder="Shop, street, area"></dd>@break
                        @case('map')<dt class="lc-full">{{ $label }}</dt><dd class="lc-full lc-mapbox" data-where="{{ route('leads.where', $lead) }}"><div class="lc-map" id="lc-map"><span class="lc-map-wait">Finding them on the map…</span></div><div class="lc-near" id="lc-near"></div></dd>@break
                        @case('lost_reason')<dt data-lost-row @if ($lead->stage !== 'lost') hidden @endif>{{ $label }}</dt><dd data-lost-row @if ($lead->stage !== 'lost') hidden @endif><input data-f="lost_reason" value="{{ $lead->lost_reason }}" maxlength="190" placeholder="Price, chose another seller…"></dd>@break
                        @case('notes')<dt class="lc-full">{{ $label }}</dt><dd class="lc-full"><textarea data-f="notes" rows="3" maxlength="5000" placeholder="Anything the team should remember">{{ $lead->notes }}</textarea></dd>@break
                        @default
                            @php $def = $customDef[$k] ?? null; $val = $cv[$k] ?? ''; @endphp
                            @if ($def)
                                <dt>{{ $label }}</dt><dd>
                                @switch($def['type'])
                                    @case('select')<select data-cf="{{ $k }}"><option value="">—</option>@foreach ($def['options'] as $o)<option @selected($val === $o)>{{ $o }}</option>@endforeach</select>@break
                                    @case('check')<label class="lc-check"><input type="checkbox" data-cf="{{ $k }}" @checked($val === '1')><span>{{ $val === '1' ? 'Yes' : 'No' }}</span></label>@break
                                    @case('date')<input type="date" data-cf="{{ $k }}" value="{{ $val }}">@break
                                    @case('number')<input type="number" data-cf="{{ $k }}" value="{{ $val }}" placeholder="—">@break
                                    @case('money')<div class="lc-money"><span>Rs</span><input type="number" min="0" data-cf="{{ $k }}" value="{{ $val }}" placeholder="0"></div>@break
                                    @case('phone')<input type="tel" data-cf="{{ $k }}" value="{{ $val }}" placeholder="—">@break
                                    @case('url')<input type="url" data-cf="{{ $k }}" value="{{ $val }}" placeholder="https://">@break
                                    @default<input data-cf="{{ $k }}" value="{{ $val }}" placeholder="—" maxlength="500">
                                @endswitch
                                </dd>
                            @endif
                    @endswitch
                @endforeach
                </dl>

                @if ($cfg['money'] && $canMoney)
                    <div class="lc-block">
                        <div class="lc-bh"><span>Money</span>@if ($owes > 0.5)<span class="chip amber">Owes {{ \App\Pilot\Accounts\Books::money($owes) }}</span>@endif</div>
                        @forelse ($docs as $p)
                            <div class="lc-doc"><span class="lc-dk">{{ $p['label'] }}</span><span class="grow">{{ $p['number'] }} <span class="muted">{{ $p['date'] }}</span></span><b class="num">{{ $p['total'] }}</b>@if ($p['label'] === 'PI')<span class="chip {{ $p['sent'] ? 'sky' : '' }}">{{ $p['sent'] ? 'Sent' : 'Draft' }}</span>@endif</div>
                        @empty
                            <p class="lc-none">No PI or invoice yet.</p>
                        @endforelse
                    </div>
                @endif
            </section>

            @if ($cfg['ai_tab'])
            <section class="lc-pane" data-pane="ai" hidden>
                @php
                    $P = ['who' => 'Who', 'need' => 'Needs', 'crop' => 'Crop / use', 'place' => 'Place', 'language' => 'Language', 'tone' => 'Style', 'budget' => 'Budget', 'objections' => 'Worries', 'decision' => 'Decides', 'stage_note' => 'Where they are'];
                    $prof = array_filter((array) $lead->profile, fn ($v) => $v !== null && $v !== '' && $v !== []);
                @endphp
                @if ($lead->summary)<p class="lc-summary">{{ $lead->summary }}</p>@endif
                @if ($prof)
                    <dl class="lc-fields ro">@foreach ($P as $pk => $pl)@if (! empty($prof[$pk]))<dt>{{ $pl }}</dt><dd>{{ is_array($prof[$pk]) ? implode(', ', $prof[$pk]) : $prof[$pk] }}</dd>@endif @endforeach</dl>
                @else
                    <p class="lc-none">The AI fills this in as the customer talks: what they need, their budget, their worries.</p>
                @endif
            </section>
            @endif
        </div>
    </aside>

    {{-- ===== Right: the full timeline ===== --}}
    <section class="lc-main">
        <header class="lc-mhead">
            <div class="lc-filter" role="tablist" aria-label="Show">
                <button type="button" class="on" data-show="all">All</button>
                <button type="button" data-show="msg">Chat <i>{{ $counts['msg'] }}</i></button>
                <button type="button" data-show="note">Notes &amp; tasks <i>{{ $counts['note'] }}</i></button>
                @if ($canMoney)<button type="button" data-show="money">Money <i>{{ $counts['money'] }}</i></button>@endif
                <button type="button" data-show="event">Changes</button>
            </div>
            <span class="grow"></span>
            <label class="lc-search"><x-icon name="search" /><input type="search" id="lc-q" placeholder="Search timeline" aria-label="Search timeline"></label>
        </header>

        <div class="lc-feed" id="lc-feed" data-feed-url="{{ route('leads.feed', $lead) }}" data-since="{{ now()->timestamp }}" data-day="{{ $feed->last() ? ($feed->last()['at']->isToday() ? 'Today' : ($feed->last()['at']->isYesterday() ? 'Yesterday' : $feed->last()['at']->format('d M Y'))) : '' }}">
            @include('crm._lead_feed', ['feed' => $feed, 'day' => null])
            <div class="lc-empty" id="lc-nomatch" hidden><b>Nothing matches</b></div>
            @if ($feed->count() <= 1)<div class="lc-empty"><b>No history yet</b><p class="small muted">WhatsApp messages, notes, tasks, PIs and stage changes will show up here.</p></div>@endif
        </div>

        <button type="button" class="lc-jump" id="lc-jump" hidden><x-icon name="down" /> New messages</button>
        <form class="lc-compose" id="lc-compose">
            <div class="lc-ctabs" role="tablist">
                @if ($conv)<button type="button" data-mode="chat"><x-icon name="whatsapp" />WhatsApp</button>@endif
                <button type="button" data-mode="note"><x-icon name="note" />Note</button>
                <button type="button" data-mode="task"><x-icon name="clock" />Task</button>
            </div>
            <div class="lc-taskrow" id="lc-taskrow" hidden>
                <span class="small muted">When</span><input type="datetime-local" id="lc-task-at" value="{{ $f30(1) }}">
                <span class="lc-quick">@foreach (['Today 6pm' => now()->setTime(18, 0)->format('Y-m-d\TH:i'), 'Tomorrow' => $f30(1), '3 days' => $f30(3), '1 week' => $f30(7)] as $ql => $qv)<button type="button" data-task-at="{{ $qv }}">{{ $ql }}</button>@endforeach</span>
            </div>
            <div class="lc-cbox">
                <textarea id="lc-text" rows="1" maxlength="4000"></textarea>
                <button class="btn primary" id="lc-send">Send</button>
            </div>
            <p class="lc-hint" id="lc-hint"></p>
        </form>
    </section>
</div>
<datalist id="lc-tag-list">@foreach ($allTags as $t)<option value="{{ $t }}">@endforeach</datalist>
<script type="application/json" id="lc-stages">{!! json_encode(collect($pipelines)->mapWithKeys(fn ($p) => [$p['key'] => $p['stages']]), JSON_HEX_TAG) !!}</script>

@if ($canCustomize)
{{-- Customize the card --}}
<dialog class="pipe-dlg wide lc-cdlg" id="lc-cdlg">
    <form method="dialog" class="stack">
        <div class="row between"><h2 style="margin:0">Customize the lead card</h2><button class="btn icon sm" value="cancel" aria-label="Close"><x-icon name="x" /></button></div>
        <p class="small muted" style="margin:0">Changes apply to every lead, for everyone in your team. Drag fields to change their order.</p>
        <div class="lc-cgrid">
            <div>
                <h4>Fields</h4>
                <ul class="lc-flist" id="lc-flist"></ul>
            </div>
            <div class="stack">
                <h4>Add your own field</h4>
                <div class="lc-newf">
                    <input id="lc-nf-label" placeholder="Field name, e.g. GST number" maxlength="40">
                    <select id="lc-nf-type">@foreach (LeadCard::TYPES as $tk => $tl)<option value="{{ $tk }}">{{ $tl }}</option>@endforeach</select>
                    <input id="lc-nf-opts" placeholder="Choices, separated by commas" hidden>
                    <button type="button" class="btn" id="lc-nf-add"><x-icon name="plus" /> Add field</button>
                </div>
                <h4>Card</h4>
                <label class="lc-opt"><span>Spacing</span><select id="lc-o-density"><option value="compact">Compact</option><option value="comfy">Comfortable</option></select></label>
                <label class="lc-opt"><input type="checkbox" id="lc-o-next"> Show the suggested next step</label>
                <label class="lc-opt"><input type="checkbox" id="lc-o-ai"> Show the "What AI knows" tab</label>
                <label class="lc-opt"><input type="checkbox" id="lc-o-money"> Show PIs, invoices and money owed</label>
            </div>
        </div>
        <div class="row" style="gap:8px"><span class="grow"></span><button class="btn" value="cancel">Cancel</button><button type="button" class="btn primary" id="lc-c-save">Save</button></div>
    </form>
</dialog>
<script type="application/json" id="lc-config">{!! json_encode(['cfg' => $cfg, 'builtin' => LeadCard::BUILTIN, 'types' => LeadCard::TYPES], JSON_HEX_TAG) !!}</script>
@endif
<dialog class="lc-zoom" id="lc-zoom"><img alt=""><button type="button" class="btn icon sm" data-close aria-label="Close"><x-icon name="x" /></button></dialog>
@endsection

@push('head')
<link rel="stylesheet" href="{{ asset('assets/vendor/leaflet/leaflet.css') }}">
<link rel="stylesheet" href="{{ asset('assets/leadcard.css') }}?v=9">
@endpush
@push('scripts')
<script src="{{ asset('assets/vendor/leaflet/leaflet.js') }}"></script>
<script src="{{ asset('assets/leadcard.js') }}?v=7" defer></script>
@endpush
