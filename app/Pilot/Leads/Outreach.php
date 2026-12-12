<?php

namespace App\Pilot\Leads;

use App\Models\Agent;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\FollowupRule;
use App\Models\Lead;
use App\Models\Prospect;
use App\Models\ProspectList;
use App\Pilot\Actions\Actions;
use App\Pilot\Ai\LlmClient;
use App\Pilot\Ai\Style;
use App\Pilot\Log;
use App\Pilot\Settings;
use App\Pilot\WhatsApp\GatewayClient;
use App\Pilot\WhatsApp\Inbound;
use App\Pilot\WhatsApp\Outbox;

/**
 * Starts sales conversations with a lead list, slowly and safely:
 * one first message every few minutes, within work hours, up to the list's daily limit.
 * Each lead becomes a contact + a lead in the Sales pipeline, so the AI employee picks up the replies.
 * Nothing goes out while "AI replies" is switched off.
 */
class Outreach
{
    public const DEFAULT_TEMPLATE = "Namaste {name} ji, I'm {agent} from {business}. We supply {about} to businesses like {company}{in_city}. Can I share our product list and dealer prices?";

    /** Sends at most one first message per sending list, when its gap has passed. Called from the engine tick. */
    public static function run(): int
    {
        if (Settings::get('ai_replies', '1') !== '1' || ! Settings::withinWorkHours()) {
            return 0;
        }
        $sent = 0;
        foreach (ProspectList::where('outreach', 'sending')->get() as $list) {
            try {
                $sent += self::step($list);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('[Pilot] outreach failed: '.$e->getMessage());
            }
        }

        return $sent;
    }

    public static function step(ProspectList $list): int
    {
        $channel = $list->channel;
        if (! $channel || ! $channel->is_active || ($channel->driver === 'walite' && $channel->status !== 'connected')) {
            return 0;   // waits until the number is connected again
        }
        $today = $list->prospects()->where('sent_at', '>=', today())->count();
        if ($today >= max(1, (int) $list->per_day)) {
            return 0;
        }
        $last = $list->prospects()->whereNotNull('sent_at')->max('sent_at');
        if ($last && now()->lt(\Carbon\Carbon::parse($last)->addSeconds(self::gapSeconds($list)))) {
            return 0;
        }
        // A lead that can't be messaged (not on WhatsApp, already in your chats, no number) is skipped and the next one
        // is tried in the same round, so one bad number never holds the list up.
        for ($try = 0; $try < 6; $try++) {
            $p = $list->prospects()->where('status', 'queued')->orderByDesc('fit')->orderBy('id')->first();
            if (! $p) {
                $list->update(['outreach' => 'done']);
                Log::add($list->agent, 'outreach', "Finished starting conversations with \"{$list->name}\"");

                return 0;
            }
            if (self::sendOne($list, $p, $channel)) {
                return 1;
            }
        }

        return 0;
    }

    /** Why a sending list is (or isn't) moving right now, in plain words, plus when the next message goes. */
    public static function waiting(ProspectList $list): array
    {
        $queued = $list->prospects()->where('status', 'queued')->count();
        if ($list->outreach !== 'sending' || ! $queued) {
            return ['text' => null, 'next' => null, 'queued' => $queued];
        }
        $ch = $list->channel;
        if (Settings::get('ai_replies', '1') !== '1') {
            return ['text' => 'Waiting: AI replies are switched off (top bar).', 'next' => null, 'queued' => $queued];
        }
        if (! $ch || ! $ch->is_active || ($ch->driver === 'walite' && $ch->status !== 'connected')) {
            return ['text' => 'Waiting: the WhatsApp number is not connected.', 'next' => null, 'queued' => $queued];
        }
        if (! Settings::withinWorkHours()) {
            return ['text' => 'Waiting for working hours ('.Settings::get('work_start').'–'.Settings::get('work_end').').', 'next' => Settings::nextWorkStart()->toIso8601String(), 'queued' => $queued];
        }
        if ($list->prospects()->where('sent_at', '>=', today())->count() >= max(1, (int) $list->per_day)) {
            return ['text' => "Today's limit of {$list->per_day} is done. More tomorrow.", 'next' => null, 'queued' => $queued];
        }
        $last = $list->prospects()->whereNotNull('sent_at')->max('sent_at');
        $next = $last ? \Carbon\Carbon::parse($last)->addSeconds(self::gapSeconds($list) - 45) : now();

        return ['text' => $next->isFuture() ? 'Next message around '.$next->format('g:i A').' (spaced out so the number stays safe).' : 'Sending the next message now.', 'next' => $next->toIso8601String(), 'queued' => $queued];
    }

