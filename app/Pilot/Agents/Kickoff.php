<?php

namespace App\Pilot\Agents;

use App\Models\Agent;
use App\Models\Channel;
use App\Models\Conversation;
use App\Models\FollowupRule;
use App\Models\Lead;
use App\Pilot\Actions\Actions;
use App\Pilot\Ai\LlmClient;
use App\Pilot\Ai\Style;
use App\Pilot\Log;
use App\Pilot\Settings;
use App\Pilot\WhatsApp\Outbox;
use Illuminate\Support\Facades\Cache;

/**
 * "Start AI" on chosen leads (pipeline bulk action): an AI employee picks up each chat and writes the next message,
 * reading the whole conversation first and working towards the goal the owner gave. One lead at a time, spaced out,
 * only in working hours, so the WhatsApp number stays safe. A lead waiting for this carries memory.kickoff.
 */
class Kickoff
{
    /** Queues the leads. Returns how many were queued. */
    public static function queue(iterable $leads, array $opt, ?string $by = null): int
    {
        $n = 0;
        foreach ($leads as $lead) {
            if (! $lead->contact || $lead->contact->opted_out || $lead->contact->blocked_at) {
                continue;
            }
            $mem = (array) $lead->memory;
            unset($mem['human_since']);
            $mem['kickoff'] = ['goal' => mb_substr(trim((string) ($opt['goal'] ?? '')), 0, 400), 'channel_id' => $opt['channel_id'] ?? null,
                'gap' => max(60, min(1800, (int) ($opt['gap'] ?? 180))), 'by' => $by, 'at' => now()->toIso8601String()];
            $lead->memory = $mem;
            $lead->mode = 'ai';
            $lead->handoff_reason = null;
            if (! empty($opt['agent_id'])) {
                $lead->assigned_agent_id = (int) $opt['agent_id'];
            }
            $lead->save();
            $n++;
        }

        return $n;
    }

    /** Leads still waiting for their AI message. */
    public static function waiting(): int
    {
        return Lead::where('mode', 'ai')->where('memory', 'like', '%"kickoff":%')->count();
    }

    /** Engine round: at most one lead per call, spaced by the gap the owner chose. */
    public function run(): int
    {
        if (Settings::get('ai_replies', '1') !== '1' || ! Settings::withinWorkHours()) {
            return 0;
        }
        $lead = Lead::where('mode', 'ai')->where('memory', 'like', '%"kickoff":%')->with('contact')->orderBy('updated_at')->first();
        if (! $lead) {
            return 0;
        }
        $k = (array) (((array) $lead->memory)['kickoff'] ?? []);
        $last = (int) Cache::get('pilot-kickoff-last', 0);
        if ($last && time() - $last < (int) ($k['gap'] ?? 180)) {
            return 0;
        }
        try {
            return $this->one($lead, $k) ? 1 : 0;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[Pilot] start AI failed: '.$e->getMessage());
            $this->done($lead, 'Could not start: '.$e->getMessage());

            return 0;
        }
    }

