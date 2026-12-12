<?php

namespace App\Pilot;

use App\Models\Agent;
use App\Models\Approval;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\DirectorReport;
use App\Models\Lead;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use App\Pilot\WhatsApp\Inbound;
use App\Pilot\WhatsApp\Outbox;
use Carbon\Carbon;

/**
 * "I'm leaving" / "I'm back".
 * Away: the AI covers every chat the person was handling, tells customers when they will be back,
 * takes messages and (optionally) forwards urgent ones to the person's own WhatsApp.
 * Back: the chats go back to the person, with a summary of what happened while they were out.
 */
class Presence
{
    private const KEY = 'presence';

    /** agent id => ['since','back_at','note','covered'=>[],'flagged'=>[lead id => reason],'via'] for people who are away. */
    public static function all(): array
    {
        $all = json_decode((string) Settings::get(self::KEY, ''), true);

        return is_array($all) ? $all : [];
    }

    private static function save(array $all): void
    {
        Settings::set(self::KEY, $all ? json_encode($all, JSON_UNESCAPED_UNICODE) : '');
    }

    public static function of(?Agent $agent): ?array
    {
        return $agent ? (self::all()[(string) $agent->id] ?? null) : null;
    }

    public static function director(): ?Agent
    {
        $user = User::where('is_director', true)->orderBy('id')->first();

        return $user?->agent;
    }

    /** Who is away for this lead's chat: its owner, or the Director for chats nobody in particular owns. */
    public static function coverFor(?Lead $lead): ?array
    {
        $all = self::all();
        if (! $all || ! $lead) {
            return null;
        }
        foreach ($all as $id => $p) {
            if (in_array($lead->id, $p['covered'] ?? [], true)) {
                return $p + ['agent_id' => (int) $id];
            }
        }
        if ($lead->assigned_agent_id && isset($all[(string) $lead->assigned_agent_id])) {
            return $all[(string) $lead->assigned_agent_id] + ['agent_id' => (int) $lead->assigned_agent_id];
        }
        $dir = self::director();
        if ($dir && isset($all[(string) $dir->id]) && (! $lead->assigned_agent_id || ! Agent::where('id', $lead->assigned_agent_id)->where('type', 'human')->exists())) {
            return $all[(string) $dir->id] + ['agent_id' => $dir->id];
        }

        return null;
    }

    public static function backText(?array $p): string
    {
        if (! $p || empty($p['back_at'])) {
            return 'later';
        }
        $at = Carbon::parse($p['back_at']);
        if ($at->isPast()) {
            return 'soon';
        }

        return $at->isToday() ? 'at '.$at->format('g:i A') : ($at->isTomorrow() ? 'tomorrow at '.$at->format('g:i A') : 'on '.$at->format('D j M, g:i A'));
    }

    /** The lines the AI gets while it covers for someone. */
    public static function promptFor(?Lead $lead): string
    {
        $p = self::coverFor($lead);
        if (! $p) {
            return '';
        }
        $name = $p['name'] ?? 'Our team member';

        return "OUT OF OFFICE: {$name} is out of the office right now and will be back ".self::backText($p).'. '
            .(! empty($p['note']) ? 'Their note: '.$p['note'].'. ' : '')
            ."You are covering this chat. Keep helping the customer yourself as far as the rules allow. If they ask for {$name} or for a person, "
            ."say politely that {$name} is out and back ".self::backText($p).", and that you have noted their message for them. "
            ."If something needs {$name}, still set handoff=true with the reason (the system keeps you in the chat and passes it on). Never promise what you cannot do.";
    }

