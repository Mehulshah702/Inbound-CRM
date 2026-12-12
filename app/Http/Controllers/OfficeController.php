<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Agent;
use App\Models\Approval;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Message;
use App\Models\Order;
use App\Models\Report;
use App\Models\Task;
use App\Pilot\Agents\AdsAnalyst;
use App\Pilot\Agents\Manager;
use App\Pilot\Engine;
use App\Pilot\Log;
use App\Pilot\Orders;
use App\Pilot\Team;
use App\Pilot\WhatsApp\Outbox;
use Illuminate\Http\Request;

class OfficeController extends Controller
{
    public function office(Manager $manager)
    {
        $today = $manager->numbers(now()->startOfDay(), now()->endOfDay());
        $week = $manager->numbers(now()->subDays(6)->startOfDay(), now()->endOfDay());

        // 14-day trend for the chart.
        $trend = [];
        for ($d = 13; $d >= 0; $d--) {
            $day = now()->subDays($d);
            $trend[] = [
                'label' => $day->format('d M'),
                'leads' => Lead::whereDate('created_at', $day->toDateString())->count(),
                'sales' => Order::whereIn('status', AdsAnalyst::PAID)->whereDate('created_at', $day->toDateString())->count(),
            ];
        }

        $funnel = [
            'Leads' => Lead::count(),
            'Engaged' => Lead::whereNotIn('stage', ['new'])->count(),
            // Everything from "Interested" onwards on the pipeline, custom stages included.
            'Qualified' => Lead::whereIn('stage', array_slice(\App\Pilot\Pipeline::keys(), (int) array_search('qualified', \App\Pilot\Pipeline::keys(), true), -1))->count(),
            'Ordered' => Lead::whereIn('stage', ['order_pending', 'won'])->count(),
            'Won' => Lead::where('stage', 'won')->count(),
        ];

        return view('office.index', [
            'agents' => $this->agentsWithStats(),
            'offices' => \App\Models\Department::orderBy('sort')->orderBy('id')->get(),
            'today' => $today, 'week' => $week, 'trend' => $trend, 'funnel' => $funnel,
            'attention' => $manager->attention(),
            'feed' => Activity::with('agent')->latest('id')->limit(14)->get(),
            'report' => Report::where('kind', 'daily')->latest('date')->first(),
        ]);
    }


    /** The 3D office: the team at their desks, with what each one is doing right now. */
    public function floor(Manager $manager)
    {
        // Once: fill every office with the AI employees it needs (the owner asked for a fully staffed office).
        $joined = [];
        if (auth()->user()->allows('team') && \App\Pilot\Settings::get('office_staffed_v1', '') === '' && \App\Models\Department::where('kind', '!=', 'director')->exists()) {
            \App\Pilot\Settings::set('office_staffed_v1', now()->toIso8601String());
            $joined = \App\Pilot\Staffing::hire();
        }
        if ($joined) {
            session()->now('ok', count($joined).' AI employee'.(count($joined) === 1 ? '' : 's').' joined: '.collect($joined)->map(fn ($p) => $p['name'].' ('.$p['title'].', '.$p['office'].')')->implode(', ').'. New ones only work on tasks you give them, unless they hold an automatic job.');
        }
        $today = $manager->numbers(now()->startOfDay(), now()->endOfDay());

        return view('office.floor', [
            'agents' => $this->agentsWithStats(),
            'offices' => \App\Models\Department::orderBy('sort')->orderBy('id')->get(),
            'today' => $today,
            'attention' => $manager->attention(),
            'feed' => Activity::with('agent')->latest('id')->limit(14)->get(),
            'live' => $this->liveState(),
            'notices' => $this->notices(),
            'board' => $this->board($manager),
            'tv' => $this->tv(),
            'call' => self::activeCall(),
        ]);
    }

    /** Add or remove a floor of the 3D building. */
    /** Who would join to fill the empty desks (preview for the "Staff the office" window). */
    public function staffPlan()
    {
        abort_unless(auth()->user()->allows('team'), 403);

        return response()->json(['plan' => \App\Pilot\Staffing::plan()]);
    }

    public function staffHire(Request $request)
    {
        abort_unless($request->user()->allows('team'), 403);
        $keys = array_values(array_filter((array) $request->input('keys', []), 'is_string'));
        $joined = \App\Pilot\Staffing::hire($keys ?: null);

        return response()->json(['ok' => true, 'joined' => $joined]);
    }

    public function floorsSave(Request $request)
    {
        abort_unless($request->user()->allows('team'), 403);
        $n = (int) $request->validate(['floors' => 'required|integer|min:1|max:6'])['floors'];
        $used = (int) \App\Models\Department::whereNotNull('floor')->max('floor');
        if ($n <= $used) {
            return response()->json(['error' => 'An office is placed on floor '.$used.'. Move it to a lower floor first (Team → edit the office).'], 422);
        }
        \App\Pilot\Settings::set('office_floors', (string) $n);

        return response()->json(['ok' => true, 'floors' => $n]);
    }

