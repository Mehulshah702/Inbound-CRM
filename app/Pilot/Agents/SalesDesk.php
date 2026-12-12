<?php

namespace App\Pilot\Agents;

use App\Models\Approval;
use App\Models\Conversation;
use App\Models\FollowupRule;
use App\Models\Order;
use App\Models\Ticket;
use App\Pilot\Ai\AiBusy;
use App\Pilot\Ai\Brain;
use App\Pilot\Log;
use App\Pilot\Orders;
use App\Pilot\Settings;
use App\Pilot\Team;
use App\Pilot\WhatsApp\Outbox;

/** Reads the customer's latest messages, asks the brain what to do, and carries it out. */
class SalesDesk
{
    public function __construct(private Brain $brain)
    {
    }

    public function respond(Conversation $conversation): void
    {
        $conversation->update(['reply_due_at' => null]);
        // "AI replies" switched off in the top bar: no automatic replies. The due mark is cleared above, so
        // messages that arrive while it is off are not answered late when it is switched back on.
        if (Settings::get('ai_replies', '1') !== '1') {
            return;
        }
        $lead = $conversation->lead;
        $contact = $conversation->contact;
        if (! $lead || ! $contact || $lead->mode !== 'ai' || $contact->opted_out) {
            return;
        }

        $recent = $conversation->messages()->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'failed'))
            ->orderByDesc('id')->limit(60)->get()->reverse()->values();
        $lastOut = $recent->where('direction', 'out')->last();
        $pending = $recent->where('direction', 'in')->filter(fn ($m) => ! $lastOut || $m->id > $lastOut->id);
        if ($pending->isEmpty()) {
            return;
        }
        if ($conversation->contact?->blocked_at) {
            $conversation->update(['reply_due_at' => null]);

            return;
        }
        // Only answer when an AI employee looks after chats (the one the chat is given to, or one with a chat job).
        $own = $lead->assigned_agent_id ? \App\Models\Agent::find($lead->assigned_agent_id) : null;
        if (! ($own && $own->type === 'ai' && $own->enabled) && ! Team::forIntent('general')) {
            return;
        }

        // Photos, documents and voice messages the customer sent are read first, so the reply can talk about them.
        app(\App\Pilot\Ai\MediaReader::class)->prepare($pending);

        $ctx = [
            'text' => $pending->map(fn ($m) => $m->forAi())->implode("\n"),
            'history' => $recent->map(fn ($m) => ['role' => $m->direction === 'in' ? 'user' : 'assistant', 'content' => $m->forAi()])->all(),
            'contact_name' => $contact->name,
            'language' => $contact->language,
            'lead' => $lead->only(['stage', 'score', 'summary', 'temperature', 'interest']),
            'memory' => $lead->memory ?? [],
            'orders' => Order::where('contact_id', $contact->id)->whereNotIn('status', ['cancelled', 'refunded'])->latest('id')->limit(3)
                ->get(['number', 'status', 'payment_status', 'total', 'courier', 'tracking_no'])->toArray(),
            'away' => \App\Pilot\Presence::promptFor($lead),
            'profile' => $lead->profile ?? [],
            'handover' => self::handover($lead, $recent),
        ];
        // Pick the sales skills for this moment (a customer writing again after 3+ days gets a warm welcome back).
        $before = $recent->where('direction', 'in')->filter(fn ($m) => ! $pending->contains('id', $m->id))->last();
        $returning = $before && $before->created_at && $before->created_at->lt(now()->subDays(3));
        $ctx['skills'] = \App\Pilot\Ai\Skills::choose($ctx['text'], $ctx['lead'], (array) $ctx['profile'], $returning);

        // The autopilot answers on the owner's behalf. If the AI service hiccups (a key is set but the internet or
        // the service blipped), wait and try again on the next rounds rather than sending a weak reply. Only after a
        // few tries does it fall back to a safe holding reply and tell the owner, so a blip never looks like silence.
        $triesKey = 'pilot-reply-tries-'.$conversation->id;
        try {
            $d = $this->brain->converse($ctx);
            \Illuminate\Support\Facades\Cache::forget($triesKey);
        } catch (AiBusy $e) {
            $tries = (int) \Illuminate\Support\Facades\Cache::get($triesKey, 0);
            if ($tries < 3) {
                \Illuminate\Support\Facades\Cache::put($triesKey, $tries + 1, now()->addMinutes(20));
                $conversation->update(['reply_due_at' => now()->addSeconds(40 + $tries * 30)]);   // 40s, 70s, 100s

                return;
            }
            // Still cannot reach the AI: send a short holding line from the offline brain and flag it once.
            \Illuminate\Support\Facades\Cache::forget($triesKey);
            $d = $this->brain->offlineConverse($ctx);
            $agent = Team::forIntent($d['intent'] ?? 'other');
            if (! \Illuminate\Support\Facades\Cache::get('pilot-ai-offline-warned')) {
                \Illuminate\Support\Facades\Cache::put('pilot-ai-offline-warned', 1, now()->addMinutes(30));
                \App\Models\DirectorReport::create([
                    'agent_id' => $agent?->id, 'kind' => 'warn',
                    'title' => 'WhatsApp AI could not reach the internet',
                    'summary' => "I couldn't reach the AI service for a customer chat, so I sent a short holding reply and kept them waiting for you. Check this computer's internet, or the AI key in Settings → AI.",
                ]);
            }
            Outbox::queueMany($conversation, $d['replies'], $agent);
            $lead->update(['summary' => $lead->summary ?: 'Waiting: AI could not reach the customer']);

            return;
        }
        $agent = Team::forIntent($d['intent']);
        // A chat given to a particular AI employee is answered by that employee.
        if ($lead->assigned_agent_id && ($own = \App\Models\Agent::find($lead->assigned_agent_id)) && $own->type === 'ai' && $own->enabled) {
            $agent = $own;
        }
        $who = $contact->name ?: $contact->phone;
        $max = Settings::int('max_discount_percent');

        $contact->update(['language' => $d['language'], 'opted_out' => $contact->opted_out || $d['opt_out']]);

        $memory = $d['memory'] ?? [];
        // What the AI understood about this customer is kept for the next reply (and shown on the pipeline).
        if (! empty($d['profile'])) {
            $lead->profile = \App\Pilot\Ai\Skills::merge($lead->profile, $d['profile']);
        }
        $lead->fill([
            'temperature' => $d['temperature'],
            'score' => $d['score'],
            'summary' => $d['summary'] ?: ('Last asked about: '.$d['intent']),
            'interest' => $d['interest'],
        ]);
        if ($d['stage'] && ! in_array($lead->stage, ['won'])) {
            $lead->stage = $d['stage'];
            if ($d['stage'] === 'lost') {
                $lead->lost_reason = $d['intent'] === 'not_interested' ? 'Not interested' : 'Closed by AI';
            }
        }

        if ($d['discount_percent'] && $d['discount_percent'] > $max) {
            Approval::create([
                'agent_id' => $agent?->id, 'type' => 'discount',
                'title' => "{$who} wants {$d['discount_percent']}% discount",
                'details' => "Your limit for AI is {$max}%. Approve to let the AI offer {$d['discount_percent']}% to this customer.",
                'payload' => ['lead_id' => $lead->id, 'conversation_id' => $conversation->id, 'percent' => $d['discount_percent']],
            ]);
            Log::add($agent, 'approval', "Asked your approval: {$d['discount_percent']}% discount for {$who}", $lead->id);
        }

        if ($d['ticket']) {
            Ticket::create([
                'contact_id' => $contact->id, 'lead_id' => $lead->id,
                'category' => $d['ticket']['category'] ?? 'question',
                'subject' => mb_substr((string) $d['ticket']['subject'], 0, 200),
                'details' => $ctx['text'],
                'priority' => ($d['ticket']['category'] ?? '') === 'complaint' ? 'high' : 'normal',
            ]);
            Log::add(Team::get('support'), 'ticket', "Opened a support ticket for {$who}", $lead->id);
        }

        if (! empty($d['payment_claim']) && ($order = Order::where('contact_id', $contact->id)->where('payment_status', 'pending')->where('payment_method', 'upi')->latest('id')->first())) {
            if (! Approval::where('type', 'payment_proof')->where('status', 'pending')->where('payload->order_id', $order->id)->exists()) {
                Approval::create([
                    'agent_id' => Team::get('orders')?->id, 'type' => 'payment_proof',
                    'title' => "{$who} says they paid ₹".Orders::money($order->total)." for {$order->number}",
                    'details' => 'Check your UPI app / bank. Approve to confirm the order and notify the customer.',
                    'payload' => ['order_id' => $order->id],
                ]);
            }
        }

        if ($d['handoff'] && $ctx['away'] !== '') {
            // The person this chat needs is out: the AI stays in the chat, takes the message and passes it on.
            $cover = \App\Pilot\Presence::coverFor($lead);
            $urgent = in_array($d['intent'], ['complaint', 'human'], true) || preg_match('/\b(urgent|asap|emergency|jaldi|turant)\b/iu', $ctx['text']);
            \App\Pilot\Presence::flag($lead, $d['handoff_reason'] ?: 'Wants to talk to '.($cover['name'] ?? 'you'), $urgent ? mb_substr($ctx['text'], 0, 300) : null);
            $awayLine = ($cover['name'] ?? 'Our team').' is out of the office right now and will be back '.\App\Pilot\Presence::backText($cover).'. I have noted your message and passed it on; you will get a reply as soon as they are back.';
            if ($this->brain->mode() === 'local') {
                $d['replies'] = [($contact->name ? 'Thank you '.explode(' ', $contact->name)[0].'. ' : 'Thank you. ').$awayLine];
            } elseif (! preg_match('/\b(out|away|back|bahar|wapas)\b/iu', implode(' ', $d['replies']))) {
                $d['replies'][] = $awayLine;
            }
            $lead->handoff_reason = 'Waiting for '.($cover['name'] ?? 'you').': '.($d['handoff_reason'] ?: 'needs a person');
            Log::add($agent, 'handoff', "Took a message from {$who} for ".($cover['name'] ?? 'you').' (out of office)', $lead->id);
        } elseif ($d['handoff']) {
            $lead->mode = 'human';
            $lead->handoff_reason = $d['handoff_reason'] ?: 'Needs a person';
            $lead->next_followup_at = null;
            $person = \App\Pilot\Team::humanFor((string) $d['intent']);
            $lead->assigned_agent_id = $person?->id;
            $to = $person && ! $person->user?->is_director ? $person->name : 'you';
            Log::add($agent, 'handoff', "Handed {$who} to {$to}: {$lead->handoff_reason}", $lead->id);
        }

        // Something only a person knows: the question goes to "AI asks you", the AI keeps the chat going meanwhile.
        if (! empty($d['ask_owner'])) {
            \App\Pilot\Questions::ask($conversation, $lead, $agent, $d['ask_owner'], $ctx['text'], 'question');
        }
        if ($d['handoff'] && $ctx['away'] === '') {
            $kind = ($d['ticket']['category'] ?? '') === 'complaint' || $d['intent'] === 'complaint' ? 'complaint' : 'handoff';
            \App\Pilot\Questions::ask($conversation, $lead, $agent, $lead->handoff_reason ?: 'Needs a person', $ctx['text'], $kind);
        }

        if (! empty($d['flag'])) {
            // Something the team should know about, without taking the chat away from the AI.
            Log::add($agent, 'note', "{$who}: {$d['flag']}", $lead->id);
        }

        $lead->memory = $memory;
        $lead->save();

        Outbox::queueMany($conversation, $d['replies'], $agent);
        // Files the AI chose to send (brochure, price list, photo), after the text.
        foreach ($d['attachments'] ?? [] as $i => $fileId) {
            if ($file = \App\Models\KbSource::find($fileId)) {
                Outbox::queueFile($conversation, $file, '', 'ai', $agent, count($d['replies']) * 3 + 2 + $i * 2);
                \App\Pilot\Log::add($agent, 'message', 'Sent "'.$file->title.'" to '.($conversation->contact->name ?: $conversation->contact->phone), $conversation->lead_id);
            }
        }

        if (! empty($d['order']['confirmed'])) {
            Orders::createFromChat($lead->fresh(), $conversation, $d['order'], max((int) ($memory['discount'] ?? 0), (int) ($memory['approved_discount'] ?? 0)));
            $lead->refresh();
        }

        // Start the follow-up clock: if the customer goes quiet, the follow-up specialist takes over.
        if (! $d['handoff'] && ! in_array($lead->stage, ['won', 'lost']) && ! $contact->opted_out) {
            $first = FollowupRule::where('trigger', 'no_reply')->where('is_active', true)->orderBy('step')->first();
            $lead->update(['followup_step' => 0, 'next_followup_at' => $first ? now()->addMinutes($first->delay_minutes) : null]);
        }

        if (! $d['handoff']) {
            Log::add($agent, 'reply', "Replied to {$who} ({$d['intent']})", $lead->id);
        }
    }

    /**
     * A person on the team had this chat and gave it back: tell the AI what they said, what they asked it to do,
     * and to carry on the same conversation (no fresh greeting, keep their promises).
     */
    public static function handover(\App\Models\Lead $lead, $recent): string
    {
        $hb = ((array) $lead->memory)['handback'] ?? null;
        $people = $recent->filter(fn ($m) => $m->direction === 'out' && in_array($m->sender, ['human', 'phone'], true));
        if (! $hb && $people->isEmpty()) {
            return '';
        }
        $fresh = $hb && ! empty($hb['at']) && now()->diffInHours(\Carbon\Carbon::parse($hb['at'])) < 72;
        $lines = $people->take(-8)->map(fn ($m) => '- '.($m->created_at?->format('d M H:i') ?? '').': '.mb_substr($m->forAi(), 0, 300))->implode("\n");
        $out = "HAND-OVER (read carefully):\n"
            .($fresh ? ($hb['by'] ?? 'A team member').' from our team was chatting with this customer and has just given the chat back to you.' : 'People from our team also wrote in this chat.')."\n"
            .($lines !== '' ? "What our team wrote (it is part of this same chat; you are continuing it):\n{$lines}\n" : '')
            .($fresh && ! empty($hb['note']) ? 'INSTRUCTION FROM '.mb_strtoupper($hb['by'] ?? 'the team').' FOR YOU (follow it): '.$hb['note']."\n" : '')
            ."- Carry on the same conversation from where it is now. Do not greet again, do not introduce yourself, do not restart the sales pitch.\n"
            ."- Keep every promise our team made (price, discount, delivery date, free item). Never contradict them.\n"
            .'- Do not ask again for anything already answered in the chat.';

        return $out;
    }
}
