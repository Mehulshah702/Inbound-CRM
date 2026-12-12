@extends('layouts.app')
@section('title', 'Follow-ups')
@section('subtitle', 'What Meera sends, and when, if a customer goes quiet')
@section('actions')
    <button class="btn primary" data-open="dlg-rule" data-title="Add follow-up step" data-fill='{"is_active":1,"step":1,"trigger":"no_reply"}'><x-icon name="plus" /> Add step</button>
@endsection

@php
    $names = ['no_reply' => ['Lead stopped replying', 'after our last message'], 'payment_pending' => ['Payment pending', 'after the order was created'], 'review' => ['Review request', 'after delivery (days set in Settings)'], 'reorder' => ['Reorder reminder', 'after delivery (days set in Settings)']];
    $human = fn ($m) => $m === 0 ? 'right away' : ($m % 1440 === 0 ? ($m / 1440).' day'.($m / 1440 > 1 ? 's' : '') : ($m % 60 === 0 ? ($m / 60).' hour'.($m / 60 > 1 ? 's' : '') : $m.' min'));
@endphp

@section('content')
<div class="grid g-main">
    <div class="stack" style="gap:16px">
        @php $S = \App\Pilot\Settings::all(); @endphp
        <form class="card stack" method="post" action="{{ route('followups.aftersale') }}" style="gap:14px">
            @csrf
            <div class="card-h"><span class="ico"><x-icon name="rupee" /></span><div><h2>After the sale</h2><div class="tiny muted">Reminders that bring money and repeat orders in. Each runs only while AI replies are on, within work hours, and never to people who opted out.</div></div></div>
            <div class="as-block">
                <label class="switch"><input type="checkbox" name="pay_remind_on" value="1" @checked($S['pay_remind_on'] === '1')><i></i> <b>Payment reminders</b> from Accounts (unpaid bills)</label>
                <div class="fields"><div><label class="f">Days after the due date</label><input name="pay_remind_days" value="{{ $S['pay_remind_days'] }}" pattern="[0-9, ]+" placeholder="0,7,15"><div class="tiny muted">Due date = bill date + the due days set in Accounts → Settings ({{ \App\Pilot\Accounts\Books::dueDays() }} now).</div></div>
                <div class="full"><label class="f">Message</label><textarea name="pay_remind_msg" rows="2" maxlength="600">{{ $S['pay_remind_msg'] }}</textarea><div class="tiny muted">{name} {amount} {bill} {date} {days} {upi} {business}</div></div></div>
            </div>
            <div class="as-block">
                <label class="switch"><input type="checkbox" name="reorder_remind_on" value="1" @checked($S['reorder_remind_on'] === '1')><i></i> <b>Reorder reminders</b> after each product's reorder days (set in Catalogue)</label>
                <div class="fields"><div class="full"><label class="f">Message</label><textarea name="reorder_remind_msg" rows="2" maxlength="600">{{ $S['reorder_remind_msg'] }}</textarea><div class="tiny muted">{name} {product} {days} {business} · Uses orders in Pilot and invoices in Accounts.</div></div></div>
            </div>
            <div class="as-block">
                <label class="switch"><input type="checkbox" name="season_remind_on" value="1" @checked($S['season_remind_on'] === '1')><i></i> <b>Season reminders</b> to past buyers when a product's season starts (Kharif, Rabi…)</label>
                <div class="fields"><div class="full"><label class="f">What to say</label><textarea name="season_remind_msg" rows="2" maxlength="600">{{ $S['season_remind_msg'] }}</textarea><div class="tiny muted">{name} {product} {business} · With an AI key, the AI rewrites it in the customer's style.</div></div></div>
            </div>
            <div class="as-block">
                <label class="switch"><input type="checkbox" name="digest_on" value="1" @checked($S['digest_on'] === '1')><i></i> <b>Evening summary to me</b> on WhatsApp</label>
                <div class="fields"><div><label class="f">At</label><select name="digest_hour">@foreach (range(17, 23) as $h)<option value="{{ $h }}" @selected((int) $S['digest_hour'] === $h)>{{ $h > 12 ? $h - 12 : $h }}:00 PM</option>@endforeach</select></div>
                <div class="tiny muted" style="align-self:end">Goes to your own number(s) in Settings → Security{{ trim((string) $S['owner_phones']) === '' ? ' — none set yet' : '' }}.</div></div>
            </div>
            <div class="row" style="justify-content:flex-end"><button class="btn primary">Save</button></div>
        </form>
        @foreach ($names as $trigger => [$title, $when])
            <div class="card">
                <div class="card-h"><span class="ico"><x-icon name="followup" /></span><div><h2>{{ $title }}</h2><div class="tiny muted">Timing counts {{ $when }}</div></div></div>
                @forelse (($rules[$trigger] ?? collect()) as $r)
                    <div class="row" style="align-items:flex-start;padding:12px 0;border-top:1px solid var(--line)">
                        <span class="chip {{ $r->is_active ? 'mint' : '' }}">Step {{ $r->step }}</span>
                        <div class="grow"><div class="small muted">{{ $human($r->delay_minutes) }}</div><p style="white-space:pre-wrap">{{ $r->message }}</p></div>
                        <button class="btn sm icon" data-open="dlg-rule" data-title="Edit follow-up step" data-fill="{{ json_encode($r->only(['id', 'trigger', 'step', 'delay_minutes', 'message']) + ['is_active' => (int) $r->is_active]) }}"><x-icon name="edit" /></button>
                        <form method="post" action="{{ route('followups.delete', $r) }}" data-confirm="Remove this step?">@csrf @method('delete')<button class="btn sm icon danger"><x-icon name="trash" /></button></form>
                    </div>
                @empty
                    <p class="small muted">No steps. Nothing is sent for this situation.</p>
                @endforelse
            </div>
        @endforeach
    </div>

    <div class="stack" style="gap:16px">
        <div class="card">
            <div class="card-h"><h2>Coming up</h2><span class="chip right">{{ $due->count() }}</span></div>
            <div class="feed">
                @forelse ($due as $lead)
                    <div class="it"><div class="grow"><p><b>{{ $lead->contact->name ?: '+'.$lead->contact->phone }}</b> · follow-up #{{ $lead->followup_step + 1 }}</p><div class="tiny muted">{{ $lead->next_followup_at->isPast() ? 'due now' : $lead->next_followup_at->diffForHumans() }}</div></div></div>
                @empty
                    <div class="empty">No follow-ups scheduled.</div>
                @endforelse
            </div>
        </div>
        <div class="card">
            <h2>Good to know</h2>
            <ul class="small muted" style="padding-left:18px;margin:10px 0 0;display:grid;gap:8px">
                <li>Follow-ups go out only between {{ \App\Pilot\Settings::get('work_start') }} and {{ \App\Pilot\Settings::get('work_end') }}, at most {{ \App\Pilot\Settings::get('daily_followup_cap') }} a day.</li>
                <li>They stop the moment the customer replies, buys, says no, or you take over the chat.</li>
                <li>Use {name}, {product}, {order} and {amount} in messages. With an AI service connected, Meera rewrites each message for that customer and language.</li>
            </ul>
        </div>
    </div>
</div>

<dialog id="dlg-rule">
    <form method="post" action="{{ route('followups.save') }}">
        @csrf
        <input type="hidden" name="id">
        <div class="dh"><h2 data-title="Follow-up step">Follow-up step</h2><button type="button" class="btn icon right" data-close><x-icon name="x" /></button></div>
        <div class="db fields">
            <div class="full"><label class="f">When</label><select name="trigger">@foreach ($names as $k => [$t])<option value="{{ $k }}">{{ $t }}</option>@endforeach</select></div>
            <div><label class="f">Step number</label><input type="number" name="step" min="1" max="9" required></div>
            <div><label class="f">Wait (minutes)</label><input type="number" name="delay_minutes" min="0" required><div class="hint">60 = 1 hour, 1440 = 1 day</div></div>
            <div class="full"><label class="f">Message</label><textarea name="message" required style="min-height:120px"></textarea></div>
            <div class="full"><label class="switch"><input type="checkbox" name="is_active" value="1" checked><i></i> Active</label></div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Save step</button></div>
    </form>
</dialog>
@endsection

@push('head')
<style>.as-block{padding-top:12px;border-top:1px solid var(--line);display:flex;flex-direction:column;gap:10px}.as-block .switch{font-size:13.5px}</style>
@endpush
