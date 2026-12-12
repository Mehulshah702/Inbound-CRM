<?php

namespace App\Pilot\Agents;

use App\Models\Campaign;
use App\Models\CampaignSpend;
use App\Models\Lead;
use App\Models\Order;

/** Ads analyst: true cost per sale for every ad, and plain advice on where to move budget. */
class AdsAnalyst
{
    public const PAID = ['confirmed', 'packed', 'shipped', 'delivered'];

    public function table(int $days = 30): array
    {
        $from = now()->subDays($days)->startOfDay();
        $rows = [];
        foreach (Campaign::orderBy('name')->get() as $c) {
            $spend = (float) CampaignSpend::where('campaign_id', $c->id)->where('date', '>=', $from->toDateString())->sum('amount');
            $clicks = (int) CampaignSpend::where('campaign_id', $c->id)->where('date', '>=', $from->toDateString())->sum('clicks');
            $leads = Lead::where('campaign_id', $c->id)->where('created_at', '>=', $from)->count();
            $orders = Order::where('campaign_id', $c->id)->whereIn('status', self::PAID)->where('created_at', '>=', $from);
            $sales = (clone $orders)->count();
            $revenue = (float) (clone $orders)->sum('total');
            $rows[] = [
                'campaign' => $c, 'spend' => $spend, 'clicks' => $clicks, 'leads' => $leads, 'sales' => $sales, 'revenue' => $revenue,
                'cpl' => $leads ? $spend / $leads : null,
                'cps' => $sales ? $spend / $sales : null,
                'roas' => $spend > 0 ? $revenue / $spend : null,
                'conv' => $leads ? round($sales * 100 / $leads) : null,
            ];
        }

        return $rows;
    }

    public function insights(int $days = 30): array
    {
        $rows = collect($this->table($days));
        $out = [];
        $withSpend = $rows->where('spend', '>', 0);

        if ($best = $withSpend->whereNotNull('roas')->sortByDesc('roas')->first()) {
            if ($best['roas'] >= 1) {
                $out[] = ['good', "\"{$best['campaign']->name}\" is your best ad: ₹".number_format($best['revenue']).' revenue on ₹'.number_format($best['spend']).' spend ('.number_format($best['roas'], 1).'x). Consider moving more budget here.'];
            }
        }
        foreach ($withSpend as $r) {
            if ($r['leads'] >= 5 && $r['sales'] === 0) {
                $out[] = ['bad', "\"{$r['campaign']->name}\" brought {$r['leads']} leads but no sales for ₹".round($r['spend']).'. Check the audience or pause it.'];
            } elseif ($r['spend'] > 0 && $r['leads'] === 0) {
                $out[] = ['bad', "\"{$r['campaign']->name}\" spent ₹".round($r['spend']).' with no leads. Check the WhatsApp link and reference code.'];
            } elseif ($r['roas'] !== null && $r['roas'] < 1 && $r['sales'] > 0) {
                $out[] = ['warn', "\"{$r['campaign']->name}\" is losing money: ₹".round($r['cps']).' ad cost per sale, return '.number_format($r['roas'], 1).'x.'];
            }
        }
        $untracked = Lead::whereNull('campaign_id')->where('created_at', '>=', now()->subDays($days))->count();
        $total = Lead::where('created_at', '>=', now()->subDays($days))->count();
        if ($total && $untracked / $total > 0.3) {
            $out[] = ['warn', "{$untracked} of {$total} leads have no ad matched. Use each ad's own WhatsApp link (with its reference code) so every lead is tracked."];
        }
        if (! $out) {
            $out[] = ['info', $rows->isEmpty() ? 'Add your ads under Ads so I can track which one brings sales.' : 'Not enough data yet. Enter daily ad spend and I will compare the ads.'];
        }

        return $out;
    }
}