    private function one(Lead $lead, array $k): bool
    {
        $contact = $lead->contact;
        if (! $contact || $contact->opted_out || $contact->blocked_at || ! $contact->phone) {
            $this->done($lead, 'Skipped: no number or opted out');

            return false;
        }
        $conv = Conversation::where('lead_id', $lead->id)->orderByDesc('last_message_at')->first()
            ?? Conversation::where('contact_id', $contact->id)->orderByDesc('last_message_at')->first();
        if (! $conv) {
            $channel = ! empty($k['channel_id']) ? Channel::find($k['channel_id']) : null;
            $channel ??= Channel::where('is_active', true)->orderByRaw("status = 'connected' desc")->orderBy('id')->first();
            if (! $channel) {
                return false;   // waits until a number is connected
            }
            $conv = Actions::conversationFor($lead, $channel);
        } elseif ($conv->lead_id !== $lead->id) {
            $conv->update(['lead_id' => $lead->id]);
        }
        $ch = $conv->channel;
        if (! $ch || ! $ch->is_active || ($ch->driver === 'walite' && $ch->status !== 'connected')) {
            return false;       // number offline: try again later
        }

        $recent = $conv->messages()->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'failed'))->orderByDesc('id')->limit(40)->get()->reverse()->values();
        // The customer wrote last: the normal reply desk answers it (it reads the goal from the lead's memory too).
        if ($recent->isNotEmpty() && $recent->last()->direction === 'in') {
            $conv->update(['reply_due_at' => now()]);
            $this->done($lead, null);
            Cache::put('pilot-kickoff-last', time(), 3600);

            return true;
        }

        $agent = $lead->assigned_agent_id ? Agent::find($lead->assigned_agent_id) : null;
        $text = $this->write($lead, $recent, $k, $agent);
        if ($text === '') {
            $this->done($lead, 'Could not write the message');

            return false;
        }
        Outbox::queue($conv, $text, 'ai', $agent);
        $first = FollowupRule::where('trigger', 'no_reply')->where('is_active', true)->orderBy('step')->first();
        $lead->update(['last_outbound_at' => now(), 'followup_step' => 0, 'next_followup_at' => $first ? now()->addMinutes(max($first->delay_minutes, 24 * 60)) : null]);
        $this->done($lead, null);
        Cache::put('pilot-kickoff-last', time(), 3600);
        Log::add($agent, 'outreach', ($agent?->name ?? 'The AI').' picked up the chat with '.($contact->name ?: '+'.$contact->phone).($k['goal'] ? ' ('.mb_substr($k['goal'], 0, 60).')' : ''), $lead->id);

        return true;
    }

    private function write(Lead $lead, $recent, array $k, ?Agent $agent): string
    {
        $contact = $lead->contact;
        $first = trim(explode(' ', trim((string) $contact->name))[0] ?? '');
        $goal = trim((string) ($k['goal'] ?? '')) ?: 'continue the conversation and move it one step closer to an order';
        if (LlmClient::provider() !== 'local') {
            try {
                $biz = trim(Settings::get('business_name').'. '.Settings::get('business_about'));
                $who = $agent?->name ?: 'a salesperson';
                $system = "You are {$who}, a salesperson at this business: {$biz}\n\n".Style::CUSTOMER
                    ."\n\nYou are picking up this WhatsApp chat now and sending the next message yourself (the customer has not written since our last message, or we never wrote).\n"
                    ."- Read the whole chat first. Carry on from where it stands; never repeat what was already said, never re-introduce yourself if we already spoke.\n"
                    ."- If we never spoke: say who you are and why you are writing, in one or two short lines.\n"
                    ."- At most 45 words. One clear, easy question at the end. No links. No pressure. Same language as the chat (or English/Hinglish if none).\n"
                    .'- Reply with the message text only.';
                $hist = $recent->map(fn ($m) => ($m->direction === 'in' ? 'Customer: ' : 'Us: ').mb_substr((string) $m->forAi(), 0, 400))->implode("\n");
                $prompt = "Goal from the owner: {$goal}\n\nCustomer: ".($contact->name ?: 'unknown name').($contact->city ? ", {$contact->city}" : '')
                    ."\nStage: {$lead->stage}".($lead->interest ? "\nInterested in: {$lead->interest}" : '').($lead->summary ? "\nNotes: {$lead->summary}" : '')
                    ."\n\nThe chat so far:\n".($hist !== '' ? $hist : '(no messages yet)');
                $text = Style::clean(trim(app(LlmClient::class)->complete($system, [['role' => 'user', 'content' => $prompt]], 300), " \n\"'"));
                if ($text !== '') {
                    return mb_substr($text, 0, 700);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::info('[Pilot] start AI message fell back to a simple one: '.$e->getMessage());
            }
        }
        $hi = 'Hello'.($first !== '' && ! preg_match('/\d/', $first) ? ' '.$first : '').',';

        return $recent->isEmpty()
            ? $hi.' this is '.($agent?->name ?: 'the team').' from '.(Settings::get('business_name') ?: 'our company').'. Can I share our product list with you?'
            : $hi.' just checking in. Is there anything I can help you with today?';
    }

    private function done(Lead $lead, ?string $error): void
    {
        $mem = (array) $lead->fresh()->memory;
        unset($mem['kickoff']);
        if ($error) {
            $mem['kickoff_error'] = $error;
        } else {
            unset($mem['kickoff_error']);
        }
        $lead->memory = $mem;
        $lead->save();
    }
}
