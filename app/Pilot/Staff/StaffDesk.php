<?php

namespace App\Pilot\Staff;

use App\Models\Agent;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Lead;
use App\Models\Task;
use App\Pilot\Log;
use App\Pilot\Settings;
use App\Pilot\WhatsApp\Outbox;

/**
 * Office staff on WhatsApp. A chat marked "office staff" belongs to a human employee in a department
 * (Accounts, Sales, Dispatch…): it is kept apart from customer chats, never becomes a lead, gets no AI sales
 * replies or follow-ups, and tasks given to that person are sent to them on WhatsApp. They reply "done"
 * (or "ho gaya", "done 12"…) and the task is marked finished and reported to the Director.
 */
class StaffDesk
{
    /** Departments offered when marking someone as staff; created on first use. */
    public const PRESETS = ['Accounts', 'Sales', 'Dispatch & logistics', 'Purchase', 'Production', 'Marketing', 'Admin & HR', 'Field staff', 'Customer support', 'Quality'];

    private const COLORS = ['#4F8DF7', '#2FB67C', '#F2A23A', '#9B6BF2', '#E5604D', '#1FB5C4', '#D9668C', '#7A8B99'];

    public static function department(?int $id, ?string $name): ?Department
    {
        if ($id && ($d = Department::find($id))) {
            return $d;
        }
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }

