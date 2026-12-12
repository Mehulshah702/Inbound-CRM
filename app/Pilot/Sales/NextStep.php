<?php

namespace App\Pilot\Sales;

use App\Models\Lead;
use App\Pilot\Pipeline;

/**
 * The next best step for a lead, from simple signals (who wrote last, stage, quiet days, money owed, follow-up date).
 * No AI call: it must be instant on a board with hundreds of cards. Returns [text, kind, urgency 1-3] or null.
 * kind: reply | pi | followup | call | collect | close | ask | order
 */
class NextStep
{
    public static function for(Lead $l, float $owes = 0): ?array
    {
        if (in_array($l->stage, Pipeline::CLOSED, true)) {
            return $owes > 0.5 ? ['Collect '.\App\Pilot\Accounts\Books::money($owes), 'collect', 3] : null;
        }
        $in = $l->last_inbound_at;
        $out = $l->last_outbound_at;
        $quiet = $in ? (int) $in->diffInDays(now()) : ($l->created_at ? (int) $l->created_at->diffInDays(now()) : 0);
        if ($l->mode === 'human' && $in && (! $out || $in->gt($out))) {
            return ['Reply — they are waiting for you', 'reply', 3];
        }
        if ($in && (! $out || $in->gt($out)) && $in->lt(now()->subMinutes(30))) {
            return ['Reply now — their message is unanswered', 'reply', 3];
        }
        if ($l->next_followup_at && $l->next_followup_at->isPast()) {
            return ['Follow-up is overdue', 'followup', 3];
        }
        if ($owes > 0.5) {
            return ['Collect '.\App\Pilot\Accounts\Books::money($owes).' before the next order', 'collect', 2];
        }
        if ($l->stage === 'order_pending') {
            return ['Confirm the order and payment', 'order', 3];
        }
        if ($l->temperature === 'hot' && $quiet >= 1) {
            return ['Call now — hot lead, quiet for '.$quiet.' day'.($quiet > 1 ? 's' : ''), 'call', 3];
        }
        if ($l->stage === 'c_quoted' && $quiet >= 2) {
            return ['Follow up on the price you sent', 'followup', 2];
        }
        if ($quiet >= 7) {
            return ['Quiet '.$quiet.' days — re-engage or close', 'close', 1];
        }
        if (in_array($l->stage, ['engaged', 'qualified', 'new'], true) && $l->interest && ! in_array($l->stage, ['c_quoted'], true)) {
            return ['Send the price / a PI for '.\Illuminate\Support\Str::limit($l->interest, 28), 'pi', 2];
        }
        if (! $l->interest) {
            return ['Ask what they need', 'ask', 1];
        }

        return null;
    }
}
