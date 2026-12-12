<?php

namespace App\Http\Controllers;

use App\Pilot\Pipeline;
use App\Pilot\Sales\Numbers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Sales dashboard: funnel, sources, products, people and targets, money due, stuck leads. */
class SalesDashboardController extends Controller
{
    public function show(Request $request)
    {
        abort_unless($request->user()->can_do('see_numbers'), 403, 'Your role does not include sales numbers.');
        $period = in_array($request->query('period'), ['today', 'week', 'month', 'last_month', '30', '90'], true) ? $request->query('period') : 'month';
        [$from, $to, $label] = match ($period) {
            'today' => [today(), now(), 'Today'],
            'week' => [now()->startOfWeek(), now(), 'This week'],
            'last_month' => [now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfMonth(), now()->subMonthNoOverflow()->format('F Y')],
            '30' => [now()->subDays(30), now(), 'Last 30 days'],
            '90' => [now()->subDays(90), now(), 'Last 90 days'],
            default => [now()->startOfMonth(), now(), now()->format('F Y')],
        };
        $pipe = Pipeline::has($request->query('p')) ? ($request->query('p') ?: Pipeline::MAIN) : Pipeline::MAIN;

        return view('sales.dashboard', [
            'period' => $period, 'label' => $label, 'from' => $from, 'to' => $to, 'pipe' => $pipe, 'pipelines' => Pipeline::all(),
            's' => Numbers::summary($from, $to), 'weekly' => Numbers::weekly(12), 'sources' => Numbers::bySource($from, $to),
            'funnel' => Numbers::funnel($pipe), 'products' => Numbers::byProduct($from, $to), 'people' => Numbers::people(now()->startOfMonth(), now()),
            'stuck' => Numbers::stuck(7, 12), 'canEdit' => $request->user()->is_director || $request->user()->can_do('settings'),
            'monthRevenue' => Numbers::revenue(now()->startOfMonth(), now()), 'monthWon' => \App\Models\Lead::where('stage', 'won')->where('won_at', '>=', now()->startOfMonth())->count(),
        ]);
    }

    /** Monthly targets for the company and each person. */
    public function targets(Request $request)
    {
        abort_unless($request->user()->is_director || $request->user()->can_do('settings'), 403, 'Only the Director can set targets.');
        $data = $request->validate(['month' => ['required', 'regex:/^\d{4}-\d{2}$/'], 'rows' => 'required|array', 'rows.*.agent_id' => 'nullable|integer', 'rows.*.revenue' => 'nullable|numeric|min:0', 'rows.*.won' => 'nullable|integer|min:0']);
        foreach ($data['rows'] as $r) {
            $agent = ($r['agent_id'] ?? null) ?: null;
            DB::table('sales_targets')->updateOrInsert(['agent_id' => $agent, 'month' => $data['month']], ['revenue' => (float) ($r['revenue'] ?? 0), 'won' => (int) ($r['won'] ?? 0), 'updated_at' => now(), 'created_at' => now()]);
        }

        return response()->json(['ok' => true]);
    }

    public function remind(Request $request)
    {
        abort_unless($request->user()->allows('accounts'), 403, 'Your role does not include Accounts.');
        $err = app(\App\Pilot\Agents\AfterSale::class)->remindNow((string) $request->input('party'));

        return $err ? response()->json(['error' => $err], 422) : response()->json(['ok' => true]);
    }

    /** What tonight's summary would say, for the preview on the dashboard. */
    public function digest()
    {
        return response()->json(['text' => \App\Pilot\Agents\OwnerDigest::text()]);
    }
}
