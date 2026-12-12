@extends('layouts.app')
@section('title', 'My day')
@section('subtitle', now()->format('l, d F').' · your plan, most urgent first')

@php
    use App\Pilot\Accounts\Books;
    $hour = now()->hour; $hello = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
    $first = explode(' ', auth()->user()->name)[0];
    $n = $reply->count() + $follow->count() + $hot->count() + count($pis) + count($money) + $tasks->count();
    $name = fn ($l) => $l->contact?->name ?: ('+'.$l->contact?->phone);
    $chat = fn ($l) => $l->conversation ? route('inbox', ['c' => $l->conversation->id]) : null;
@endphp

@section('content')
<div class="md">
    <div class="md-hero card">
        @php
            $owed = collect($money)->sum('balance');
            $speak = $hello.', '.$first.'. '
                .($reply->count() ? $reply->count().' customer'.($reply->count() === 1 ? ' is' : 's are').' waiting for your reply'.($reply->first()?->contact?->name ? ', starting with '.$reply->first()->contact->name : '').'. ' : 'No customer is waiting for you. ')
                .($follow->count() ? $follow->count().' follow-up'.($follow->count() === 1 ? '' : 's').' due today. ' : '')
                .($hot->count() ? $hot->count().' hot lead'.($hot->count() === 1 ? ' has' : 's have').' gone quiet; call '.($hot->first()?->contact?->name ?: 'them').' first. ' : '')
                .(count($pis) ? count($pis).' price quote'.(count($pis) === 1 ? ' is' : 's are').' waiting for an answer. ' : '')
                .($owed > 0 ? 'Money to collect: '.number_format($owed).' rupees from '.count($money).' customer'.(count($money) === 1 ? '' : 's').'. ' : '')
                .($questions ? 'The AI has '.$questions.' question'.($questions === 1 ? '' : 's').' for you. ' : '')
                .'Have a good day.';
        @endphp
        <div><h2>{{ $hello }}, {{ $first }}. <button type="button" class="md-listen" id="md-listen" data-text="{{ $speak }}" title="Listen to your day (about 20 seconds)"><svg viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></svg><span>Listen</span></button></h2><p class="muted">{{ $n ? 'Here is what needs you today, most urgent first.' : 'Nothing urgent. A good day to call old customers or plan the season.' }}</p></div>
        <div class="md-stats">
            <a href="#md-reply"><b class="num">{{ $reply->count() }}</b><span>to reply</span></a>
            <a href="#md-follow"><b class="num">{{ $follow->count() }}</b><span>follow-ups</span></a>
            <a href="#md-money"><b class="num">{{ count($money) }}</b><span>to collect</span></a>
            <a href="{{ route('questions') }}"><b class="num">{{ $questions }}</b><span>AI questions</span></a>
        </div>
    </div>

    <div class="md-grid">
        <section class="card md-sec" id="md-reply">
            <h3><span class="md-num u3">1</span>Reply first <small>Customers waiting for a person</small></h3>
            @forelse ($reply as $c)
                <div class="md-row"><span class="orb sm" style="--c:#7aa7ff">{{ mb_strtoupper(mb_substr($c->contact?->name ?: '#', 0, 1)) }}</span>
                    <div class="grow"><b>{{ $c->contact?->name ?: '+'.$c->contact?->phone }}</b><div class="md-sub">{{ \Illuminate\Support\Str::limit($c->last_preview, 70) }} · {{ $c->last_message_at?->diffForHumans() }}</div></div>
                    <span class="chip rose">{{ $c->unread_count }}</span><a class="btn sm primary" href="{{ route('inbox', ['c' => $c->id]) }}">Reply</a></div>
            @empty<p class="md-none">No customer is waiting for you.</p>@endforelse
        </section>

        <section class="card md-sec" id="md-follow">
            <h3><span class="md-num u2">2</span>Follow-ups due <small>Promised a call or message today</small></h3>
            @forelse ($follow as $l)
                <div class="md-row" data-lead="{{ $l->id }}"><span class="orb sm" style="--c:#f2a23a">{{ mb_strtoupper(mb_substr($name($l), 0, 1)) }}</span>
                    <div class="grow"><a class="md-name" href="{{ route('leads.show', $l) }}"><b>{{ $name($l) }}</b></a><div class="md-sub">{{ \App\Pilot\Pipeline::label($l->stage, $l->pipeline) }}{{ $l->interest ? ' · '.$l->interest : '' }} · <span class="{{ $l->next_followup_at->isPast() ? 'bad' : '' }}">{{ $l->next_followup_at->isPast() ? 'overdue '.$l->next_followup_at->diffForHumans(null, true) : 'at '.$l->next_followup_at->format('H:i') }}</span></div></div>
                    @if ($l->contact?->phone)<a class="btn sm icon" href="tel:+{{ $l->contact->phone }}" title="Call" aria-label="Call"><x-icon name="phone" /></a>@endif
                    @if ($chat($l))<a class="btn sm" href="{{ $chat($l) }}">Chat</a>@endif
                    <button type="button" class="btn sm" data-snooze="{{ $l->id }}" title="Move this follow-up to tomorrow">Tomorrow</button></div>
            @empty<p class="md-none">No follow-ups due today.</p>@endforelse
        </section>

        <section class="card md-sec">
            <h3><span class="md-num u2">3</span>Hot leads gone quiet <small>Call before they cool down</small></h3>
            @forelse ($hot as $l)
                <div class="md-row"><span class="orb sm" style="--c:#e5604d">{{ mb_strtoupper(mb_substr($name($l), 0, 1)) }}</span>
                    <div class="grow"><a class="md-name" href="{{ route('leads.show', $l) }}"><b>{{ $name($l) }}</b></a><div class="md-sub">{{ $l->interest ?: 'No product yet' }} · quiet {{ $l->last_inbound_at ? $l->last_inbound_at->diffForHumans(null, true) : 'since added' }}</div></div>
                    @if ($l->contact?->phone)<a class="btn sm icon" href="tel:+{{ $l->contact->phone }}" title="Call" aria-label="Call"><x-icon name="phone" /></a>@endif
                    @if ($chat($l))<a class="btn sm" href="{{ $chat($l) }}">Chat</a>@endif
                    @if (auth()->user()->allows('accounts'))<a class="btn sm" href="{{ route('accounts', ['make' => 'pi', 'lead' => $l->id]) }}">PI</a>@endif</div>
            @empty<p class="md-none">No hot lead has gone quiet.</p>@endforelse
        </section>

        @if (auth()->user()->allows('accounts'))
        <section class="card md-sec">
            <h3><span class="md-num u2">4</span>PIs waiting for an answer <small>Sent, no invoice yet</small></h3>
            @forelse ($pis as $p)
                <div class="md-row"><span class="dr2-ico sm"><x-icon name="rupee" /></span>
                    <div class="grow"><b>{{ $p['party'] }}</b><div class="md-sub">{{ $p['number'] }} · {{ Books::money($p['total']) }} · sent {{ $p['days'] }} day{{ $p['days'] === 1 ? '' : 's' }} ago</div></div>
                    @if ($p['phone'])<a class="btn sm icon" href="tel:{{ preg_replace('/[^\d+]/', '', $p['phone']) }}" title="Call" aria-label="Call"><x-icon name="phone" /></a>@endif
                    <a class="btn sm" href="{{ route('accounts') }}">Open</a></div>
            @empty<p class="md-none">No PI is waiting for a reply.</p>@endforelse
        </section>

        <section class="card md-sec" id="md-money">
            <h3><span class="md-num u1">5</span>Money to collect <small>Overdue bills in Accounts</small></h3>
            @forelse ($money as $d)
                <div class="md-row"><span class="dr2-ico sm k-writing"><x-icon name="rupee" /></span>
                    <div class="grow"><b>{{ $d['party'] }}</b><div class="md-sub">{{ count($d['bills']) }} bill{{ count($d['bills']) === 1 ? '' : 's' }} · {{ $d['oldest_overdue'] }} days overdue</div></div>
                    <b class="num bad">{{ Books::money($d['balance']) }}</b>
                    @if ($d['phone'])<button type="button" class="btn sm" data-remind="{{ $d['party_id'] }}">Remind</button>@endif</div>
            @empty<p class="md-none">Nothing overdue.</p>@endforelse
        </section>
        @endif

        <section class="card md-sec">
            <h3><span class="md-num u1">6</span>Team tasks <small>Open tasks for you and your staff</small></h3>
            @forelse ($tasks as $t)
                <div class="md-row"><span class="orb sm" style="--c:{{ $t->agent?->color ?? '#8a9d92' }}">{{ mb_substr($t->agent?->name ?? '?', 0, 1) }}</span>
                    <div class="grow"><b>{{ $t->title }}</b><div class="md-sub">{{ $t->agent?->name }}{{ $t->due_at ? ' · by '.$t->due_at->format('d M, H:i') : '' }}@if ($t->due_at?->isPast()) · <span class="bad">overdue</span>@endif</div></div>
                    <button type="button" class="btn sm" data-task-done="{{ $t->id }}">Done</button></div>
            @empty<p class="md-none">No open tasks.</p>@endforelse
        </section>
    </div>
