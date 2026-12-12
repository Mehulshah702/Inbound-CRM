<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Question;
use App\Models\Task;
use App\Pilot\Accounts\Books;
use App\Pilot\Pipeline;
use Illuminate\Http\Request;

/** My day: one plan for the person signed in — who to answer, call, chase and remind, in that order. */
class MyDayController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user();
        $me = $user->agent;
        $all = $user->is_director || $user->can_do('all_chats');
        $mine = fn ($q) => $all ? $q : $q->where(fn ($w) => $w->where('assigned_agent_id', $me?->id ?? 0)->orWhereNull('assigned_agent_id'));
        $open = fn () => Lead::with('contact', 'conversation')->whereNotIn('stage', Pipeline::CLOSED);

        $reply = Conversation::with('contact', 'lead')->whereNull('archived_at')->where('unread_count', '>', 0)
            ->whereDoesntHave('contact', fn ($c) => $c->whereNotNull('staff_agent_id'))
            ->whereHas('lead', fn ($l) => $mine($l->where('mode', 'human')->whereNotIn('stage', Pipeline::CLOSED)))
            ->orderBy('last_message_at')->limit(8)->get();
        $follow = $mine($open()->where('next_followup_at', '<=', now()->endOfDay()))->orderBy('next_followup_at')->limit(10)->get();
        $hot = $mine($open()->where('temperature', 'hot')->where(fn ($w) => $w->whereNull('last_inbound_at')->orWhere('last_inbound_at', '<', now()->subDay())))->orderBy('last_inbound_at')->limit(8)->get();

        $pis = [];
        if ($user->allows('accounts')) {
            $d = Books::data();
            $parties = collect($d['parties'])->keyBy('id');
            $invoiced = collect($d['invoices'])->groupBy('partyId');
            foreach (array_reverse($d['pis']) as $pi) {
                if (($pi['status'] ?? 'open') !== 'open' || empty($pi['sentAt'])) {
                    continue;
                }
                $sent = \Carbon\Carbon::parse($pi['sentAt']);
                $later = ($invoiced[$pi['partyId'] ?? ''] ?? collect())->first(fn ($iv) => ($iv['date'] ?? '') >= substr($pi['sentAt'], 0, 10));
                if ($later || $sent->gt(now()->subDay())) {
                    continue;
                }
                $p = $parties[$pi['partyId'] ?? ''] ?? [];
                $pis[] = ['number' => $pi['number'] ?? '', 'party' => $p['name'] ?? '', 'phone' => $p['phone'] ?? '', 'total' => (float) ($pi['total'] ?? 0), 'days' => (int) $sent->diffInDays(now()), 'lead' => $pi['pilot']['lead_id'] ?? null];
                if (count($pis) >= 8) {
                    break;
                }
            }
        }
        $money = $user->allows('accounts') ? array_slice(array_values(array_filter(Books::receivables(), fn ($r) => $r['oldest_overdue'] > 0)), 0, 6) : [];
        $tasks = Task::with('agent')->whereIn('status', ['queued', 'working'])
            ->where(fn ($w) => $w->where('agent_id', $me?->id ?? 0)->orWhereHas('agent', fn ($a) => $a->where('type', 'human')->whereNotNull('phone')))
            ->orderByRaw('due_at is null')->orderBy('due_at')->limit(10)->get();

        return view('myday.index', [
            'reply' => $reply, 'follow' => $follow, 'hot' => $hot, 'pis' => $pis, 'money' => $money, 'tasks' => $tasks,
            'questions' => Question::where('status', 'open')->count(), 'all' => $all,
        ]);
    }
}
