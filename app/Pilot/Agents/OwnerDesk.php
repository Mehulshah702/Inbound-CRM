<?php

namespace App\Pilot\Agents;

use App\Models\Approval;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Task;
use App\Pilot\Log;
use App\Pilot\Presence;
use App\Pilot\Team;
use App\Pilot\WhatsApp\Outbox;

/** The Director messaging the business WhatsApp from their own phone: the assistant answers like a PA. */
class OwnerDesk
{
    public static function handle(Conversation $conversation, string $text): void
    {
        $conversation->update(['reply_due_at' => null, 'unread_count' => 0]);
        $me = Presence::director();
        $reply = self::answer($text, $me);
        if ($reply !== '') {
            Outbox::queue($conversation, $reply, 'ai', Team::get('reception'), 1);
        }
    }

    public static function answer(string $text, $me): string
    {
        $t = mb_strtolower(trim($text));
        if ($t === '') {
            return '';
        }
        if ($me && ($p = Presence::parse($text))) {
            return $p['state'] === 'away' ? Presence::leave($me, $p['back_at'], $p['note'], 'whatsapp') : Presence::arrive($me, 'whatsapp');
        }
        if (preg_match('/^(status|update|report|summary|today|how is (it|everything|business) going|what\'?s (up|new)|kya (chal raha|haal)|kaisa chal raha)\b/u', $t)) {
            $waiting = Lead::where('mode', 'human')->whereNotIn('stage', ['won', 'lost'])->count();
            $away = $me ? Presence::state($me) : ['away' => false];

            return '📊 Today so far: '.Presence::summary(now()->startOfDay())
                ."\nChats waiting for a person: {$waiting}. Approvals: ".Approval::where('status', 'pending')->count().'.'
                .($away['away'] ? "\nYou are marked away (back {$away['back']}); the AI is covering {$away['covered']} chat(s)." : '');
        }
        if (preg_match('/^(help|menu|\?|commands)$/u', $t)) {
            return "I'm your office assistant. You can write:\n• \"Leaving, back at 5\" or \"Off for the day\"\n• \"I'm back\" / \"Reached office\"\n• \"Status\" for today's numbers\n• Any task, e.g. \"Send the price list to Ramesh 98765 43210\"";
        }
        if (preg_match('/^(ok|okay|thanks|thank you|thx|👍|🙏|done|fine|hmm+)[.!]*$/u', $t)) {
            return '';
        }
        $agent = Team::route($text);
        if (! $agent) {
            return 'No AI employee is on duty to take this. Switch one on under Team.';
        }
        $task = Task::create(['agent_id' => $agent->id, 'title' => mb_substr($text, 0, 200), 'details' => mb_strlen($text) > 200 ? $text : null, 'status' => 'queued', 'source' => 'owner_wa']);
        Log::add($agent, 'task_new', 'New task from you on WhatsApp: '.$task->title);

        return "👍 {$agent->name} ({$agent->title}) is on it. I'll message you here when it's done.";
    }
}