    /**
     * Reads "I'm leaving", "out till 5", "back at 4pm", "I'm at office", "nikal raha hoon", "aa gaya".
     * Returns ['state' => 'away'|'in', 'back_at' => ?Carbon, 'note' => string] or null.
     */
    public static function parse(string $text): ?array
    {
        $t = mb_strtolower(trim($text));
        if ($t === '' || mb_strlen($t) > 220) {
            return null;
        }
        $in = '/^(hi |hello |ok |okay )?(i\'?m|i am|am)?\s*(back|in office|in the office|at (the )?office|at work|here)\b|\b(reached|arrived at|came to|back (in|at|to) (the )?office|back to work|i\'?m back|i am back|i have reached)\b|\b(office (aa|pahunch) gaya|aa gaya( hoon| hu)?|pahunch gaya|office me hoon|wapas aa gaya)\b/u';
        $away = '/\b(i\'?m |i am )?(leaving|going out|heading out|stepping out|logging off|signing off|off for (the )?(day|today)|out of (the )?office|ooo|on leave|taking (a )?leave|going home|leaving for (the )?day|out for (lunch|a meeting|a while|some time)|in a meeting|will be away|be back|back (at|by|in|after|tomorrow))\b|\b(nikal raha|ja raha|jaa raha|ghar ja|bahar ja|chutti|meeting me hoon)\b/u';
        $isAway = (bool) preg_match($away, $t);
        $isIn = ! $isAway && (bool) preg_match($in, $t);
        // "be back at 5" is leaving; "i'm back" alone is arriving.
        if (! $isAway && ! $isIn) {
            return null;
        }
        if ($isIn) {
            return ['state' => 'in', 'back_at' => null, 'note' => ''];
        }

        return ['state' => 'away', 'back_at' => self::parseTime($t), 'note' => self::noteFrom($t)];
    }

    private static function parseTime(string $t): ?Carbon
    {
        $now = now();
        if (preg_match('/\b(?:in|after)\s+(\d{1,2})\s*(hours?|hrs?|h|minutes?|mins?|m)\b/u', $t, $m)) {
            return str_starts_with($m[2], 'h') ? $now->copy()->addHours((int) $m[1]) : $now->copy()->addMinutes((int) $m[1]);
        }
        if (preg_match('/\b(?:in|after)\s+(an?|one|half an?)\s+(hour|hr)\b/u', $t, $m)) {
            return str_starts_with($m[1], 'half') ? $now->copy()->addMinutes(30) : $now->copy()->addHour();
        }
        $tomorrow = (bool) preg_match('/\b(tomorrow|kal)\b/u', $t);
        if (preg_match('/\b(?:at|by|till|until|around|after|back)\s+(\d{1,2})(?::|\.)?(\d{2})?\s*(am|pm|a\.m\.|p\.m\.)?/u', $t, $m)
            || preg_match('/\b(\d{1,2})(?::|\.)?(\d{2})?\s*(am|pm|baje)\b/u', $t, $m)) {
            $h = (int) $m[1];
            $min = (int) ($m[2] ?? 0);
            $ap = str_replace('.', '', $m[3] ?? '');
            if ($h > 23 || $min > 59) {
                return $tomorrow ? $now->copy()->addDay()->setTime(10, 0) : null;
            }
            if ($ap === 'pm' && $h < 12) {
                $h += 12;
            } elseif ($ap === 'am' && $h === 12) {
                $h = 0;
            } elseif ($ap === '' || $ap === 'baje') {
                // "back at 5" during the day means 5 PM; office hours decide.
                if ($h >= 1 && $h <= 7) {
                    $h += 12;
                }
            }
            $at = ($tomorrow ? $now->copy()->addDay() : $now->copy())->setTime($h, $min);
            if (! $tomorrow && $at->lte($now)) {
                $at->addDay();
            }

            return $at;
        }
        if ($tomorrow) {
            [$h, $mm] = array_map('intval', explode(':', (string) Settings::get('work_start', '09:00')) + [0, 0]);

            return $now->copy()->addDay()->setTime($h, $mm);
        }
        if (preg_match('/\b(for (the )?day|for today|going home|ghar ja)\b/u', $t)) {
            [$h, $mm] = array_map('intval', explode(':', (string) Settings::get('work_start', '09:00')) + [0, 0]);

            return $now->copy()->addDay()->setTime($h, $mm);
        }

        return null;
    }

    private static function noteFrom(string $t): string
    {
        foreach (['lunch' => 'Out for lunch', 'meeting' => 'In a meeting', 'leave' => 'On leave', 'chutti' => 'On leave', 'home' => 'Gone for the day', 'for the day' => 'Gone for the day', 'travel' => 'Travelling', 'bank' => 'At the bank', 'site' => 'At a site visit', 'factory' => 'At the factory', 'market' => 'In the market'] as $k => $note) {
            if (str_contains($t, $k)) {
                return $note;
            }
        }

        return '';
    }

