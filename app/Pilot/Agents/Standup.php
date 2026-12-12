<?php

namespace App\Pilot\Agents;

use App\Models\Agent;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Order;
use App\Pilot\Log;
use App\Pilot\Pipeline;
use App\Pilot\Sales\Numbers;
use App\Pilot\Settings;

/**
 * The morning standup: on working days at the standup hour (10 am by default) the AI team walks to the
 * meeting room and each one says, in one line, what happened yesterday and what they do today.
 * You can watch it in the 3D office; the notes are kept in the activity feed.
 */
class Standup
{
    public function run(): int
    {
        $hour = (int) Settings::get('standup_hour', 10);
        if (Settings::get('standup_on', '1') !== '1' || now()->isSunday() || now()->hour < $hour || now()->hour > $hour + 1
            || Settings::get('standup_done', '') === today()->toDateString()) {
            return 0;
        }
        Settings::set('standup_done', today()->toDateString());
        $team = Agent::where('type', 'ai')->where('enabled', true)->get();
        if ($team->count() < 2) {
            return 0;
        }
        $lines = self::lines($team);
        if (! $lines) {
            return 0;
        }
        $call = ['id' => 'standup-'.today()->format('Ymd'), 'type' => 'meeting', 'ids' => $team->pluck('id')->map(fn ($i) => (int) $i)->all(), 'topic' => 'Morning standup',
            'by' => 'Pilot', 'until' => now()->addMinutes(12)->timestamp, 'started' => now()->timestamp, 'lines' => $lines];
        // Do not interrupt a meeting the Director called.
        $now = json_decode((string) Settings::get('office_call', ''), true);
        if (! (is_array($now) && ($now['until'] ?? 0) > now()->timestamp)) {
            Settings::set('office_call', json_encode($call));
        }
        $lead = $team->firstWhere('key', 'manager') ?? $team->first();
        Log::add($lead, 'call', "Morning standup:\n".collect($lines)->map(fn ($l) => '• '.$l['name'].': '.$l['text'])->implode("\n"));

        return 1;
    }

    /** One short line per AI employee, from today's real numbers. */
    public static function lines($team): array
    {
        $y = today()->subDay();
        $s = Numbers::summary($y->copy()->startOfDay(), $y->copy()->endOfDay());
        $waiting = Conversation::where('unread_count', '>', 0)->count();
        $hot = Lead::where('temperature', 'hot')->whereNotIn('stage', Pipeline::CLOSED)->count();
        $due = Lead::whereNotNull('next_followup_at')->where('next_followup_at', '<=', now()->endOfDay())->whereNotIn('stage', Pipeline::CLOSED)->count();
        $ship = Order::whereIn('status', ['confirmed', 'packed'])->count();
        $unpaid = Order::where('payment_status', 'pending')->whereNotIn('status', ['cancelled'])->count();
        $money = fn ($n) => '₹'.number_format((float) $n);
        $say = [
            'manager' => 'Good morning! Yesterday: '.$s['new'].' new lead'.($s['new'] === 1 ? '' : 's').', '.$s['orders'].' order'.($s['orders'] === 1 ? '' : 's').', '.$money($s['revenue']).' sales. '.$s['open'].' leads are open.',
            'sales' => $waiting ? "{$waiting} chat".($waiting === 1 ? ' is' : 's are')." waiting for a reply. I'm on them first, then the {$hot} hot leads." : "No chat is waiting. I'll work on the {$hot} hot leads.",
            'followup' => $due ? "{$due} follow-up".($due === 1 ? '' : 's').' due today. I will send them before noon.' : 'No follow-ups due today. I will check quiet leads.',
            'orders' => $ship || $unpaid ? "{$ship} order".($ship === 1 ? '' : 's')." to dispatch, {$unpaid} waiting for payment." : 'All orders are up to date.',
            'support' => 'I will close open complaints and check delivered orders for feedback.',
            'collections' => $s['due'] > 0 ? $money($s['due']).' is due from customers ('.$s['overdue'].' overdue). Reminders go out today.' : 'Nothing overdue. I will match yesterday\'s payments.',
            'leadgen' => 'I will look for new dealers on the lead map and prepare an intro list.',
            'ads' => 'I will check yesterday\'s ad spend and cost per lead.',
            'content' => 'I will draft today\'s post and a broadcast idea.',
            'purchase' => 'I will follow up pending supplier quotes and deliveries.',
            'inventory' => 'I will check stock and flag anything running low.',
            'production' => 'I will plan today\'s batches from the confirmed orders.',
            'quality' => 'I will log today\'s batch checks.',
            'hr' => 'Attendance is in; I will update leave records.',
        ];
        $out = [];
        foreach ($team as $a) {
            $text = $say[$a->key] ?? ($a->department ? 'I will help the '.$a->department->name.' team with today\'s open items.' : null);
            if ($text) {
                $out[] = ['id' => (int) $a->id, 'name' => $a->name, 'text' => $text];
            }
        }
        // The manager opens the meeting.
        usort($out, fn ($a, $b) => ($team->firstWhere('id', $b['id'])?->key === 'manager') <=> ($team->firstWhere('id', $a['id'])?->key === 'manager'));

        return array_slice($out, 0, 10);
    }
}
