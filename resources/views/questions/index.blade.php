@extends('layouts.app')
@section('title', 'AI asks you')
@section('subtitle', 'When the AI needs you, it asks here. Answer in your own words; it replies to the customer.')

@php
    $tone = ['question' => 'sky', 'handoff' => 'amber', 'complaint' => 'rose'];
    $kindText = ['question' => 'Needs an answer', 'handoff' => 'Wants a person', 'complaint' => 'Complaint'];
    $kindHelp = ['question' => 'The AI does not know this. Tell it the answer and it will reply to the customer.', 'handoff' => 'The customer asked for a person. Reply yourself, or tell the AI what to say.', 'complaint' => 'Handle this with care. Your words decide what the customer is told.'];
    $sel = $items->firstWhere('id', (int) request('q')) ?? $items->first();
@endphp

@section('content')
<div class="qa2">
    <aside class="qa2-list card">
        <div class="qa2-tabs seg" role="tablist">
            <a role="tab" class="{{ $tab === 'open' ? 'on' : '' }}" href="{{ route('questions') }}">Waiting <span class="chip {{ $counts['open'] ? 'amber' : '' }}">{{ $counts['open'] }}</span></a>
            <a role="tab" class="{{ $tab === 'done' ? 'on' : '' }}" href="{{ route('questions', ['tab' => 'done']) }}">Answered <span class="chip">{{ $counts['done'] }}</span></a>
        </div>
        @forelse ($items as $q)
            @php $c = $q->conversation?->contact; @endphp
            <a class="qa2-item {{ $sel && $sel->id === $q->id ? 'on' : '' }}" href="{{ route('questions', array_filter(['tab' => $tab === 'done' ? 'done' : null, 'q' => $q->id])) }}">
                <span class="qa2-dot {{ $q->kind }}" aria-hidden="true"></span>
                <span class="grow">
                    <span class="row between"><b class="truncate">{{ $c?->name ?: ($c ? '+'.$c->phone : 'A chat') }}</b><time class="tiny muted">{{ $q->created_at->diffForHumans(null, true) }}</time></span>
                    <span class="qa2-kind {{ $tone[$q->kind] ?? '' }}">{{ $kindText[$q->kind] ?? 'Question' }}</span>
                    <span class="qa2-snip">{{ \Illuminate\Support\Str::limit($q->question, 90) }}</span>
                </span>
            </a>
        @empty
            <div class="qa2-empty">
                <x-icon name="ask" />
                <b>{{ $tab === 'open' ? 'All caught up' : 'Nothing answered yet' }}</b>
                <p>{{ $tab === 'open' ? 'When the AI needs something only you know — a trade price, a special request — or a customer asks for a person, it appears here.' : 'Questions you answer are kept here.' }}</p>
            </div>
        @endforelse
    </aside>

    <section class="qa2-detail card">
        @if (! $sel)
            <div class="qa2-blank"><x-icon name="ask" /><b>Nothing to answer</b><p class="muted">Your AI team is handling every chat by itself right now.</p></div>
        @else
            @php $c = $sel->conversation?->contact; @endphp
            <header class="qa2-head">
                <span class="orb" style="--c:#7aa7ff">{{ mb_strtoupper(mb_substr($c?->name ?: '#', 0, 1)) }}</span>
                <div class="grow">
                    <div class="row" style="gap:8px;flex-wrap:wrap"><b>{{ $c?->name ?: ($c ? '+'.$c->phone : 'A chat') }}</b><span class="chip {{ $tone[$sel->kind] ?? '' }}">{{ $kindText[$sel->kind] ?? 'Question' }}</span>@if ($sel->lead)<span class="chip">{{ \App\Pilot\Pipeline::label($sel->lead->stage, $sel->lead->pipeline) }}</span>@endif</div>
                    <div class="tiny muted">{{ $c ? '+'.$c->phone : '' }} · asked by {{ $sel->agent?->name ?? 'your AI team' }} {{ $sel->created_at->diffForHumans() }}</div>
                </div>
                @if ($sel->conversation)<a class="btn sm" href="{{ route('inbox', ['c' => $sel->conversation_id]) }}"><x-icon name="chat" /> Open chat</a>@endif
            </header>

            <div class="qa2-ask">
                <div class="qa2-label">{{ $sel->agent?->name ?? 'The AI' }} asks</div>
                <p class="qa2-question">{!! nl2br(e($sel->question)) !!}</p>
                @if ($tab === 'open')<p class="qa2-help">{{ $kindHelp[$sel->kind] ?? '' }}</p>@endif
            </div>

            @php $msgs = $sel->conversation ? $sel->conversation->messages()->orderByDesc('id')->limit(6)->get()->reverse() : collect(); @endphp
            @if ($msgs->count())
                <div class="qa2-chat">
                    <div class="qa2-label">Recent conversation</div>
                    @foreach ($msgs as $m)
                        <div class="qa2-msg {{ $m->direction }}"><span>{{ \Illuminate\Support\Str::limit($m->forAi(), 300) }}</span><small>{{ $m->direction === 'in' ? ($c?->name ?: 'Customer') : ($m->agent?->name ?? 'You') }} · {{ $m->created_at?->format('d M, H:i') }}</small></div>
                    @endforeach
                </div>
            @elseif ($sel->customer_said)
                <div class="qa2-chat"><div class="qa2-label">The customer said</div><div class="qa2-msg in"><span>{{ $sel->customer_said }}</span></div></div>
            @endif

            @if ($tab === 'open')
                <form class="qa2-form" data-answer="{{ route('questions.answer', $sel) }}" data-preview="{{ route('questions.preview', $sel) }}" data-dismiss="{{ route('questions.dismiss', $sel) }}">
                    <div class="qa2-label">Your answer</div>
                    <div class="qa-input">
                        <textarea name="answer" rows="3" maxlength="4000" required placeholder="{{ $sel->kind === 'question' ? 'e.g. Trade price is ₹540 a litre for 20 litres or more, free delivery in Gujarat' : 'e.g. Sorry for the trouble. We are sending a replacement today.' }}"></textarea>
                        <button type="button" class="btn icon mic" data-dictate=".qa2-form textarea" title="Speak your answer" aria-label="Speak your answer"><x-icon name="mic" /></button>
                    </div>
                    <div class="qa2-modes" role="radiogroup" aria-label="How to reply">
                        <label class="qa2-mode"><input type="radio" name="mode" value="ai" checked><span><b>AI writes the reply</b><small>It turns your answer into a friendly message in the customer's language.</small></span></label>
                        <label class="qa2-mode"><input type="radio" name="mode" value="exact"><span><b>Send my words</b><small>Your text goes to the customer exactly as written.</small></span></label>
                    </div>
                    <div class="qa2-preview" hidden><div class="qa2-label">The customer will get <span class="tiny muted">(you can edit it)</span></div><div class="qa-bubble" contenteditable="true" spellcheck="true"></div></div>
                    <div class="qa2-checks">
                        @if ($sel->kind === 'question')<label class="kb-check"><input type="checkbox" name="remember" value="1" checked> <span>Remember this answer, so the AI can answer it next time</span></label>@endif
                        @if ($sel->lead?->mode === 'human')<label class="kb-check"><input type="checkbox" name="give_back" value="1" checked> <span>Give the chat back to the AI afterwards</span></label>@endif
                    </div>
                    <div class="qa2-acts">
                        <button type="button" class="btn ghost" data-dismiss-btn title="Close this without sending anything">Close without reply</button>
                        <span class="grow"></span>
                        <button type="button" class="btn" data-preview-btn>Preview</button>
                        <button type="submit" class="btn primary"><x-icon name="send" /> Send answer</button>
                    </div>
                </form>
            @else
                <div class="qa2-done">
                    <div class="qa2-label">{{ $sel->status === 'dismissed' ? 'Closed' : 'Answered' }} by {{ $sel->answerer?->name ?? 'someone' }} · {{ $sel->answered_at?->diffForHumans() }}</div>
                    @if ($sel->answer)<p><span class="muted">Your answer:</span> {{ $sel->answer }}</p>@endif
                    @if ($sel->reply)<div class="qa2-label">Sent to the customer</div><div class="qa-bubble sent">{!! nl2br(e($sel->reply)) !!}</div>@endif
                </div>
            @endif
        @endif
    </section>