    /** Person leaves: the AI takes over their chats. Returns the confirmation text. */
    public static function leave(Agent $agent, ?Carbon $backAt, string $note = '', string $via = 'app'): string
    {
        $all = self::all();
        $isDirector = (bool) $agent->user?->is_director;
        $covered = Lead::where('mode', 'human')->whereNotIn('stage', ['won', 'lost'])
            ->where(fn ($q) => $q->where('assigned_agent_id', $agent->id)->when($isDirector, fn ($x) => $x->orWhereNull('assigned_agent_id')))
            ->pluck('id')->all();
        $previous = $all[(string) $agent->id] ?? null;
        $covered = array_values(array_unique(array_merge($previous['covered'] ?? [], $covered)));

        $all[(string) $agent->id] = [
            'name' => $agent->name, 'since' => $previous['since'] ?? now()->toIso8601String(), 'back_at' => $backAt?->toIso8601String(),
            'note' => mb_substr($note, 0, 140), 'covered' => $covered, 'flagged' => $previous['flagged'] ?? [], 'via' => $via,
        ];
        self::save($all);

        $answering = 0;
        foreach (Lead::whereIn('id', $covered)->get() as $lead) {
            $lead->update(['mode' => 'ai', 'handoff_reason' => 'AI covering while '.$agent->name.' is away']);
            // Customers already waiting for an answer get one now.
            if (($c = Conversation::where('lead_id', $lead->id)->first()) && ($last = $c->messages()->latest('id')->first()) && $last->direction === 'in') {
                $c->update(['reply_due_at' => now()->addSeconds(max(0, Settings::int('reply_delay_seconds')))]);
                $answering++;
            }
        }
        Log::add(Team::get('reception') ?? null, 'presence', $agent->name.' left the office'.($backAt ? ', back '.self::backText($all[(string) $agent->id]) : '').'. The AI is covering '.count($covered).' chat(s).');

        return 'Okay '.self::firstName($agent).', noted. '.($backAt ? 'Back '.self::backText($all[(string) $agent->id]).'. ' : '')
            .'The AI team is looking after '.(count($covered) ? count($covered).' of your chats' : 'all new chats')
            .($answering ? ' and is answering '.$answering.' waiting customer(s) now' : '')
            .'. Customers who ask for you will be told you are out and when you are back. Tell me "I\'m back" when you return.';
    }

    /** A chat that needs the person while they are out: keep the AI in it and remember it for later. */
    public static function flag(Lead $lead, string $reason, ?string $urgentText = null): void
    {
        $p = self::coverFor($lead);
        if (! $p) {
            return;
        }
        $all = self::all();
        $id = (string) $p['agent_id'];
        $all[$id]['flagged'][(string) $lead->id] = mb_substr($reason, 0, 160);
        if (! in_array($lead->id, $all[$id]['covered'] ?? [], true)) {
            $all[$id]['covered'][] = $lead->id;
        }
        self::save($all);
        $who = $lead->contact?->name ?: $lead->contact?->phone;
        $agent = Agent::find($p['agent_id']);
        DirectorReport::create(['agent_id' => Team::get('reception')?->id ?? Team::get('sales')?->id, 'to_agent_id' => $p['agent_id'], 'kind' => 'message',
            'title' => 'Message while you were out: '.$who, 'summary' => mb_substr($reason.($urgentText ? "\n\"".$urgentText.'"' : ''), 0, 600)]);
        if ($urgentText !== null && Settings::get('away_forward_urgent') === '1' && $agent?->user?->is_director) {
            self::tellOwner('🔔 '.$who.' needs you: '.$reason."\n\"".mb_substr($urgentText, 0, 300).'"'."\n\nReply here with \"I'm back\" when you are in.");
        }
    }

    /** Person is back: chats return to them, with a summary of what happened. Returns the summary text. */
    public static function arrive(Agent $agent, string $via = 'app'): string
    {
        $all = self::all();
        $p = $all[(string) $agent->id] ?? null;
        if (! $p) {
            return 'Welcome '.self::firstName($agent).'. You were not marked as away, so nothing changed. Say "I\'m leaving" when you go out.';
        }
        unset($all[(string) $agent->id]);
        self::save($all);

        $since = Carbon::parse($p['since']);
        $flagged = $p['flagged'] ?? [];
        $returned = 0;
        foreach (Lead::with('contact')->whereIn('id', $p['covered'] ?? [])->whereNotIn('stage', ['won', 'lost'])->get() as $lead) {
            $lead->update(['mode' => 'human', 'assigned_agent_id' => $agent->id, 'next_followup_at' => null,
                'handoff_reason' => isset($flagged[(string) $lead->id]) ? 'Waiting for you: '.$flagged[(string) $lead->id] : 'Back with you after the AI covered it']);
            $returned++;
        }
        $summary = self::summary($since, $flagged);
        if ($since->diffInMinutes() >= 3) DirectorReport::create(['agent_id' => Team::get('reception')?->id ?? Team::get('sales')?->id, 'to_agent_id' => $agent->id, 'kind' => 'summary',
            'title' => 'While you were out ('.$since->diffForHumans(null, true).')', 'summary' => mb_substr($summary, 0, 1500)]);
        Log::add(null, 'presence', $agent->name.' is back in the office. '.$returned.' chat(s) handed back.');

        return 'Welcome back '.self::firstName($agent).'! You were out for '.$since->diffForHumans(null, true).'. '
            .$summary.($returned ? "\n".$returned.' chat(s) are back with you; the AI stays quiet on them again.' : '');
    }

