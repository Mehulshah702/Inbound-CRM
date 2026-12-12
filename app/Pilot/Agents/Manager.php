<?php

namespace App\Pilot\Agents;

use App\Models\Approval;
use App\Models\CampaignSpend;
use App\Models\Channel;
use App\Models\Lead;
use App\Models\Message;
use App\Models\Order;
use App\Models\Product;
use App\Models\Report;
use App\Models\Ticket;
use App\Pilot\Ai\Brain;
use App\Pilot\Log;
use App\Pilot\Team;
use Carbon\Carbon;

/** Office manager: numbers, the daily report, and the list of things that need the owner. */
class Manager
{
    public function __construct(private Brain $brain, private AdsAnalyst $ads)
    {
    }

    public function numbers(Carbon $from, Carbon $to): array
    {
        $paid = Order::whereIn('status', AdsAnalyst::PAID)->whereBetween('created_at', [$from, $to]);
        $leads = Lead::whereBetween('created_at', [$from, $to])->count();
        $sales = (clone $paid)->count();
        $spend = (float) CampaignSpend::whereBetween('date', [$from->toDateString(), $to->toDateString()])->sum('amount');
        $revenue = (float) (clone $paid)->sum('total');

        return [
            'leads' => $leads,
            'sales' => $sales,
            'revenue' => $revenue,
            'ad_spend' => $spend,
            'conversion' => $leads ? round($sales * 100 / $leads) : 0,
            'cost_per_sale' => $sales ? round($spend / $sales) : null,
            'ai_messages' => Message::where('sender', 'ai')->whereIn('status', ['sent', 'delivered', 'read'])->whereBetween('created_at', [$from, $to])->count(),
            'customer_messages' => Message::where('direction', 'in')->whereBetween('created_at', [$from, $to])->count(),
            'awaiting_payment' => Order::where('status', 'awaiting_payment')->count(),
            'to_ship' => Order::whereIn('status', ['confirmed', 'packed'])->count(),
        ];
    }

    /** Things only the owner can sort out. */
    public function attention(): array
    {
        $items = [];
        foreach (Lead::where('mode', 'human')->whereNotIn('stage', ['won', 'lost'])->with('contact', 'conversation')->latest('updated_at')->limit(8)->get() as $lead) {
            $items[] = ['type' => 'handoff', 'text' => ($lead->contact->name ?: $lead->contact->phone).': '.($lead->handoff_reason ?: 'needs you'), 'url' => $lead->conversation ? route('inbox', ['c' => $lead->conversation->id]) : route('leads')];
        }
        if ($n = Approval::where('status', 'pending')->count()) {
            $items[] = ['type' => 'approval', 'text' => "{$n} decision".($n > 1 ? 's' : '').' waiting for your approval', 'url' => route('approvals')];
        }
        if ($n = Order::whereIn('status', ['confirmed', 'packed'])->count()) {
            $items[] = ['type' => 'ship', 'text' => "{$n} order".($n > 1 ? 's' : '').' ready to pack and ship', 'url' => route('orders')];
        }
        if ($n = Ticket::where('status', 'open')->count()) {
            $items[] = ['type' => 'ticket', 'text' => "{$n} open support ticket".($n > 1 ? 's' : ''), 'url' => route('tickets')];
        }
        foreach (Product::where('is_active', true)->where('stock', '<=', 5)->get() as $p) {
            $items[] = ['type' => 'stock', 'text' => "Low stock: {$p->name} ({$p->stock} left)", 'url' => route('catalog')];
        }
        foreach (Channel::where('driver', 'walite')->where('is_active', true)->where('status', '!=', 'connected')->get() as $c) {
            $items[] = ['type' => 'channel', 'text' => "WhatsApp number \"{$c->name}\" is not connected", 'url' => route('channels')];
        }
        if ((string) \App\Pilot\Settings::get('upi_id', '') === '') {
            $items[] = ['type' => 'setup', 'text' => 'Add your UPI ID in Settings so customers can pay online', 'url' => route('settings')];
        }
        if ($n = Message::where('status', 'failed')->where('created_at', '>=', now()->subDay())->count()) {
            $items[] = ['type' => 'failed', 'text' => "{$n} message".($n > 1 ? 's' : '').' failed to send in the last 24 hours', 'url' => route('inbox')];
        }

        return $items;
    }

    public function dailyReport(?Carbon $day = null): Report
    {
        $day = ($day ?? now())->copy();
        $today = $this->numbers($day->copy()->startOfDay(), $day->copy()->endOfDay());
        $week = $this->numbers($day->copy()->subDays(6)->startOfDay(), $day->copy()->endOfDay());
        $insights = $this->ads->insights(30);
        $attention = array_column($this->attention(), 'text');

        $body = [
            'today' => $today,
            'week' => $week,
            'ads' => $insights,
            'attention' => $attention,
            'note' => $this->brain->write('report_note', ['role' => 'office manager', 'numbers' => json_encode(['today' => $today, 'last_7_days' => $week, 'needs_owner' => $attention])]),
        ];

        $report = Report::updateOrCreate(['date' => $day->toDateString(), 'kind' => 'daily'], ['title' => 'Daily report – '.$day->format('d M Y'), 'body' => json_encode($body)]);
        Log::add(Team::get('manager'), 'report', 'Prepared the daily report for '.$day->format('d M'));

        return $report;
    }
}