</div>
@endsection

@push('head')
<style>
.md { display: flex; flex-direction: column; gap: 16px; }
.md-hero { display: flex; align-items: center; justify-content: space-between; gap: 20px; flex-wrap: wrap; padding: 20px 22px; }
.md-hero h2 { margin: 0 0 4px; font-size: 22px; letter-spacing: -.02em; display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.md-listen { display: inline-flex; align-items: center; gap: 6px; height: 30px; padding: 0 12px 0 10px; border: 0; border-radius: 999px; background: var(--mint); color: var(--mint-ink, #fff); font: inherit; font-size: 12.5px; font-weight: 600; letter-spacing: 0; cursor: pointer; }
.md-listen svg { width: 13px; height: 13px; fill: currentColor; } .md-listen.on { background: var(--rose); } .md-hero p { margin: 0; }
.md-stats { display: flex; gap: 8px; }
.md-stats a { display: flex; flex-direction: column; align-items: center; min-width: 92px; padding: 10px 12px; border-radius: 12px; background: var(--glass); text-decoration: none; color: var(--ink); }
.md-stats a:hover { background: var(--glass-2); } .md-stats b { font-size: 22px; font-weight: 650; } .md-stats span { font-size: 12px; color: var(--muted); }
.md-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; align-items: start; }
.md-sec { padding: 16px 18px; }
.md-sec h3 { display: flex; align-items: center; gap: 10px; margin: 0 0 8px; font-size: 15px; flex-wrap: wrap; }
.md-sec h3 small { font-size: 12px; font-weight: 400; color: var(--muted); }
.md-num { display: grid; place-items: center; width: 22px; height: 22px; border-radius: 50%; font-size: 12px; font-weight: 700; background: var(--glass-2); color: var(--muted); }
.md-num.u3 { background: color-mix(in srgb, var(--rose) 14%, transparent); color: var(--rose); } .md-num.u2 { background: color-mix(in srgb, var(--amber) 16%, transparent); color: color-mix(in srgb, var(--amber) 80%, var(--ink)); }
.md-row { display: flex; align-items: center; gap: 10px; padding: 9px 0; border-top: 1px solid var(--line); font-size: 13.5px; }
.md-row .grow { min-width: 0; } .md-row b { display: block; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.md-sub { font-size: 12px; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.md-row .btn.icon svg { width: 14px; height: 14px; }
.md .bad { color: var(--rose); } .md-name { color: inherit; text-decoration: none; } .md-name:hover b { text-decoration: underline; }
.md-none { margin: 4px 0 0; font-size: 13px; color: var(--muted); padding-top: 8px; border-top: 1px solid var(--line); }
.dr2-ico { width: 28px; height: 28px; border-radius: 8px; display: grid; place-items: center; background: rgb(var(--acc) / .1); color: var(--mint); flex: none; } .dr2-ico svg { width: 15px; height: 15px; }
.dr2-ico.k-writing { background: rgb(242 162 58 / .14); color: #c97c14; }
@media (max-width: 1100px) { .md-grid { grid-template-columns: 1fr; } }
</style>
@endpush

@push('scripts')
<script>
(function () {
  // Listen: your day read out loud by the computer's own voice (nothing is sent anywhere).
  const L = document.getElementById('md-listen');
  if (L && 'speechSynthesis' in window) {
    L.addEventListener('click', () => {
      if (speechSynthesis.speaking) { speechSynthesis.cancel(); L.classList.remove('on'); L.querySelector('span').textContent = 'Listen'; return; }
      const u = new SpeechSynthesisUtterance(L.dataset.text);
      const v = speechSynthesis.getVoices(); u.voice = v.find((x) => /en-IN/i.test(x.lang)) || v.find((x) => /^en/i.test(x.lang)) || null; u.rate = 1;
      u.onend = u.onerror = () => { L.classList.remove('on'); L.querySelector('span').textContent = 'Listen'; };
      L.classList.add('on'); L.querySelector('span').textContent = 'Stop'; speechSynthesis.speak(u);
    });
  } else if (L) L.hidden = true;
  document.addEventListener('click', async (e) => {
    const s = e.target.closest('[data-snooze]'), r = e.target.closest('[data-remind]'), t = e.target.closest('[data-task-done]');
    if (s) { const res = await pilot.post(@json(route('leads.bulk')), { ids: [Number(s.dataset.snooze)], action: 'followup', value: '1' }); if (res.ok) { s.closest('.md-row').remove(); pilot.toast('Moved to tomorrow.'); } }
    if (r) { if (!confirm('Send a payment reminder on WhatsApp now?')) return; r.disabled = true; const res = await pilot.post(@json(route('salesdash.remind')), { party: r.dataset.remind }); const j = await res.json().catch(() => ({})); if (res.ok) { r.textContent = 'Sent'; } else { r.disabled = false; pilot.toast(j.error || 'Could not send.', true); } }
    if (t) { const res = await pilot.post(@json(url('staff/tasks')) + '/' + t.dataset.taskDone + '/done', {}); if (res.ok) { t.closest('.md-row').remove(); pilot.toast('Task done.'); } }
  });
})();
</script>
@endpush