    /** The call that is on right now (a meeting, or "come to my office"), or null. */
    public static function activeCall(): ?array
    {
        $call = json_decode((string) \App\Pilot\Settings::get('office_call', ''), true);

        return is_array($call) && ($call['until'] ?? 0) > now()->timestamp ? $call : null;
    }

    /** The Director calls people together: everyone (or some) to the meeting room, or to the Director's office. */
    public function call(Request $request)
    {
        if (! $request->user()->can_do('assign_tasks')) {
            return back()->with('err', 'Your role cannot call meetings or give tasks. Ask the Director.');
        }
        $data = $request->validate(['type' => 'required|in:meeting,visit', 'ids' => 'nullable|array', 'ids.*' => 'integer', 'topic' => 'nullable|max:120', 'minutes' => 'required|integer|min:1|max:120', 'task' => 'nullable|max:200']);
        $ids = Agent::when(! empty($data['ids']), fn ($q) => $q->whereIn('id', $data['ids']))->where('enabled', true)->pluck('id')->all();
        if (! $ids) {
            return back()->with('err', 'Choose at least one employee who is on duty.');
        }
        $topic = trim((string) ($data['topic'] ?? '')) ?: ($data['type'] === 'meeting' ? 'Team meeting' : 'Quick word');
        $call = ['id' => uniqid(), 'type' => $data['type'], 'ids' => array_map('intval', $ids), 'topic' => $topic, 'by' => $request->user()->name, 'until' => now()->addMinutes((int) $data['minutes'])->timestamp, 'started' => now()->timestamp];
        \App\Pilot\Settings::set('office_call', json_encode($call));
        $names = Agent::whereIn('id', $ids)->pluck('name');
        $who = count($ids) === Agent::where('enabled', true)->count() ? 'everyone' : $names->take(4)->implode(', ').($names->count() > 4 ? ' and '.($names->count() - 4).' more' : '');
        Log::add($request->user()->agent, 'call', $data['type'] === 'meeting' ? "Called {$who} to the meeting room: {$topic}" : "Asked {$who} to come to the Director's office: {$topic}");

        // A task given in the room: each AI employee who was called gets it.
        $given = 0;
        if (trim((string) ($data['task'] ?? '')) !== '') {
            foreach (Agent::whereIn('id', $ids)->where('type', 'ai')->get() as $agent) {
                Task::create(['agent_id' => $agent->id, 'title' => $data['task'], 'details' => 'Given in '.($data['type'] === 'meeting' ? 'the meeting' : "the Director's office").': '.$topic, 'status' => 'queued', 'source' => 'owner']);
                Log::add($agent, 'task_new', 'Task from the '.($data['type'] === 'meeting' ? 'meeting' : 'Director').': '.$data['task']);
                $given++;
            }
        }
        if ($given) {
            return back()->with('ok', 'They are on their way, and the task is with '.$given.' AI employee'.($given > 1 ? 's' : '').'. Results will be in the Data room.');
        }

        return back()->with('ok', $data['type'] === 'meeting' ? 'Meeting called. The team is walking to the meeting room. Customer replies carry on meanwhile.' : 'They are on their way to your office.');
    }

    /** Saves where rooms, areas and desks were dragged to in the 3D office. An empty layout goes back to automatic. */
    public function layoutSave(Request $request)
    {
        abort_unless($request->user()->allows('team'), 403, 'Only people who manage the team may rearrange the office.');
        $in = (array) $request->input('layout', []);
        $clean = [];
        foreach ($in as $key => $v) {
            if (! preg_match('/^(room:\d+|zone:(pantry|lounge|meeting|play|reception|dataroom|print)|desk:\d+:\d+)$/', (string) $key) || ! is_array($v) || count($v) !== 2 || ! is_numeric($v[0]) || ! is_numeric($v[1])) {
                continue;
            }
            $x = round(max(-80, min(80, (float) $v[0])) * 2) / 2;
            $z = round(max(-80, min(80, (float) $v[1])) * 2) / 2;
            if ($x != 0 || $z != 0) {
                $clean[$key] = [$x, $z];
            }
        }
        \App\Pilot\Settings::set('office_layout', $clean ? json_encode($clean) : '');
        Log::add($request->user()->agent, 'layout', $clean ? 'Rearranged the office' : 'Office layout set back to automatic');

        return response()->json(['ok' => true, 'moved' => count($clean)]);
    }