    /** Minutes between first messages: spreads the daily limit over the working day, never faster than every 3 minutes. */
    public static function gapSeconds(ProspectList $list): int
    {
        $mins = fn ($t) => (int) explode(':', (string) $t.':0')[0] * 60 + (int) (explode(':', (string) $t.':0')[1] ?? 0);
        $minutes = max(60, $mins(Settings::get('work_start', '09:00')) < $mins(Settings::get('work_end', '21:00')) ? $mins(Settings::get('work_end', '21:00')) - $mins(Settings::get('work_start', '09:00')) : 600);
        $gap = (int) floor($minutes * 60 / max(1, (int) $list->per_day) * 0.6);

        return max(180, min(1800, $gap)) + random_int(0, 90);
    }

    public static function sendOne(ProspectList $list, Prospect $p, Channel $channel): bool
    {
        if (! $p->phone) {
            $p->update(['status' => 'skipped', 'error' => 'No phone number']);

            return false;
        }
        if ($channel->driver === 'walite' && $p->wa === 'unknown') {
            $has = app(GatewayClient::class)->hasWhatsApp($channel->session_key, $p->phone);
            if ($has !== null) {
                $p->update(['wa' => $has ? 'yes' : 'no']);
            }
        }
        if ($p->wa === 'no') {
            $p->update(['status' => 'skipped', 'error' => 'Not on WhatsApp']);

            return false;
        }
        $key = Inbound::phoneKey($p->phone);
        $contact = Contact::where('phone_key', $key)->first();
        if ($contact && $list->skip_existing) {
            // Already a customer or lead: we never cold-message people we already talk to.
            $hasChat = \App\Models\Conversation::where('contact_id', $contact->id)->whereHas('messages')->exists();
            if ($hasChat) {
                $p->update(['status' => 'existing', 'contact_id' => $contact->id, 'error' => 'Already in your chats']);

                return false;
            }
        }
        if ($contact?->opted_out || $contact?->blocked_at) {
            $p->update(['status' => 'skipped', 'contact_id' => $contact->id, 'error' => 'Opted out of messages']);

            return false;
        }

        $contact ??= Contact::create(['phone' => $p->phone, 'phone_key' => $key, 'name' => $p->name ?: $p->company, 'city' => $p->city]);
        $contact->update(array_filter(['name' => $contact->name ?: ($p->name ?: $p->company), 'city' => $contact->city ?: $p->city]));

        $lead = Lead::where('contact_id', $contact->id)->whereNotIn('stage', ['won', 'lost'])->latest('id')->first();
        $agent = $list->agent;
        if (! $lead) {
            $lead = Lead::create([
                'contact_id' => $contact->id, 'source' => 'leadfinder', 'stage' => 'new', 'mode' => 'ai', 'temperature' => ($p->fit ?? 50) >= 70 ? 'warm' : 'cold',
                'score' => max(10, min(60, (int) ($p->fit ?? 30))), 'followup_step' => 0, 'memory' => [],
                'interest' => $list->goal ? mb_substr($list->goal, 0, 180) : null,
                'notes' => trim('From lead list "'.$list->name.'"'.($p->company ? "\nBusiness: {$p->company}" : '').($p->category ? "\nType: {$p->category}" : '')
                    .($p->fit_reason ? "\nWhy a fit: {$p->fit_reason}" : '').($p->source_url ? "\nFound at: {$p->source_url}" : '').($p->notes ? "\n{$p->notes}" : '')),
                'assigned_agent_id' => $agent?->id,
            ]);
        }

        $text = trim($p->message ?: self::compose($list, $p));
        if ($text === '') {
            $p->update(['status' => 'failed', 'error' => 'Could not write the message']);

            return false;
        }
        $conversation = Actions::conversationFor($lead, $channel);
        Outbox::queue($conversation, $text, 'ai', $agent);

        $first = FollowupRule::where('trigger', 'no_reply')->where('is_active', true)->orderBy('step')->first();
        $lead->update(['last_outbound_at' => now(), 'followup_step' => 0, 'next_followup_at' => $first ? now()->addMinutes(max($first->delay_minutes, 24 * 60)) : null]);
        $p->update(['status' => 'contacted', 'sent_at' => now(), 'message' => $text, 'contact_id' => $contact->id, 'lead_id' => $lead->id, 'error' => null]);
        Log::add($agent, 'outreach', 'Started a conversation with '.($p->label()).' (lead list "'.$list->name.'")', $lead->id);

        return true;
    }

