<?php

namespace App\Pilot\Agents;

use App\Models\Approval;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Question;
use App\Pilot\Accounts\Books;
use App\Pilot\Presence;
use App\Pilot\Sales\Numbers;
use App\Pilot\Settings;

/** The owner's evening summary on WhatsApp: today's leads, sales, money and what is waiting for them. Once a day at the chosen hour. */
class OwnerDigest
{
    public function run(): int
    {
        if (Settings::get('digest_on', '0') !== '1' || now()->hour < (int) Settings::get('digest_hour', 20) || Settings::get('digest_sent', '') === today()->toDateString()) {
            return 0;
        }
        if (! Presence::ownerPhones()) {
            return 0;
        }
        Settings::set('digest_sent', today()->toDateString());

        return Presence::tellOwner(self::text()) ? 1 : 0;
    }

    public static function text(): string
    {
        $a = today();
        $b = now();
        $s = Numbers::summary($a, $b);
        $src = collect(Numbers::bySource($a, $b))->take(3)->map(fn ($r) => $r['source'].' '.$r['n'])->implode(', ');
        $waiting = Conversation::where('unread_count', '>', 0)->count();
        $needs = Lead::where('mode', 'human')->whereNotIn('stage', ['won', 'lost'])->count();
        $q = class_exists(Question::class) ? Question::where('status', 'open')->count() : 0;
        $ap = Approval::where('status', 'pending')->count();
        $stuck = collect(Numbers::stuck(7, 3))->map(fn ($l) => '• '.$l['name'].' — '.$l['stage'].', '.$l['days'].' days')->implode("\n");
        $lines = [
            '*Pilot · '.now()->format('l, d M').'*',
            'New leads: *'.$s['new'].'*'.($src ? ' ('.$src.')' : ''),
            'Won: *'.$s['won'].'*'.($s['won_value'] ? ' · '.Books::money($s['won_value']) : '').' · Orders: '.$s['orders'],
            'Sales today: *'.Books::money($s['revenue']).'* · Money in: '.Books::money($s['received']),
            $s['due'] > 0 ? 'Customers owe: '.Books::money($s['due']).($s['overdue'] ? ' ('.$s['overdue'].' overdue)' : '') : null,
            'Open pipeline: '.$s['open'].' leads'.($s['pipeline_value'] ? ' · '.Books::money($s['pipeline_value']) : ''),
            ($waiting || $needs || $q || $ap) ? 'Waiting for you: '.implode(', ', array_filter([$waiting ? $waiting.' unread chats' : null, $needs ? $needs.' chats need a person' : null, $q ? $q.' AI questions' : null, $ap ? $ap.' approvals' : null])) : 'Nothing is waiting for you.',
            $stuck ? "Stuck for a week or more:\n".$stuck : null,
        ];

        return implode("\n", array_filter($lines));
    }
}
