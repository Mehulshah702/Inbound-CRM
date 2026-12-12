<?php

namespace App\Pilot\Agents;

use App\Models\Conversation;
use App\Models\KbSource;
use App\Models\Lead;
use App\Models\StageRule;
use App\Pilot\Ai\Brain;
use App\Pilot\Ai\Style;
use App\Pilot\Log;
use App\Pilot\Pipeline;
use App\Pilot\Settings;
use App\Pilot\Team;
use App\Pilot\WhatsApp\Outbox;
use Illuminate\Support\Facades\DB;

/**
 * "Automate" on the Sales pipeline: per-stage rules, like Kommo's Salesbot.
 * Each rule runs at most once per lead per visit to the stage (a lead that leaves and comes back can get it again).
 * Messages respect the AI replies switch, work hours, opt-outs and the daily follow-up cap.
 */
class StageRules
{
    public function __construct(private Brain $brain)
    {
    }

    public function run(): int
    {
        $rules = StageRule::where('is_active', true)->get();
        if ($rules->isEmpty()) {
            return 0;
        }
        $done = 0;
        $canMessage = Settings::get('ai_replies', '1') === '1' && Settings::withinWorkHours();
        foreach ($rules as $rule) {
            $messaging = in_array($rule->action, StageRule::MESSAGING, true) || $rule->action === 'notify';
            if ($messaging && ! $canMessage) {
                continue;
            }
            $q = Lead::with('contact')->where('stage', $rule->stage)
                ->where(fn ($w) => $rule->pipeline ? $w->where('pipeline', $rule->pipeline) : $w->whereNull('pipeline')->orWhere('pipeline', '')->orWhere('pipeline', Pipeline::MAIN))
                ->whereNotExists(fn ($x) => $x->from('stage_rule_runs')->whereColumn('stage_rule_runs.lead_id', 'leads.id')->where('stage_rule_runs.stage_rule_id', $rule->id)->whereColumn('stage_rule_runs.created_at', '>=', 'leads.stage_at'));
            if ($messaging) {
                $q->where('stage_at', '>=', $rule->created_at);      // never message everyone already sitting in the stage
            }
            if ($rule->trigger === 'stay' && $rule->days > 0) {
                $q->where('stage_at', '<=', now()->subDays($rule->days));
            } elseif ($rule->trigger === 'quiet' && $rule->days > 0) {
                $q->where('stage_at', '<=', now()->subDays($rule->days))
                    ->where(fn ($w) => $w->whereNull('last_inbound_at')->orWhere('last_inbound_at', '<=', now()->subDays($rule->days)));
            }
            foreach ($q->orderBy('stage_at')->limit(20)->get() as $lead) {
                $ok = $this->apply($rule, $lead);
                DB::table('stage_rule_runs')->insert(['stage_rule_id' => $rule->id, 'lead_id' => $lead->id, 'created_at' => now()]);
                if ($ok) {
                    $rule->increment('runs');
                    $done++;
                }
                if ($done >= 40) {
                    return $done;
                }
            }
        }

        return $done;
    }

    /** Do one rule for one lead. Returns false when it could not (no chat, opted out…). */
    public function apply(StageRule $rule, Lead $lead): bool
    {
        $agent = Team::get('followup') ?? Team::get('sales');
        $who = $lead->contact?->name ?: ('+'.$lead->contact?->phone);
        $label = Pipeline::label($rule->stage, $lead->pipeline);
        $v = (string) $rule->value;
        switch ($rule->action) {
            case 'message':
            case 'ai_message':
            case 'file':
                $conv = $this->chat($lead);
                if (! $conv || $lead->contact?->opted_out) {
                    return false;
                }
                if ($rule->action === 'file') {
                    $file = KbSource::where('type', 'file')->find((int) $v);
                    if (! $file) {
                        return false;
                    }
                    Outbox::queueFile($conv, $file, '', 'ai', $agent);
                } else {
                    $text = $rule->action === 'message' ? $this->fill($v, $lead) : $this->brain->write('followup', [
                        'role' => 'sales assistant', 'name' => $lead->contact?->name ? explode(' ', $lead->contact->name)[0] : '',
                        'language' => $lead->contact?->language ?: 'English', 'hint' => $v, 'template' => $v,
                        'summary' => $lead->summary ?: 'no notes', 'product' => $lead->interest ?: '',
                    ]);
                    Outbox::queue($conv, Style::clean($text), 'ai', $agent);
                }
                $conv->update(['last_message_at' => now()]);
                $lead->update(['last_outbound_at' => now()]);
                Log::add($agent, 'followup', 'Automation on "'.$label.'": '.StageRule::ACTIONS[$rule->action].' to '.$who, $lead->id);

                return true;
            case 'move':
                if (! Pipeline::exists($v, $lead->pipeline) || $v === $lead->stage) {
                    return false;
                }
                $lead->update(['stage' => $v] + ($v === 'won' ? ['won_at' => now()] : []));
                Log::add($agent, 'stage', 'Automation moved '.$who.' from '.$label.' to '.Pipeline::label($v, $lead->pipeline), $lead->id);

                return true;
            case 'temperature':
                $lead->update(['temperature' => in_array($v, ['hot', 'warm', 'cold'], true) ? $v : 'cold']);

                return true;
            case 'tag':
                $tags = array_values(array_unique(array_merge((array) $lead->labels, [mb_substr(trim($v), 0, 30)])));
                $lead->update(['labels' => array_filter($tags)]);

                return true;
            case 'assign':
                $lead->update(['assigned_agent_id' => (int) $v ?: null]);

                return true;
            case 'handoff':
                $lead->update(['mode' => 'human', 'handoff_reason' => 'Automation on "'.$label.'"'] + ((int) $v ? ['assigned_agent_id' => (int) $v] : []));
                Log::add($agent, 'handoff', 'Automation handed '.$who.' to a person ('.$label.')', $lead->id);

                return true;
            case 'followup':
                $lead->update(['next_followup_at' => now()->addDays(max(0, (int) $v))->setTime(10, 0)]);

                return true;
            case 'notify':
                $text = 'Pilot: '.$who.' is in "'.$label.'"'.($lead->interest ? ' — wants '.$lead->interest : '').($lead->value ? ' · ₹'.number_format((float) $lead->value) : '').($v ? "\n".$v : '');

                return \App\Pilot\Presence::tellOwner($text);
        }

        return false;
    }

    private function chat(Lead $lead): ?Conversation
    {
        $conv = Conversation::where('lead_id', $lead->id)->latest('last_message_at')->first();
        if ($conv) {
            return $conv;
        }
        $channel = \App\Pilot\Actions\Actions::sendingChannel($lead->contact);

        return $channel && $lead->contact?->phone ? \App\Pilot\Actions\Actions::conversationFor($lead, $channel) : null;
    }

    private function fill(string $text, Lead $lead): string
    {
        $first = $lead->contact?->name ? explode(' ', $lead->contact->name)[0] : '';

        return trim(str_replace(['{name}', '{product}', '{business}', '{value}'], [$first, $lead->interest ?: 'our products', Settings::get('business_name') ?: '', $lead->value ? '₹'.number_format((float) $lead->value) : ''], $text));
    }
}