    public static function summary(Carbon $since, array $flagged = []): string
    {
        $in = Message::where('direction', 'in')->where('created_at', '>=', $since);
        $chats = (clone $in)->distinct('conversation_id')->count('conversation_id');
        $msgs = (clone $in)->count();
        $ai = Message::where('direction', 'out')->where('sender', 'ai')->where('created_at', '>=', $since)->count();
        $newLeads = Lead::where('created_at', '>=', $since)->count();
        $orders = class_exists(Order::class) ? Order::where('created_at', '>=', $since)->get(['total']) : collect();
        $approvals = Approval::where('status', 'pending')->count();
        $parts = [];
        $parts[] = $msgs ? "{$msgs} message(s) came in from {$chats} chat(s); the AI sent {$ai} repl".($ai === 1 ? 'y' : 'ies').'.' : 'No customer messages came in.';
        if ($newLeads) {
            $parts[] = "{$newLeads} new lead(s).";
        }
        if ($orders->count()) {
            $parts[] = $orders->count().' new order(s) worth ₹'.Orders::money($orders->sum('total')).'.';
        }
        if ($approvals) {
            $parts[] = "{$approvals} approval(s) waiting for you.";
        }
        $lines = [];
        foreach (Lead::with('contact')->whereIn('id', array_keys($flagged))->get() as $lead) {
            $lines[] = '• '.($lead->contact?->name ?: $lead->contact?->phone).': '.$flagged[(string) $lead->id];
        }

        return implode(' ', $parts).($lines ? "\nNeeds you:\n".implode("\n", $lines) : '');
    }

    /** One message to the Director's own WhatsApp number(s), set in Settings. */
    public static function tellOwner(string $text): bool
    {
        $phones = self::ownerPhones();
        $channel = \App\Models\Channel::query()->orderBy('id')->first();
        if (! $phones || ! $channel) {
            return false;
        }
        foreach ($phones as $phone) {
            $full = strlen($phone) === 10 ? Settings::get('wa_country_code', '91').$phone : $phone;
            $contact = Contact::firstOrCreate(['phone_key' => Inbound::phoneKey($full)], ['phone' => $full, 'name' => 'Director']);
            $c = Conversation::where('channel_id', $channel->id)->where('contact_id', $contact->id)->orderByDesc('last_message_at')->first()
                ?? Conversation::create(['channel_id' => $channel->id, 'jid' => $full.'@s.whatsapp.net', 'contact_id' => $contact->id]);
            Outbox::queue($c, $text, 'ai', Team::get('reception'));
        }

        return true;
    }

    /** The Director's own numbers, last 10 digits each. */
    public static function ownerPhones(): array
    {
        return array_values(array_filter(array_map(fn ($p) => Inbound::phoneKey($p), preg_split('/[,;\n\/]+/', (string) Settings::get('owner_phones', '')) ?: []), fn ($p) => strlen($p) >= 8));
    }

    public static function isOwnerPhone(string $phone): bool
    {
        return in_array(Inbound::phoneKey($phone), self::ownerPhones(), true);
    }

    /** Status line for the top bar. */
    public static function state(?Agent $agent): array
    {
        $p = self::of($agent);

        return $p ? ['away' => true, 'back' => self::backText($p), 'back_at' => $p['back_at'], 'note' => $p['note'] ?? '', 'since' => Carbon::parse($p['since'])->diffForHumans(null, true), 'covered' => count($p['covered'] ?? []), 'waiting' => count($p['flagged'] ?? [])]
            : ['away' => false];
    }

    private static function firstName(Agent $agent): string
    {
        return explode(' ', trim($agent->name))[0] ?: $agent->name;
    }
}