</div>
@endsection

@push('head')
<style>
.qa2 { display: grid; grid-template-columns: 340px minmax(0, 1fr); gap: 16px; align-items: start; }
.qa2-list { padding: 10px; display: flex; flex-direction: column; gap: 2px; max-height: calc(100vh / var(--z, 1) - 190px); overflow-y: auto; position: sticky; top: 12px; }
.qa2-tabs { margin: 2px 2px 10px; display: flex; } .qa2-tabs a { flex: 1; justify-content: center; display: inline-flex; gap: 6px; align-items: center; }
.qa2-item { display: flex; gap: 10px; padding: 10px; border-radius: 10px; text-decoration: none; color: var(--ink); }
.qa2-item:hover { background: var(--glass); } .qa2-item.on { background: rgb(var(--acc) / .1); }
.qa2-item .grow { display: flex; flex-direction: column; gap: 3px; min-width: 0; }
.qa2-dot { width: 8px; height: 8px; border-radius: 50%; margin-top: 7px; flex: none; background: var(--sky, #4f8df7); }
.qa2-dot.handoff { background: var(--amber); } .qa2-dot.complaint { background: var(--rose); }
.qa2-kind { font-size: 11.5px; font-weight: 600; color: var(--muted); }
.qa2-kind.amber { color: var(--amber); } .qa2-kind.rose { color: var(--rose); } .qa2-kind.sky { color: #3b7ddd; }
.qa2-snip { font-size: 12.5px; color: var(--muted); line-height: 1.4; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.qa2-empty, .qa2-blank { text-align: center; padding: 40px 16px; color: var(--muted); display: flex; flex-direction: column; align-items: center; gap: 6px; }
.qa2-empty svg, .qa2-blank svg { width: 28px; height: 28px; color: var(--mint); } .qa2-empty b, .qa2-blank b { color: var(--ink); } .qa2-empty p { font-size: 13px; margin: 0; max-width: 280px; }
.qa2 .qa2-detail.card { padding: 0 !important; overflow: hidden; }
.qa2-head { display: flex; gap: 12px; align-items: center; padding: 16px 20px; border-bottom: 1px solid var(--line); }
.qa2-ask, .qa2-chat, .qa2-form, .qa2-done { padding: 16px 20px; }
.qa2-ask { background: color-mix(in srgb, rgb(var(--acc)) 5%, transparent); border-bottom: 1px solid var(--line); }
.qa2-label { font-size: 12px; font-weight: 600; color: var(--muted); margin-bottom: 8px; }
.qa2-question { font-size: 17px; line-height: 1.5; font-weight: 500; margin: 0; color: var(--ink); }
.qa2-help { margin: 8px 0 0; font-size: 13px; color: var(--muted); }
.qa2-chat { display: flex; flex-direction: column; gap: 6px; border-bottom: 1px solid var(--line); background: var(--glass); }
.qa2-msg { max-width: 78%; display: flex; flex-direction: column; gap: 2px; padding: 8px 11px; border-radius: 12px; font-size: 13.5px; line-height: 1.45; background: var(--panel); border: 1px solid var(--line); align-self: flex-start; }
.qa2-msg.out { align-self: flex-end; background: color-mix(in srgb, #25d366 14%, var(--panel)); border-color: transparent; }
.qa2-msg small { font-size: 11px; color: var(--muted); }
.qa2-form { display: flex; flex-direction: column; gap: 12px; }
.qa2-form textarea { width: 100%; font-size: 14.5px; }
.qa2-modes { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.qa2-mode { display: flex; gap: 10px; align-items: flex-start; padding: 12px; border: 1px solid var(--line); border-radius: 12px; cursor: pointer; transition: border-color .15s, background-color .15s; }
.qa2-mode:has(input:checked) { border-color: rgb(var(--acc) / .6); background: rgb(var(--acc) / .06); }
.qa2-mode input { margin-top: 3px; } .qa2-mode b { display: block; font-size: 13.5px; } .qa2-mode small { display: block; font-size: 12px; color: var(--muted); margin-top: 2px; line-height: 1.4; }
.qa2-checks { display: flex; flex-direction: column; gap: 6px; }
.qa2-acts { display: flex; gap: 8px; align-items: center; padding-top: 4px; border-top: 1px solid var(--line); padding-top: 14px; }
.qa2-acts .btn svg { width: 15px; height: 15px; }
.qa2-done p { margin: 0 0 12px; font-size: 14px; }
@media (max-width: 980px) { .qa2 { grid-template-columns: 1fr; } .qa2-list { position: static; max-height: none; } .qa2-modes { grid-template-columns: 1fr; } }
</style>
@endpush

@push('scripts')
<script>
(function () {
  const f = document.querySelector('.qa2-form'); if (!f) return;
  const err = async (res) => { let m = 'Could not send. Try again.'; try { const j = await res.json(); m = j.error || j.message || m; } catch (e) {} pilot.toast(m, true); };
  const box = f.querySelector('.qa2-preview'), bubble = f.querySelector('.qa-bubble'), ta = f.querySelector('textarea');
  ta.focus();
  ta.addEventListener('input', () => { box.hidden = true; bubble.textContent = ''; });
  f.querySelectorAll('input[name=mode]').forEach((r) => r.addEventListener('change', () => { box.hidden = true; }));
  const next = () => { const n = document.querySelector('.qa2-item.on')?.nextElementSibling || document.querySelector('.qa2-item:not(.on)'); location.href = n && n.classList.contains('qa2-item') && n.href ? n.href : location.pathname; };
  f.querySelector('[data-preview-btn]').addEventListener('click', async (e) => {
    if (!ta.value.trim()) return ta.focus();
    if (f.elements.mode.value === 'exact') { bubble.textContent = ta.value.trim(); box.hidden = false; return; }
    const b = e.currentTarget; b.disabled = true; b.textContent = 'Writing…';
    const res = await pilot.post(f.dataset.preview, { answer: ta.value });
    b.disabled = false; b.textContent = 'Preview';
    if (!res.ok) return err(res);
    bubble.textContent = (await res.json()).reply; box.hidden = false;
  });
  f.addEventListener('submit', async (e) => {
    e.preventDefault();
    if (!ta.value.trim()) return ta.focus();
    const btn = f.querySelector('[type=submit]'); btn.disabled = true; btn.lastChild.textContent = ' Sending…';
    const body = { answer: ta.value, mode: f.elements.mode.value, remember: !!(f.elements.remember && f.elements.remember.checked), give_back: f.elements.give_back ? f.elements.give_back.checked : true };
    if (!box.hidden && bubble.textContent.trim()) body.reply = bubble.innerText.trim();
    const res = await pilot.post(f.dataset.answer, body);
    if (!res.ok) { btn.disabled = false; btn.lastChild.textContent = ' Send answer'; return err(res); }
    pilot.toast('Sent to the customer.');
    setTimeout(next, 450);
  });
  f.querySelector('[data-dismiss-btn]').addEventListener('click', async () => {
    const res = await pilot.post(f.dataset.dismiss, {});
    if (!res.ok) return err(res);
    pilot.toast('Closed.'); setTimeout(next, 300);
  });
})();
</script>
@endpush
