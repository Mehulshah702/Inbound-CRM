<?php

namespace App\Pilot\Sales;

use App\Models\Agent;
use App\Models\Lead;
use App\Models\Order;
use App\Pilot\Accounts\Books;
use App\Pilot\Pipeline;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Sales numbers for the dashboard and the owner's evening summary. Revenue = paid Pilot orders + Accounts sales invoices. */
class Numbers
{
    public static function revenue(Carbon $from, Carbon $to): float
    {
        $orders = (float) Order::where('payment_status', 'paid')->whereBetween('paid_at', [$from, $to])->sum('total');
        $inv = 0;
        foreach (Books::invoices($from->toDateString(), $to->toDateString()) as $iv) {
            if (empty($iv['pilot']['order_id'])) {          // an invoice made from a Pilot order is the same sale
                $inv += (float) ($iv['total'] ?? 0);
            }
        }

        return round($orders + $inv, 2);
    }

    public static function received(Carbon $from, Carbon $to): float
    {
        $sum = 0;
        foreach (Books::data()['payments'] as $p) {
            if (($p['type'] ?? '') === 'in' && ($p['date'] ?? '') >= $from->toDateString() && ($p['date'] ?? '') <= $to->toDateString()) {
                $sum += (float) $p['amount'];
            }
        }

        return $sum + (float) Order::where('payment_status', 'paid')->whereBetween('paid_at', [$from, $to])->sum('total');
    }

    public static function summary(Carbon $from, Carbon $to): array
    {
        $new = Lead::whereBetween('created_at', [$from, $to])->count();
        $won = Lead::where('stage', 'won')->whereBetween('won_at', [$from, $to]);
        $wonN = (clone $won)->count();
        $due = collect(Books::receivables());

        return [
            'new' => $new, 'won' => $wonN, 'won_value' => (float) (clone $won)->sum('value'), 'lost' => Lead::where('stage', 'lost')->whereBetween('updated_at', [$from, $to])->count(),
            'conversion' => $new ? round($wonN * 100 / $new, 1) : 0, 'revenue' => self::revenue($from, $to), 'received' => self::received($from, $to),
            'orders' => Order::whereBetween('created_at', [$from, $to])->whereNotIn('status', ['cancelled'])->count(),
            'due' => (float) $due->sum('balance'), 'overdue' => $due->where('oldest_overdue', '>', 0)->count(), 'due_list' => $due->take(8)->values()->all(),
            'open' => Lead::whereNotIn('stage', Pipeline::CLOSED)->count(), 'pipeline_value' => (float) Lead::whereNotIn('stage', Pipeline::CLOSED)->sum('value'),
        ];
    }

    /** Leads in vs won, per week, for the last $weeks weeks. */
    public static function weekly(int $weeks = 12): array
    {
        $out = [];
        for ($i = $weeks - 1; $i >= 0; $i--) {
            $a = now()->startOfWeek()->subWeeks($i);
            $b = $a->copy()->endOfWeek();
            $out[] = ['label' => $a->format('d M'), 'in' => Lead::whereBetween('created_at', [$a, $b])->count(), 'won' => Lead::where('stage', 'won')->whereBetween('won_at', [$a, $b])->count()];
        }

        return $out;
    }

    public static function bySource(Carbon $from, Carbon $to): array
    {
        $rows = Lead::whereBetween('created_at', [$from, $to])
            ->select('source', DB::raw('count(*) as n'), DB::raw("sum(case when stage = 'won' then 1 else 0 end) as won"), DB::raw("sum(case when stage = 'won' then value else 0 end) as value"))
            ->groupBy('source')->orderByDesc('n')->get();

        return $rows->map(fn ($r) => ['source' => Lead::SOURCES[$r->source] ?? 'Not known', 'n' => (int) $r->n, 'won' => (int) $r->won, 'value' => (float) $r->value, 'rate' => $r->n ? round($r->won * 100 / $r->n, 1) : 0])->all();
    }

    /** Current leads per stage, with how long they have sat there. */
    public static function funnel(?string $pipe = null): array
    {
        $out = [];
        foreach (Pipeline::stages($pipe) as $s) {
            $rows = Lead::where('stage', $s['key'])
                ->where(fn ($w) => ! $pipe || $pipe === Pipeline::MAIN ? $w->whereNull('pipeline')->orWhere('pipeline', '')->orWhere('pipeline', Pipeline::MAIN) : $w->where('pipeline', $pipe))
                ->get(['stage_at', 'value']);
            $days = $rows->map(fn ($r) => $r->stage_at ? $r->stage_at->diffInDays(now()) : 0);
            $out[] = ['key' => $s['key'], 'label' => $s['label'], 'color' => $s['color'], 'n' => $rows->count(), 'value' => (float) $rows->sum('value'), 'avg_days' => $rows->count() ? round($days->avg(), 1) : 0];
        }

        return $out;
    }