    /** The first message for one lead: AI-written for that business, or the template with its blanks filled in. */
    public static function compose(ProspectList $list, Prospect $p): string
    {
        if ($list->message_mode === 'ai' && LlmClient::provider() !== 'local') {
            try {
                $text = self::aiMessage($list, $p);
                if ($text !== '') {
                    return $text;
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::info('[Pilot] outreach AI message fell back to template: '.$e->getMessage());
            }
        }

        return self::fill($list->template ?: self::DEFAULT_TEMPLATE, $list, $p);
    }

    public static function fill(string $template, ProspectList $list, Prospect $p): string
    {
        $first = trim(explode(' ', trim((string) ($p->name ?: '')))[0] ?? '');
        $about = trim(mb_substr((string) Settings::get('business_about', ''), 0, 80)) ?: 'quality products';
        $map = [
            '{name}' => $first !== '' ? $first : ($p->company ?: 'Sir'),
            '{company}' => $p->company ?: 'yours',
            '{city}' => $p->city ?: '',
            '{in_city}' => $p->city ? ' in '.$p->city : '',
            '{agent}' => $list->agent?->name ?: 'the team',
            '{business}' => Settings::get('business_name') ?: 'our company',
            '{about}' => $about,
            '{category}' => $p->category ?: '',
            '{goal}' => trim((string) $list->goal),
        ];
        $text = strtr($template, $map);

        return trim(preg_replace(['/ {2,}/', '/\s+([,.?!])/'], [' ', '$1'], $text));
    }

    private static function aiMessage(ProspectList $list, Prospect $p): string
    {
        $biz = trim(Settings::get('business_name').'. '.Settings::get('business_about'));
        $who = $list->agent?->name ?: 'a salesperson';
        $system = "You are {$who}, a salesperson at this business: {$biz}\n\n".Style::CUSTOMER
            ."\n\nTHIS IS THE FIRST MESSAGE to a business that has never talked to us (a cold WhatsApp message). Rules for it:\n"
            ."- At most 45 words, one or two short lines. Say who you are and why you are writing to *them* in particular (their trade, city or what they sell).\n"
            ."- One clear, easy question at the end that they can answer in a word (e.g. whether you can share the price list).\n"
            ."- No links, no prices unless the goal asks, no pressure, no fake familiarity, never claim you spoke before.\n"
            ."- Use the language that suits the city (English or Hinglish is safe in India). Reply with the message text only.";
        $lead = array_filter(['contact person' => $p->name, 'business' => $p->company, 'type' => $p->category, 'city' => $p->city, 'notes' => mb_substr((string) $p->notes, 0, 300), 'why a fit' => $p->fit_reason]);
        $prompt = 'Goal of this outreach: '.($list->goal ?: 'start a conversation and offer our product list').
            ($list->template ? "\nThe owner's sample message (follow its offer and tone, but tailor it): ".$list->template : '').
            "\n\nThe lead:\n".collect($lead)->map(fn ($v, $k) => "{$k}: {$v}")->implode("\n");
        $text = app(LlmClient::class)->complete($system, [['role' => 'user', 'content' => $prompt]], 300);
        $text = Style::clean(trim($text, " \n\"'"));

        return mb_substr($text, 0, 700);
    }
}