        return Department::whereRaw('lower(name) = ?', [mb_strtolower($name)])->first()
            ?? Department::create(['name' => mb_substr($name, 0, 60), 'kind' => 'team', 'color' => self::COLORS[Department::count() % count(self::COLORS)], 'sort' => (int) Department::max('sort') + 1]);
    }

    /** Mark the person behind this chat as office staff. Their open leads leave the pipeline; the chat stays. */
    public static function mark(Contact $contact, string $name, ?Department $dept, string $title, ?Agent $by = null): Agent
    {
        $agent = $contact->staff_agent_id ? Agent::find($contact->staff_agent_id) : null;
        $row = ['name' => mb_substr($name, 0, 60), 'title' => mb_substr($title ?: ($dept?->name ? $dept->name.' team' : 'Staff'), 0, 80), 'department_id' => $dept?->id,
            'phone' => $contact->phone, 'contact_id' => $contact->id, 'type' => 'human', 'enabled' => true];
        if ($agent) {
            $agent->update($row);
        } else {
            $agent = Agent::create($row + ['key' => 'staff-'.$contact->id, 'color' => self::COLORS[$contact->id % count(self::COLORS)], 'autonomy' => 'ask', 'status_text' => 'On WhatsApp',
                'reports_to_id' => Agent::whereHas('user', fn ($u) => $u->where('is_director', true))->value('id')]);
        }
        $contact->update(['staff_agent_id' => $agent->id, 'name' => $agent->name, 'name_source' => 'user']);
        foreach (Lead::where('contact_id', $contact->id)->whereNotIn('stage', ['won', 'lost'])->get() as $lead) {
            Conversation::where('lead_id', $lead->id)->update(['lead_id' => null]);
            $lead->delete();
        }
        Conversation::where('contact_id', $contact->id)->update(['reply_due_at' => null]);
        \App\Pilot\Team::flush();
        Log::add($by, 'team', $agent->name.' added as office staff'.($dept ? ' in '.$dept->name : '').' (WhatsApp +'.$contact->phone.')');

        return $agent;
    }

    /** Not staff after all: the chat goes back to the customer list. The employee stays (switched off) if they had tasks. */
    public static function unmark(Contact $contact): void
    {
        $agent = $contact->staff_agent_id ? Agent::find($contact->staff_agent_id) : null;
        $contact->update(['staff_agent_id' => null]);
        if ($agent) {
            Task::where('agent_id', $agent->id)->exists() ? $agent->update(['enabled' => false, 'contact_id' => null]) : $agent->delete();
        }
        \App\Pilot\Team::flush();
    }

    /** Send a new task to a staff member on WhatsApp (called when the task is created). */
    public static function sendTask(Task $task): void
    {
        $agent = $task->agent;
        if (! $agent || $agent->type !== 'human' || ! $agent->phone || ! $agent->enabled) {
            return;
        }
        $conv = self::chat($agent);
        if (! $conv) {
            return;
        }
        $from = $task->source === 'owner_wa' || ! auth()->user() ? 'the office' : auth()->user()->name;
        $text = ($task->priority === 'urgent' ? '🔴 *URGENT* ' : ($task->priority === 'high' ? '🟠 ' : ''))."📋 *New task* from {$from}\n*{$task->title}*"
            .($task->details ? "\n".mb_substr(trim($task->details), 0, 800) : '')
            .($task->due_at ? "\nBy: ".$task->due_at->format('d M, h:i A') : '')
            ."\n\nReply *done {$task->id}* when it is finished.";
        Outbox::queue($conv, $text, 'human', auth()->user()?->agent);
        $conv->update(['last_message_at' => now(), 'last_preview' => mb_substr('📋 '.$task->title, 0, 250)]);
        $task->updateQuietly(['status' => 'working']);
        Outbox::flush();
        Log::add(auth()->user()?->agent, 'task', 'Sent task "'.$task->title.'" to '.$agent->name.' on WhatsApp');
    }

    /**
     * A message from a staff member. "done", "done 12", "ho gaya", "completed #12" finishes a task (the numbered one,
     * else their oldest open task) and thanks them. Anything else just waits in the Team chats.
     */
    public static function inbound(Conversation $conv, Contact $contact, string $text): void
    {
        $agent = Agent::find($contact->staff_agent_id);
        if (! $agent) {
            return;
        }
        $agent->update(['last_active_at' => now()]);
        $t = mb_strtolower(trim($text));
        if (! preg_match('/^(✅\s*)?(done|completed?|finished|ho\s*gaya|ho\s*gya|hogaya|kar\s*diya|ho\s*chuka|हो\s*गया|થઈ\s*ગયું)\b/u', $t)) {
            return;
        }
        preg_match('/#?\s*(\d{1,7})/', $t, $m);
        $open = Task::where('agent_id', $agent->id)->whereIn('status', ['queued', 'working']);
        $task = ! empty($m[1]) ? (clone $open)->find((int) $m[1]) : null;
        $task ??= (clone $open)->orderBy('id')->first();
        if (! $task) {
            Outbox::queue($conv, 'You have no open task right now. 👍', 'human');
            Outbox::flush();

            return;
        }
        $note = trim(preg_replace('/^(✅\s*)?(done|completed?|finished|ho\s*gaya|ho\s*gya|hogaya|kar\s*diya|ho\s*chuka|हो\s*गया|થઈ\s*ગયું)\s*#?\s*\d*\s*[:,.-]?\s*/iu', '', $text));
        $task->update(['status' => 'done', 'finished_at' => now(), 'result' => $agent->name.' marked it done on WhatsApp'.($note !== '' ? ': '.$note : '.')]);
        $left = (clone $open)->count();
        Outbox::queue($conv, '✅ Thank you! Task '.$task->id.' "'.$task->title.'" is marked done.'.($left ? ' You have '.$left.' more open task'.($left > 1 ? 's' : '').'.' : ''), 'human');
        Outbox::flush();
        $conv->update(['unread_count' => max(0, $conv->unread_count - 1)]);
        Log::add($agent, 'task', $agent->name.' finished: '.$task->title);
    }

    private static function chat(Agent $agent): ?Conversation
    {
        $contact = $agent->contact_id ? Contact::find($agent->contact_id) : null;
        if (! $contact) {
            $digits = preg_replace('/\D+/', '', (string) $agent->phone);
            if (strlen($digits) === 10) {
                $digits = Settings::get('wa_country_code', '91').$digits;
            }
            $contact = Contact::firstOrCreate(['phone_key' => \App\Pilot\WhatsApp\Inbound::phoneKey($digits)], ['phone' => $digits, 'name' => $agent->name]);
            $contact->update(['staff_agent_id' => $agent->id]);
            $agent->update(['contact_id' => $contact->id]);
        }
        $conv = Conversation::where('contact_id', $contact->id)->orderByDesc('last_message_at')->first();
        if ($conv) {
            return $conv;
        }
        $channel = \App\Pilot\Actions\Actions::sendingChannel($contact);

        return $channel ? Conversation::create(['channel_id' => $channel->id, 'contact_id' => $contact->id, 'jid' => preg_replace('/\D+/', '', $contact->phone).'@s.whatsapp.net']) : null;
    }
}
