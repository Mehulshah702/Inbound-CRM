<?php

namespace App\Pilot\Agents;

use App\Models\Activity;
use App\Models\Conversation;
use App\Models\FollowupRule;
use App\Models\Lead;
use App\Models\Order;
use App\Pilot\Ai\Brain;
use App\Pilot\Log;
use App\Pilot\Settings;
use App\Pilot\Team;
use App\Pilot\WhatsApp\Outbox;

/** Follow-up specialist: silent leads, pending payments, review requests and reorder reminders. */
class Followups
{
    public function __construct(private Brain $brain)
    {
    }

    public function run(): int
    {
        $agent = Team::get('followup');
        if (Settings::get('ai_replies', '1') !== '1' || ! $agent?->enabled || ! Settings::withinWorkHours()) {   // AI replies switched off
            return 0;
        }
        $left = Settings::int('daily_followup_cap') - Activity::where('type', 'followup')->where('created_at', '>=', today())->count();
        $sent = 0;

        // 1. Leads that went quiet.
        foreach (Lead::where('next_followup_at', '<=', now())->where('mode', 'ai')->whereNotIn('stage', ['won', 'lost'])->with('contact')->limit(25)->get() as $lead) {
            if ($sent >= $left) {
                break;
            }
            $rule = FollowupRule::where('trigger', 'no_reply')->where('is_active', true)->where('step', '>', $lead->followup_step)->orderBy('step')->first();
            $conversation = Conversation::where('lead_id', $lead->id)->first();
            if (! $rule || ! $conversation || $lead->contact->opted_out) {
                $lead->update(['next_followup_at' => null]);

                continue;
            }
            $this->send($conversation, $lead, $rule, $agent);
            $next = FollowupRule::where('trigger', 'no_reply')->where('is_active', true)->where('step', '>', $rule->step)->orderBy('step')->first();
            $lead->update([
                'followup_step' => $rule->step,
                'next_followup_at' => $next ? now()->addMinutes($next->delay_minutes) : null,
                'temperature' => $next ? $lead->temperature : 'cold',
            ]);
            if (! $next) {
                Log::add($agent, 'followup_end', 'Finished the follow-up sequence for '.($lead->contact->name ?: $lead->contact->phone).' with no reply. Marked cold.', $lead->id);
            }
            $sent++;
        }

        // 2. Orders waiting for payment.
        foreach (Order::where('status', 'awaiting_payment')->with('lead.contact')->limit(25)->get() as $order) {
            $rule = FollowupRule::where('trigger', 'payment_pending')->where('is_active', true)->where('step', $order->payment_reminders + 1)->first();
            if ($sent < $left && $rule && $order->created_at->copy()->addMinutes($rule->delay_minutes)->isPast() && $this->orderMessage($order, $rule, $agent)) {
                $order->increment('payment_reminders');
                $sent++;
            }
        }

        // 3. Review request and 4. reorder reminder after delivery.
        foreach ([['review', 'review_asked_at', Settings::int('review_after_days')], ['reorder', 'reorder_asked_at', Settings::int('reorder_after_days')]] as [$trigger, $column, $days]) {
            $rule = FollowupRule::where('trigger', $trigger)->where('is_active', true)->orderBy('step')->first();
            if (! $rule) {
                continue;
            }
            foreach (Order::where('status', 'delivered')->whereNull($column)->where('delivered_at', '<=', now()->subDays($days))->with('lead.contact')->limit(25)->get() as $order) {
                if ($sent < $left && $this->orderMessage($order, $rule, $agent)) {
                    $sent++;
                }
                $order->update([$column => now()]);
            }
        }

        return $sent;
    }

    private function send(Conversation $conversation, ?Lead $lead, FollowupRule $rule, $agent, ?Order $order = null): void
    {
        $contact = $conversation->contact;
        $text = $this->brain->write('followup', [
            'role' => 'follow-up specialist',
            'name' => $contact->name ? explode(' ', $contact->name)[0] : '',
            'language' => $contact->language ?: 'English',
            'hint' => $rule->message,
            'template' => $rule->message,
            'summary' => $lead?->summary ?: 'no notes',
            'product' => $lead?->interest ?: ($order?->items->first()?->name ?? ''),
        ]);
        if ($order) {
            $text = str_replace(['{order}', '{amount}'], [$order->number, '₹'.\App\Pilot\Orders::money($order->total)], $text);
        }
        Outbox::queue($conversation, $text, 'ai', $agent);
        Log::add($agent, 'followup', ucfirst(str_replace('_', ' ', $rule->trigger))." follow-up #{$rule->step} sent to ".($contact->name ?: $contact->phone), $lead?->id);
    }

    private function orderMessage(Order $order, FollowupRule $rule, $agent): bool
    {
        $conversation = Conversation::where('contact_id', $order->contact_id)->latest('last_message_at')->first();
        if (! $conversation || $conversation->contact->opted_out) {
            return false;
        }
        $this->send($conversation, $order->lead, $rule, $agent, $order);

        return true;
    }
}
