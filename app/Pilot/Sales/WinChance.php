<?php

namespace App\Pilot\Sales;

use App\Models\Lead;
use App\Pilot\Pipeline;

/**
 * How likely a lead is to buy, 0–100, with the reasons in plain words.
 * Starts from where the lead is in the pipeline, then adds what we know: the AI's read of the chat,
 * how warm they are, how recently they wrote, whether they asked a price or bought before.
 */
class WinChance
{
    private const STAGE = ['new' => 12, 'engaged' => 22, 'qualified' => 35, 'c_quoted' => 48, 'sample' => 40, 'order_pending' => 72, 'won' => 100, 'lost' => 0];

    /** @return array{0:int, 1:string[]} percent and up to three reasons */
    public static function for(Lead $l, ?int $orders = null): array
    {
        if ($l->stage === 'won') {
            return [100, ['Already won']];
        }
        if ($l->stage === 'lost') {
            return [0, ['Marked as lost'.($l->lost_reason ? ': '.$l->lost_reason : '')]];
        }
        $plus = [];
        $minus = [];
        $base = self::STAGE[$l->stage] ?? 20;
        $p = $base;
        if ($base >= 40) {
            $plus[] = 'At "'.Pipeline::label($l->stage, $l->pipeline).'"';
        }
        if ($l->score !== null && $l->score > 0) { // the AI's own reading of the conversation
            $p = (int) round($p * 0.55 + $l->score * 0.45);
            if ($l->score >= 70) {
                $plus[] = 'The chat sounds ready to buy';
            } elseif ($l->score <= 30) {
                $minus[] = 'The chat sounds unsure';
            }
        }
        $p += match ($l->temperature) { 'hot' => 12, 'cold' => -12, default => 0 };
        if ($l->temperature === 'hot') {
            $plus[] = 'Hot lead';
        }
        $quiet = $l->last_inbound_at ? (int) $l->last_inbound_at->diffInDays(now()) : null;
        if ($quiet === null) {
            $p -= 8;
            $minus[] = 'Has not written to us yet';
        } elseif ($quiet <= 1) {
            $p += 8;
            $plus[] = 'Wrote '.($quiet === 0 ? 'today' : 'yesterday');
        } elseif ($quiet >= 14) {
            $p -= 18;
            $minus[] = 'Quiet for '.$quiet.' days';
        } elseif ($quiet >= 5) {
            $p -= 8;
            $minus[] = 'Quiet for '.$quiet.' days';
        }
        if ($l->interest) {
            $p += 4;
        }
        if ((float) $l->value > 0) {
            $p += 4;
            $plus[] = 'Deal value set';
        }
        $orders ??= $l->orders_count ?? ($l->relationLoaded('orders') ? $l->orders->count() : null);
        if ($orders) {
            $p += 10;
            $plus[] = 'Bought before ('.$orders.' order'.($orders === 1 ? '' : 's').')';
        }
        if (in_array('dealer', array_map('mb_strtolower', (array) $l->labels), true) || in_array('bulk buyer', array_map('mb_strtolower', (array) $l->labels), true)) {
            $p += 4;
        }
        if ($l->next_followup_at && $l->next_followup_at->isPast()) {
            $p -= 4;
            $minus[] = 'Follow-up overdue';
        }
        $p = max(3, min(97, $p));
        $reasons = $p >= 50 ? array_merge($plus, $minus) : array_merge($minus, $plus);

        return [$p, array_slice($reasons, 0, 3)];
    }

    public static function tone(int $p): string
    {
        return $p >= 65 ? 'high' : ($p >= 35 ? 'mid' : 'low');
    }
}
