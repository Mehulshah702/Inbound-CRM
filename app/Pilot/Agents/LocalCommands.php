<?php

namespace App\Pilot\Agents;

use App\Models\Task;
use App\Pilot\Actions\Actions;

/**
 * Without an AI key, plain instructions that are explicit enough still get done:
 *   "Create lead Ramesh 9876543210"            → creates the lead
 *   "Send 'Namaste, ...' to 9876543210"         → creates the lead if needed and sends that exact text
 * Anything else needs an AI service.
 */
class LocalCommands
{
    public static function try(Task $task): ?array
    {
        $text = trim($task->title.' '.$task->details);

        // "Follow up on Monday" about a chat (tasks given from the chat screen carry the lead id).
        if (preg_match('/follow[ -]?up|remind|call (him|her|them) back/i', $task->title) && preg_match('/lead id (\d+)/i', (string) $task->details, $lid)) {
            preg_match('/\b(?:on|in|at|by)\s+((?:next\s+)?(?:mon|tues|wednes|thurs|fri|satur|sun)day(?:\s+\d{1,2}\s*(?:am|pm))?|tomorrow(?:\s+\d{1,2}\s*(?:am|pm))?|\d+\s+(?:minute|hour|day|week)s?|\d{4}-\d{2}-\d{2}(?:\s+\d{1,2}:\d{2})?)/i', $task->title, $w);
            $when = $w[1] ?? 'tomorrow 11am';
            if (preg_match('/^\d+\s+(minute|hour|day|week)s?$/i', $when)) {
                $when = 'in '.$when;
            } elseif (preg_match('/day$/i', $when)) {
                $when .= ' 11am';
            }
            $acts = new Actions($task->agent, $task, 'owner');
            $r = $acts->run('schedule_followup', ['lead_id' => (int) $lid[1], 'when' => $when, 'note' => $task->title]);

            return ['text' => isset($r['error']) ? 'Could not set the follow-up: '.$r['error'] : 'Follow-up set for '.$r['scheduled_for'].'. The follow-up rules will message them then if they have not replied.', 'sources' => [], 'web' => false, 'kind' => 'result'];
        }

        preg_match_all('/(?<!\d)(?:\+?91[\s-]?)?[6-9]\d{4}[\s-]?\d{5}(?!\d)/', $text, $m);
        $phones = array_values(array_unique(array_map(fn ($p) => preg_replace('/\D+/', '', $p), $m[0])));
        $wantsLead = (bool) preg_match('/\b(create|add|make|new|save)\b/i', $text);
        preg_match('/["“\'‘](.{3,1000}?)["”\'’]/su', $text, $q);
        $message = $q[1] ?? null;
        $wantsSend = (bool) preg_match('/\b(send|message|whatsapp|bhejo)\b/i', $text);
        if (! $phones || (! $wantsLead && ! ($wantsSend && $message))) {
            return null;
        }

        $acts = new Actions($task->agent, $task, in_array($task->source, ['owner', 'owner_wa'], true) ? 'owner' : 'agent');
        $rows = [];
        foreach ($phones as $phone) {
            // A name written just before the number: "Ramesh 9876543210"
            preg_match('/([A-Z][\p{L}.]+(?:\s[A-Z][\p{L}.]+){0,2})\s*[,:-]?\s*(?:\+?91[\s-]?)?'.preg_quote(substr($phone, -10, 5), '/').'/u', $text, $n);
            $lead = $acts->run('create_lead', ['phone' => $phone, 'name' => $n[1] ?? null]);
            $sent = $wantsSend && $message && empty($lead['error']) ? $acts->run('send_whatsapp', ['lead_id' => $lead['lead_id'], 'message' => $message]) : null;
            $rows[] = '| '.($lead['name'] ?? '–').' | '.$phone.' | '.(isset($lead['error']) ? $lead['error'] : (! empty($lead['already_existed']) ? 'Lead already existed' : 'Lead created'))
                .($sent ? '; '.(! empty($sent['sent']) ? 'message sent' : (! empty($sent['waiting_for_approval']) ? 'message waiting for your approval' : 'message not sent: '.($sent['error'] ?? ''))) : '').' |';
        }

        return ['text' => 'Done in rule-based mode (no AI key): '.count($phones).' number'.(count($phones) > 1 ? 's' : '')." handled.\n\n| Name | Phone | What happened |\n|---|---|---|\n".implode("\n", $rows), 'sources' => [], 'web' => false, 'kind' => 'result'];
    }
}