    /** Saves one employee's own look (face, hair, clothes). Empty = back to the preset. */
    public function avatarSave(Request $request, Agent $agent)
    {
        abort_unless($request->user()->allows('team'), 403);
        if ($request->boolean('reset')) {
            $agent->update(['avatar' => null]);
            Team::flush();

            return response()->json(['ok' => true, 'avatar' => null]);
        }
        $d = $request->validate([
            'fem' => 'required|boolean', 'hair' => 'required|in:short,side,bald,bun,long,bob,pony,curly,turban', 'hair_color' => 'required|integer|min:0|max:9',
            'skin' => 'required|integer|min:0|max:7', 'beard' => 'required|integer|min:0|max:2', 'glasses' => 'required|boolean', 'outfit' => 'required|in:shirt,polo,kurta,blazer',
            'trousers' => 'required|integer|min:0|max:5', 'shoes' => 'required|integer|min:0|max:3', 'height' => 'required|numeric|min:0.9|max:1.1', 'badge' => 'required|boolean', 'watch' => 'required|boolean',
            'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);
        $color = $d['color'];
        unset($d['color']);
        $d['fem'] = (bool) $d['fem'];
        $d['glasses'] = (bool) $d['glasses'];
        $d['badge'] = (bool) $d['badge'];
        $d['watch'] = (bool) $d['watch'];
        $d['height'] = round((float) $d['height'], 2);
        $agent->update(['avatar' => $d, 'color' => $color]);
        Team::flush();

        return response()->json(['ok' => true, 'avatar' => $d, 'color' => $color]);
    }

    public function callEnd(Request $request)
    {
        $call = self::activeCall();
        \App\Pilot\Settings::set('office_call', '');
        if ($call) {
            Log::add($request->user()->agent, 'call', ($call['type'] === 'meeting' ? 'Meeting ended: ' : 'Finished: ').$call['topic']);
            // The office manager writes up the meeting, if there is one on duty.
            $manager = Team::get('manager');
            if ($call['type'] === 'meeting' && $manager?->enabled) {
                Task::create(['agent_id' => $manager->id, 'title' => 'Meeting notes: '.$call['topic'], 'details' => 'Write short notes for the team meeting "'.$call['topic'].'" held just now: where we stand today, what needs attention, and next steps for each desk.', 'status' => 'queued', 'source' => 'owner', 'priority' => 'normal']);
            }
        }

        return back()->with('ok', $call && $call['type'] === 'meeting' ? 'Meeting ended. Everyone is going back to their desks, and the office manager is writing the notes (see Tasks).' : 'Done. Everyone is back to work.');
    }

    /** Short notices for the office notice board and the notice strip. */
    public function notices(): array
    {
        $live = $this->liveState();
        $out = [];
        if (! $live['whatsapp']) {
            $out[] = ['tone' => 'warn', 'text' => 'WhatsApp number not linked', 'url' => route('channels')];
        }
        if ($err = \App\Pilot\Ai\LlmClient::lastError()) {
            $out[] = ['tone' => 'bad', 'text' => 'AI service problem: '.mb_substr($err, 0, 70), 'url' => route('settings').'#ai'];
        } elseif (! $live['ai']) {
            $out[] = ['tone' => 'info', 'text' => 'AI key not added: rule-based mode', 'url' => route('settings').'#ai'];
        }
        if (! $live['catalog']) {
            $out[] = ['tone' => 'warn', 'text' => 'Sample products still in the catalogue', 'url' => route('catalog')];
        }
        $pending = Approval::where('status', 'pending')->count();
        if ($pending) {
            $out[] = ['tone' => 'warn', 'text' => $pending.' approval'.($pending > 1 ? 's' : '').' waiting for you', 'url' => route('approvals')];
        }
        $failed = Engine::failedToday();
        if ($failed) {
            $out[] = ['tone' => 'bad', 'text' => $failed.' message'.($failed > 1 ? 's' : '').' failed to send today', 'url' => route('inbox')];
        }

        return $out;
    }

    /** What the meeting-room TV shows: the real agenda, what people are working on, hand-offs and the latest activity. */
    private function tv(): array
    {
        return [
            // Calendar events come with the Devices add-on; without it the agenda shows follow-ups due today.
            'agenda' => class_exists(\App\Models\CalendarEvent::class)
                ? \App\Models\CalendarEvent::where('starts_at', '>=', now()->subMinutes(20))->where('starts_at', '<=', now()->addDay())->orderBy('starts_at')->limit(4)->get()
                    ->map(fn ($e) => ['t' => $e->starts_at->format('H:i'), 'd' => $e->starts_at->isToday() ? 'Today' : 'Tomorrow', 'title' => mb_substr($e->title, 0, 60)])
                : Lead::with('contact')->whereNotNull('next_followup_at')->whereBetween('next_followup_at', [now()->subMinutes(20), now()->endOfDay()])->orderBy('next_followup_at')->limit(4)->get()
                    ->map(fn ($l) => ['t' => $l->next_followup_at->format('H:i'), 'd' => 'Today', 'title' => 'Follow up '.mb_substr($l->contact?->name ?: $l->contact?->phone ?: 'a lead', 0, 50)]),
            'working' => Task::with('agent')->where('status', 'working')->latest('id')->limit(4)->get()->map(fn ($t) => ['who' => $t->agent?->name, 'title' => mb_substr($t->title, 0, 64)]),
            'handoffs' => Task::with('agent')->where('source', 'agent')->latest('id')->limit(3)->get()->map(fn ($t) => ['to' => $t->agent?->name, 'title' => mb_substr($t->title, 0, 64)]),
            'recent' => Activity::with('agent')->latest('id')->limit(6)->get()->map(fn ($x) => ['who' => $x->agent?->name, 'text' => mb_substr($x->text, 0, 80)]),
            'approvals' => Approval::where('status', 'pending')->count(),
            'hot' => Lead::where('temperature', 'hot')->whereNotIn('stage', ['won', 'lost'])->count(),
            'tickets' => \App\Models\Ticket::where('status', 'open')->count(),
        ];
    }

    /** Numbers shown on the office notice board and the meeting-room TV. */
    private function board(Manager $manager): array
    {
        $t = $manager->numbers(now()->startOfDay(), now()->endOfDay());

        return [
            'leads' => $t['leads'], 'sales' => $t['sales'], 'revenue' => (int) round($t['revenue']), 'ai_messages' => $t['ai_messages'], 'customer_messages' => $t['customer_messages'],
            'to_ship' => $t['to_ship'], 'awaiting_payment' => $t['awaiting_payment'], 'open_chats' => Conversation::where('last_message_at', '>=', now()->subDay())->count(),
            'waiting' => Lead::where('mode', 'human')->whereNotIn('stage', ['won', 'lost'])->count(),
            // The clients sitting in the 3D lounge: who is waiting for a person, longest wait first.
            'waiting_list' => Lead::with('contact', 'conversation')->where('mode', 'human')->whereNotIn('stage', ['won', 'lost'])->orderBy('updated_at')->limit(36)->get()
                ->map(fn ($l) => ['name' => mb_substr($l->contact?->name ?: '+'.$l->contact?->phone, 0, 28), 'chat' => $l->conversation?->id, 'since' => $l->updated_at?->diffForHumans(null, true), 'why' => mb_substr((string) $l->handoff_reason, 0, 80)])->values(),
            'guests' => $this->guests(),
            'documents' => \App\Models\Document::count(), 'tasks_open' => Task::whereIn('status', ['queued', 'working'])->count(),
        ];
    }

    /** People chatting right now: each one is a guest in the 3D office. A chat that went quiet (or closed) leaves. */
    private function guests(): array
    {
        $own = \App\Pilot\Presence::ownerPhones();
        $list = Conversation::with('contact', 'lead.assignee')->whereNull('archived_at')
            ->where(fn ($q) => $q->where('last_message_at', '>=', now()->subMinutes(20))
                ->orWhereHas('lead', fn ($l) => $l->where('mode', 'human')->whereNotIn('stage', ['won', 'lost'])))
            ->orderByDesc('last_message_at')->limit(40)->get()
            ->filter(fn ($c) => $c->contact && ! in_array(substr(preg_replace('/\D+/', '', (string) $c->contact->phone), -10), $own, true) && ! $c->contact->blocked_at);
        $fallback = \App\Pilot\Team::forIntent('general')?->id;
        $rows = $list->map(function ($c) use ($fallback) {
            $lead = $c->lead;
            $waiting = $lead && $lead->mode === 'human' && ! in_array($lead->stage, ['won', 'lost']);
            $msgs = $c->messages()->orderByDesc('id')->limit(12)->get(['id', 'direction', 'sender', 'agent_id', 'type', 'body', 'media_name', 'meta', 'created_at']);
            $in = $msgs->firstWhere('direction', 'in');
            $out = $msgs->firstWhere('direction', 'out');
            // Who sits across the desk from this customer: the person or AI employee the chat is given to, else whoever answered last.
            $agentId = $lead?->assigned_agent_id ?: ($msgs->where('direction', 'out')->whereNotNull('agent_id')->first()?->agent_id) ?: ($waiting ? null : $fallback);
            $short = fn ($m) => $m ? mb_substr(trim($m->type === 'text' || ! $m->type ? (string) $m->body : $m->label()), 0, 90) : null;

            return ['id' => $c->id, 'name' => mb_substr($c->contact->name ?: '+'.$c->contact->phone, 0, 28), 'chat' => $c->id, 'waiting' => $waiting,
                'with' => $lead?->assignee?->name, 'why' => $waiting ? mb_substr((string) $lead->handoff_reason, 0, 80) : mb_substr((string) $c->last_preview, 0, 80),
                'since' => $c->last_message_at?->diffForHumans(null, true), 'agent' => $agentId,
                'last_in' => $short($in), 'last_in_id' => $in?->id, 'last_out' => $short($out), 'last_out_id' => $out?->id,
                'turn' => $msgs->first()?->direction === 'in' ? 'customer' : 'agent', 'stage' => $lead ? \App\Pilot\Pipeline::label($lead->stage, $lead->pipeline) : null, 'lead' => $lead?->id];
        })->sortByDesc('waiting')->values()->take(32)->all();

        return array_values($rows);
    }

    /** Read-only live feed of the office for a wall screen or another system. Opened with the token from Settings. */
    public function liveApi(Request $request, Manager $manager)
    {
        $token = (string) \App\Pilot\Settings::get('api_token', '');
        abort_if($token === '' || ! hash_equals($token, (string) $request->query('token', $request->bearerToken() ?? '')), 401, 'Wrong or missing token.');

        return response()->json([
            'business' => \App\Pilot\Settings::get('business_name'),
            'time' => now()->toIso8601String(),
            'today' => $this->board($manager),
            'notices' => collect($this->notices())->map(fn ($n) => ['tone' => $n['tone'], 'text' => $n['text']]),
            'employees' => $this->agentsWithStats()->map(fn ($a) => [
                'id' => $a->id, 'name' => $a->name, 'title' => $a->title, 'type' => $a->type, 'office' => $a->department?->name ?? 'Reception',
                'state' => ! $a->present ? ($a->isHuman() ? 'away' : 'off') : ($a->live ? 'working' : 'free'),
                'doing' => $a->status_text, 'actions_today' => $a->today_actions, 'waiting' => $a->queued,
            ])->values(),
            'activity' => Activity::with('agent')->latest('id')->limit(20)->get()->map(fn ($x) => ['who' => $x->agent?->name, 'text' => $x->text, 'at' => $x->created_at?->toIso8601String()]),
        ])->header('Access-Control-Allow-Origin', '*');
    }

    /** What still stands between this install and real customers. */
    private function liveState(): array
    {
        return [
            'whatsapp' => \App\Models\Channel::where('driver', 'walite')->where('status', 'connected')->where('is_active', true)->exists(),
            'ai' => \App\Pilot\Ai\LlmClient::provider() !== 'local',
            'catalog' => \App\Models\Product::where('is_active', true)->where('description', 'not like', 'SAMPLE%')->exists(),
        ];
    }

    /** Small JSON card for one employee, shown when you click them in the office. */
    public function peek(Agent $agent)
    {
        return response()->json([
            'id' => $agent->id, 'name' => $agent->name, 'title' => $agent->title, 'persona' => $agent->persona, 'type' => $agent->type,
            'enabled' => $agent->enabled, 'status' => $agent->status_text ?: 'Ready for work',
            'chats' => $agent->isHuman() ? Lead::with('contact')->where('assigned_agent_id', $agent->id)->where('mode', 'human')->whereNotIn('stage', ['won', 'lost'])->latest('updated_at')->limit(5)->get()->map(fn ($l) => ['title' => $l->contact?->name ?: $l->contact?->phone, 'status' => $l->handoff_reason]) : [],
            'last_active' => $agent->last_active_at?->diffForHumans(),
            'actions_today' => Activity::where('agent_id', $agent->id)->where('created_at', '>=', today())->count(),
            'messages_week' => Message::where('agent_id', $agent->id)->where('created_at', '>=', now()->subDays(7))->count(),
            'tasks' => Task::where('agent_id', $agent->id)->whereIn('status', ['queued', 'working'])->latest('id')->limit(5)->get(['id', 'title', 'status']),
            'recent' => Activity::where('agent_id', $agent->id)->latest('id')->limit(8)->get()->map(fn ($x) => ['text' => $x->text, 'ago' => $x->created_at?->diffForHumans(null, true)]),
            'results' => \App\Models\Document::where('agent_id', $agent->id)->latest('id')->limit(4)->get()->map(fn ($d) => ['title' => $d->title, 'ago' => $d->created_at->diffForHumans(null, true), 'url' => route('dataroom.show', $d)]),
            'url' => route('agent', $agent),
        ]);
    }

    private function agentsWithStats()
    {
        return Agent::with('user', 'department')->orderBy('department_id')->orderBy('id')->get()->each(function ($a) {
            $a->today_actions = Activity::where('agent_id', $a->id)->where('created_at', '>=', today())->count();
            $a->queued = Task::where('agent_id', $a->id)->whereIn('status', ['queued', 'working'])->count();
            if ($a->isHuman()) {
                // A person is "at their desk" while Pilot is open on their screen, and "working" when chats are waiting for them.
                $here = (bool) $a->user?->last_seen_at?->gt(now()->subMinutes(2));
                $chats = Lead::where('mode', 'human')->whereNotIn('stage', ['won', 'lost'])
                    ->where(fn ($q) => $q->where('assigned_agent_id', $a->id)->when($a->user?->is_director, fn ($x) => $x->orWhereNull('assigned_agent_id')))->count();
                $a->queued = $chats;
                $a->present = $a->enabled && $here;
                $a->live = $a->present && $chats > 0;
                $a->status_text = ! $here ? 'Away' : ($chats ? "Handling {$chats} chat".($chats > 1 ? 's' : '') : 'At the desk');
            } else {
                $a->present = (bool) $a->enabled;
                $a->live = $a->enabled && $a->last_active_at && $a->last_active_at->gt(now()->subMinutes(2));
            }
        });
    }

    /** Called every few seconds by open screens: keeps the office working and returns live counters. */
    public function pulse(Engine $engine, Request $request, Manager $manager)
    {
        // The background engine (pilot:run) does the work rounds. A page poll only runs one itself when that engine
        // has not reported for 30 seconds; before, every poll ran a full round (AI replies, outreach) and took up to 18 s.
        $beat = (int) \Illuminate\Support\Facades\Cache::get('pilot-engine-beat', 0);
        $stats = $beat >= time() - 30 ? (array) \Illuminate\Support\Facades\Cache::get('pilot-engine-stats', []) : $engine->tick();
        $feed = Activity::with('agent')->latest('id')->limit(14)->get();

        return response()->json([
            'stats' => $stats,
            'health' => \App\Pilot\Health::snapshot(),
            'unread' => (int) Conversation::sum('unread_count'),
            'approvals' => Approval::where('status', 'pending')->count(),
            'questions' => \App\Models\Question::where('status', 'open')->count(),
            'needs_you' => Lead::where('mode', 'human')->whereNotIn('stage', ['won', 'lost'])->count(),
            'last_activity' => $feed->first()?->id ?? 0,
            'call' => self::activeCall() ?? false,
            'print' => class_exists(\App\Models\PrintJob::class) && ($pj = \App\Models\PrintJob::whereIn('status', ['sent', 'saved', 'manual'])->latest('id')->first()) ? ['id' => $pj->id, 'agent_id' => $pj->agent_id, 'status' => $pj->status, 'title' => $pj->title, 'age' => $pj->created_at->diffInSeconds(now())] : null,
            'finished' => ($done = Task::with('agent')->whereIn('status', ['done', 'failed'])->where('source', '!=', 'system')->where('finished_at', '>=', now()->subMinutes(3))->latest('finished_at')->first())
                ? ['id' => $done->id, 'ok' => $done->status === 'done', 'who' => $done->agent?->name, 'title' => $done->title, 'url' => $done->document_id ? route('dataroom.show', $done->document_id) : route('tasks')] : null,
            'board' => $request->boolean('feed') ? $this->board($manager) : null,
            'notices' => $request->boolean('feed') ? $this->notices() : null,
            'feed' => $request->boolean('feed') ? view('office._feed', ['feed' => $feed])->render() : null,
            'tv' => $request->boolean('feed') ? $this->tv() : null,
            'agents' => $request->boolean('feed') ? $this->agentsWithStats()->map(fn ($a) => ['id' => $a->id, 'live' => $a->live, 'enabled' => (bool) $a->present, 'status' => $a->status_text, 'actions' => $a->today_actions, 'queued' => $a->queued,
                'tasks' => Task::where('agent_id', $a->id)->whereIn('status', ['working', 'queued'])->orderByRaw("status = 'working' desc")->orderBy('id')->limit(3)->get(['title', 'status'])->map(fn ($t) => ['t' => mb_substr($t->title, 0, 70), 's' => $t->status]),
                'done' => Task::where('agent_id', $a->id)->where('status', 'done')->where('finished_at', '>=', today())->count()]) : null,
        ]);
    }

    public function agent(Agent $agent)
    {
        return view('office.agent', [
            'agent' => $agent,
            'tasks' => Task::where('agent_id', $agent->id)->latest('id')->limit(30)->get(),
            'feed' => Activity::where('agent_id', $agent->id)->latest('id')->limit(40)->get(),
            'stats' => [
                'Actions today' => Activity::where('agent_id', $agent->id)->where('created_at', '>=', today())->count(),
                'Messages sent (7 days)' => Message::where('agent_id', $agent->id)->where('created_at', '>=', now()->subDays(7))->count(),
                'Tasks done' => Task::where('agent_id', $agent->id)->where('status', 'done')->count(),
            ],
        ]);
    }

    public function agentUpdate(Request $request, Agent $agent)
    {
        $data = $request->validate(['name' => 'required|max:60', 'title' => 'required|max:80', 'persona' => 'nullable|max:2000']);
        $agent->update($data + ['enabled' => $request->boolean('enabled')]);
        Team::flush();

        return back()->with('ok', $agent->name.' updated.');
    }

    public function tasks(Request $request)
    {
        $f = $request->query('f', 'all');
        $tasks = Task::with('agent', 'nextAgent', 'parent.agent')->where('source', '!=', 'system')
            ->when($f === 'working', fn ($q) => $q->whereIn('status', ['queued', 'working']))
            ->when($f === 'done', fn ($q) => $q->where('status', 'done'))
            ->when($f === 'failed', fn ($q) => $q->where('status', 'failed'))
            ->when($f === 'waiting', fn ($q) => $q->whereIn('id', \App\Models\AgentAction::where('status', 'waiting')->select('task_id')))
            ->latest('id')->limit(200)->get();
        $open = $request->query('t') ? Task::with('agent', 'nextAgent', 'parent.agent', 'document')->find($request->query('t')) : $tasks->first();

        return view('office.tasks', [
            'agents' => Agent::orderBy('id')->get(), 'tasks' => $tasks, 'open' => $open, 'f' => $f,
            'counts' => ['working' => Task::whereIn('status', ['queued', 'working'])->where('source', '!=', 'system')->count(), 'waiting' => \App\Models\AgentAction::where('status', 'waiting')->distinct('task_id')->count('task_id'), 'failed' => Task::where('status', 'failed')->where('source', '!=', 'system')->where('created_at', '>=', now()->subDays(7))->count()],
            'actions' => $open ? \App\Models\AgentAction::with('lead.contact')->where('task_id', $open->id)->orderBy('id')->get() : collect(),
            'approvals' => $open ? \App\Models\Approval::where('type', 'action')->where('status', 'pending')->get()->filter(fn ($a) => ($a->payload['task_id'] ?? null) == $open->id) : collect(),
            'html' => $open && $open->result ? \App\Pilot\DataRoom::html($open->result) : null,
            'children' => $open ? Task::with('agent')->where('parent_task_id', $open->id)->get() : collect(),
        ]);
    }

    /** Run a task again (after fixing the AI key, for example). */
    public function taskRetry(Task $task)
    {
        $task->update(['status' => 'queued', 'result' => null, 'finished_at' => null, 'due_at' => null]);
        Log::add($task->agent, 'task_new', 'Trying again: '.$task->title);

        return redirect()->route('tasks', ['t' => $task->id])->with('ok', $task->agent?->name.' will try again in a few seconds.');
    }

    /** "Tell your team": one sentence from the top bar goes to the employee best suited for it. */
    public function command(Request $request)
    {
        // "I'm leaving, back at 5" / "I'm at office" go to the assistant, whatever the role.
        if (($p = \App\Pilot\Presence::parse((string) $request->input('text'))) && ($me = $request->user()->agent)) {
            $text = $p['state'] === 'away' ? \App\Pilot\Presence::leave($me, $p['back_at'], $p['note']) : \App\Pilot\Presence::arrive($me);

            return response()->json(['ok' => true, 'text' => $text, 'presence' => \App\Pilot\Presence::state($me), 'long' => true]);
        }
        if (! $request->user()->can_do('assign_tasks')) {
            return response()->json(['error' => 'Your role cannot give tasks. Ask the Director.'], 403);
        }
        $data = $request->validate(['text' => 'required|max:1000']);
        // "Find leads / dealers / shops in Vadodara": the lead map does this live, on the real map.
        $t = $data['text'];
        if ($request->user()->allows('sales') && mb_strlen($t) < 200
            && preg_match('/\b(find|search|dhundho|dhoondo|shodho|look for|get)\b/iu', $t)
            && preg_match('/\b(leads?|dealers?|shops?|stores?|traders?|retailers?|distributors?|wholesalers?|buyers?|customers?|businesses|companies|factories|clinics?|hospitals?|schools?)\b/iu', $t)
            && preg_match('/\b(in|from|near|around|me|mein|ma)\s+\p{L}/iu', $t)) {
            return response()->json(['ok' => true, 'text' => 'Opening the lead map…', 'go' => route('leadmap', ['q' => $t])]);
        }
        $agent = Team::route($data['text']);
        if (! $agent) {
            return response()->json(['error' => 'No AI employee is on duty. Switch one on under Team.'], 422);
        }
        $task = Task::create(['agent_id' => $agent->id, 'title' => mb_substr($data['text'], 0, 200), 'details' => mb_strlen($data['text']) > 200 ? $data['text'] : null, 'status' => 'queued', 'source' => 'owner']);
        Log::add($agent, 'task_new', 'New task from '.$request->user()->name.': '.$task->title);

        return response()->json(['ok' => true, 'text' => $agent->name.' ('.$agent->title.') is on it.', 'url' => route('tasks', ['t' => $task->id])]);
    }

    public function taskStore(Request $request)
    {
        if (! $request->user()->can_do('assign_tasks')) {
            return back()->with('err', 'Your role cannot give tasks. Ask the Director.');
        }
        $data = $request->validate([
            'agent_id' => 'nullable|exists:agents,id', 'agent_ids' => 'nullable|array', 'agent_ids.*' => 'exists:agents,id',
            'title' => 'required|max:200', 'details' => 'nullable|max:4000', 'kind' => 'nullable|in:auto,research,write,analyse',
            'priority' => 'in:low,normal,high', 'repeat' => 'nullable|in:daily,weekly', 'due_at' => 'nullable|date',
            'next_agent_id' => 'nullable|exists:agents,id', 'next_instructions' => 'nullable|max:1000',
        ]);
        $ids = array_values(array_unique(array_filter(array_merge((array) ($data['agent_ids'] ?? []), [$data['agent_id'] ?? null]))));
        if (! $ids) {
            return back()->with('err', 'Choose who should do the task.');
        }
        $names = [];
        foreach (Agent::whereIn('id', $ids)->get() as $agent) {
            if ($agent->isHuman()) {
                continue; // people are asked in person or by chat; tasks here are for the AI team
            }
            $task = Task::create([
                'agent_id' => $agent->id, 'title' => $data['title'], 'details' => $data['details'] ?? null, 'kind' => $data['kind'] ?? 'auto',
                'priority' => $data['priority'] ?? 'normal', 'repeat' => $data['repeat'] ?? null, 'due_at' => $data['due_at'] ?? null,
                'next_agent_id' => ($data['next_agent_id'] ?? null) && (int) $data['next_agent_id'] !== $agent->id ? $data['next_agent_id'] : null,
                'next_instructions' => $data['next_instructions'] ?? null, 'status' => 'queued', 'source' => 'owner',
            ]);
            Log::add($agent, 'task_new', 'New task from you: '.$task->title);
            $names[] = $agent->name;
        }
        if (! $names) {
            return back()->with('err', 'Tasks here are done by AI employees. Choose at least one AI employee.');
        }

        return back()->with('ok', 'Task given to '.implode(', ', $names).'. It starts within a few seconds; the result will be in the Data room.');
    }

    public function taskDelete(Task $task)
    {
        $task->delete();

        return back()->with('ok', 'Task removed.');
    }

    public function approvals()
    {
        return view('office.approvals', [
            'pending' => Approval::with('agent')->where('status', 'pending')->latest('id')->get(),
            'done' => Approval::with('agent')->where('status', '!=', 'pending')->latest('decided_at')->limit(30)->get(),
        ]);
    }

    public function decide(Request $request, Approval $approval)
    {
        if (! $request->user()->can_do('approve')) {
            return back()->with('err', 'Your role cannot approve. The Director or a manager has to decide this one.');
        }
        $approve = $request->input('decision') === 'approve';
        if ($approval->status !== 'pending') {
            return back();
        }
        $approval->update(['status' => $approve ? 'approved' : 'rejected', 'decided_at' => now()]);
        $p = $approval->payload ?? [];

        if ($approval->type === 'discount' && ($lead = Lead::find($p['lead_id'] ?? 0)) && ($conversation = Conversation::find($p['conversation_id'] ?? 0))) {
            if ($approve) {
                $lead->update(['memory' => array_merge($lead->memory ?? [], ['approved_discount' => (int) $p['percent'], 'discount' => (int) $p['percent']])]);
                Outbox::queue($conversation, "Good news! I checked with my manager and we can give you {$p['percent']}% off on this order. Shall I book it for you?", 'ai', Team::get('sales'));
            } else {
                Outbox::queue($conversation, 'I checked with my manager. We are not able to go that low, but the current price is already our best. Shall I book it for you?', 'ai', Team::get('sales'));
            }
        }
        if ($approval->type === 'action') {
            if ($approve) {
                $result = \App\Pilot\Actions\Actions::runApproved($approval);
                Log::add(Team::get('manager'), 'decision', 'You approved: '.$approval->title.'. '.$result);

                return back()->with('ok', 'Approved. '.$result);
            }
            \App\Models\AgentAction::where('task_id', $p['task_id'] ?? null)->where('status', 'waiting')->where('lead_id', $p['input']['lead_id'] ?? null)->update(['status' => 'refused', 'result' => 'You said no']);
        }
        if ($approval->type === 'payment_proof' && $approve && ($order = Order::find($p['order_id'] ?? 0))) {
            Orders::markPaid($order);
        }

        Log::add(Team::get('manager'), 'decision', 'You '.($approve ? 'approved' : 'rejected').': '.$approval->title);

        return back()->with('ok', $approve ? 'Approved. The team is acting on it.' : ($approval->type === 'discount' ? 'Rejected. The customer has been told politely.' : 'Rejected.'));
    }

    public function reports()
    {
        return view('office.reports', ['reports' => Report::latest('date')->limit(30)->get()]);
    }

    public function reportNow(Manager $manager)
    {
        $manager->dailyReport();

        return back()->with('ok', 'Report refreshed.');
    }
}