    public static function byProduct(Carbon $from, Carbon $to): array
    {
        $map = [];
        $rows = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->whereBetween('orders.created_at', [$from, $to])->whereNotIn('orders.status', ['cancelled'])
            ->select('order_items.name', DB::raw('sum(order_items.qty) as qty'), DB::raw('sum(order_items.qty * order_items.price) as value'))->groupBy('order_items.name')->get();
        foreach ($rows as $r) {
            $map[mb_strtolower($r->name)] = ['name' => $r->name, 'qty' => (float) $r->qty, 'value' => (float) $r->value];
        }
        foreach (Books::invoices($from->toDateString(), $to->toDateString()) as $iv) {
            if (! empty($iv['pilot']['order_id'])) {
                continue;
            }
            foreach ((array) ($iv['items'] ?? []) as $it) {
                $k = mb_strtolower(trim($it['name'] ?? ''));
                if ($k === '') {
                    continue;
                }
                $map[$k] ??= ['name' => $it['name'], 'qty' => 0, 'value' => 0];
                $map[$k]['qty'] += (float) ($it['qty'] ?? 0);
                $map[$k]['value'] += (float) ($it['qty'] ?? 0) * (float) ($it['rate'] ?? 0);
            }
        }
        $map = array_values($map);
        usort($map, fn ($a, $b) => $b['value'] <=> $a['value']);

        return array_slice($map, 0, 12);
    }

    /** Per person (human or AI employee): leads handled, won and won value this period, and their target. */
    public static function people(Carbon $from, Carbon $to): array
    {
        $month = $from->format('Y-m');
        $targets = DB::table('sales_targets')->where('month', $month)->get()->keyBy(fn ($t) => (string) ($t->agent_id ?? 'all'));
        $out = [];
        foreach (Agent::where('enabled', true)->orderBy('name')->get() as $a) {
            $won = Lead::where('assigned_agent_id', $a->id)->where('stage', 'won')->whereBetween('won_at', [$from, $to]);
            $t = $targets[(string) $a->id] ?? null;
            $row = ['id' => $a->id, 'name' => $a->name, 'ai' => $a->type === 'ai', 'leads' => Lead::where('assigned_agent_id', $a->id)->whereBetween('created_at', [$from, $to])->count(),
                'open' => Lead::where('assigned_agent_id', $a->id)->whereNotIn('stage', Pipeline::CLOSED)->count(),
                'won' => (clone $won)->count(), 'value' => (float) (clone $won)->sum('value'), 'target_rev' => (float) ($t->revenue ?? 0), 'target_won' => (int) ($t->won ?? 0)];
            if ($row['leads'] || $row['open'] || $row['won'] || $row['target_rev'] || $row['target_won'] || ! $row['ai']) {
                $out[] = $row;
            }
        }
        usort($out, fn ($a, $b) => $b['value'] <=> $a['value'] ?: $b['won'] <=> $a['won'] ?: $b['open'] <=> $a['open']);
        $all = $targets['all'] ?? null;

        return ['rows' => $out, 'company' => ['revenue' => (float) ($all->revenue ?? 0), 'won' => (int) ($all->won ?? 0)]];
    }

    /** Open leads that have sat in one stage for a week or more. */
    public static function stuck(int $days = 7, int $limit = 12): array
    {
        return Lead::with('contact', 'conversation')->whereNotIn('stage', Pipeline::CLOSED)->where('stage_at', '<=', now()->subDays($days))->orderBy('stage_at')->limit($limit)->get()
            ->map(fn ($l) => ['id' => $l->id, 'name' => $l->contact?->name ?: ('+'.$l->contact?->phone), 'stage' => Pipeline::label($l->stage, $l->pipeline), 'pipe' => $l->pipeline,
                'days' => (int) $l->stage_at->diffInDays(now()), 'value' => (float) $l->value, 'chat' => $l->conversation ? route('inbox', ['c' => $l->conversation->id]) : null])->all();
    }
}
