<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Agent;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\LeadMapSearch;
use App\Models\ProspectList;
use App\Models\Task;
use App\Pilot\Leads\Outreach;
use App\Pilot\Settings;
use Illuminate\Support\Facades\Cache;

/** Live work: everything the office is doing right now, on one page you can keep open in its own tab. */
class LiveController extends Controller
{
    public function index()
    {
        return view('live.index');
    }

    public function data()
    {
        $beat = (int) Cache::get('pilot-engine-beat', 0);
        $agents = Agent::where('enabled', true)->get(['id', 'name', 'title', 'type', 'status_text', 'updated_at'])->keyBy('id');

        $searches = LeadMapSearch::where(fn ($q) => $q->where('status', 'running')->orWhere('updated_at', '>=', now()->subMinutes(30)))->latest('id')->limit(6)->get()
            ->map(fn ($s) => ['id' => $s->id, 'text' => $s->text, 'status' => $s->stale() ? 'stopped' : $s->status, 'found' => count((array) $s->items),
                'steps' => collect((array) $s->steps)->map(fn ($v, $k) => ['k' => $k, 'state' => $v[0] ?? '', 'note' => $v[1] ?? ''])->values(),
                'url' => route('leadmap', ['s' => $s->id]), 'when' => $s->updated_at?->diffForHumans()]);

        $lists = ProspectList::where('outreach', 'sending')->with('agent:id,name')->get()->map(function ($l) {
            $w = Outreach::waiting($l);
            $total = $l->prospects()->count();

            return ['id' => $l->id, 'name' => $l->name, 'agent' => $l->agent?->name, 'queued' => $w['queued'], 'sent' => $l->prospects()->where('status', 'contacted')->count(),
                'today' => $l->prospects()->where('sent_at', '>=', today())->count(), 'per_day' => $l->per_day, 'total' => $total, 'waiting' => $w['text'], 'next' => $w['next'],
                'url' => route('leadfinder', ['list' => $l->id])];
        });

        $kick = Lead::where('mode', 'ai')->where('memory', 'like', '%"kickoff":%')->with('contact:id,name,phone')->orderBy('updated_at')->limit(8)->get();
        $kickCount = Lead::where('mode', 'ai')->where('memory', 'like', '%"kickoff":%')->count();

        $tasks = Task::whereIn('status', ['queued', 'working'])->orderByRaw("status = 'working' desc")->orderBy('due_at')->limit(10)->get(['id', 'agent_id', 'title', 'status', 'due_at']);

        return response()->json([
            'now' => now()->format('g:i:s A'),
            'engine' => ['alive' => $beat && time() - $beat < 30, 'ago' => $beat ? time() - $beat : null, 'stats' => Cache::get('pilot-engine-stats', [])],
            'ai_on' => Settings::get('ai_replies', '1') === '1', 'hours' => Settings::withinWorkHours(), 'work' => Settings::get('work_start').'–'.Settings::get('work_end'),
            'working' => $agents->filter(fn ($a) => $a->status_text && ! preg_match('/^(ready for work|idle)/i', $a->status_text) && $a->updated_at && $a->updated_at->gt(now()->subMinutes(20)))->map(fn ($a) => ['name' => $a->name, 'title' => $a->title, 'text' => $a->status_text])->values(),
            'replies_due' => Conversation::whereNotNull('reply_due_at')->count(),
            'searches' => $searches,
            'outreach' => $lists,
            'startai' => ['count' => $kickCount, 'next' => $kick->map(fn ($l) => ['id' => $l->id, 'name' => $l->contact?->name ?: ($l->contact?->phone ? '+'.$l->contact->phone : 'Lead'),
                'goal' => ((array) $l->memory)['kickoff']['goal'] ?? '', 'agent' => $agents[$l->assigned_agent_id]->name ?? null, 'url' => route('leads.show', $l)])],
            'tasks' => $tasks->map(fn ($t) => ['id' => $t->id, 'title' => $t->title, 'status' => $t->status, 'agent' => $agents[$t->agent_id]->name ?? null, 'due' => $t->due_at?->diffForHumans()]),
            'feed' => Activity::latest('id')->limit(40)->get(['id', 'agent_id', 'lead_id', 'type', 'text', 'created_at'])->map(fn ($a) => ['id' => $a->id, 'who' => $agents[$a->agent_id]->name ?? 'Pilot',
                'type' => $a->type, 'text' => $a->text, 'at' => $a->created_at?->format('g:i A'), 'ago' => $a->created_at?->diffForHumans(null, true, true),
                'url' => $a->lead_id ? route('leads.show', $a->lead_id) : null]),
        ]);
    }
}
