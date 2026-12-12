<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\AgentAction;
use App\Models\DirectorReport;
use App\Models\Task;
use App\Pilot\Ai\Brain;
use App\Pilot\Ai\LlmClient;
use App\Pilot\DataCenter;
use App\Pilot\Log;
use App\Pilot\Settings;
use Illuminate\Http\Request;

/** Director tools: reports from employees, talking to an employee face to face, and the data center lock. */
class DirectorController extends Controller
{
    // ── reports ─────────────────────────────────────────────────────────────

    /** Reports sent to me: the Director gets every report addressed to nobody in particular, others get their own team's. */
    private function myReports(Request $request)
    {
        $user = $request->user();
        $me = $user->agent?->id;

        // The Director sees every report; a manager sees the reports of the people who report to them.
        return DirectorReport::query()->when(! $user->is_director, fn ($q) => $q->where('to_agent_id', $me ?: -1));
    }

    public function reports(Request $request)
    {
        $list = (clone $this->myReports($request))->with('agent', 'task')->latest('id')->limit(30)->get();

        return response()->json([
            'unread' => (clone $this->myReports($request))->whereNull('read_at')->count(),
            'presence' => \App\Pilot\Presence::state($request->user()->agent),
            'reports' => $list->map(fn ($r) => [
                'id' => $r->id, 'kind' => $r->kind, 'title' => $r->title, 'summary' => $r->summary, 'read' => (bool) $r->read_at,
                'who' => $r->agent?->name, 'role' => $r->agent?->title, 'color' => $r->agent?->color, 'agent_id' => $r->agent_id,
                'ago' => $r->created_at->diffForHumans(null, true), 'url' => $r->task_id ? route('tasks', ['t' => $r->task_id]) : null,
            ]),
        ]);
    }

    /** "I'm leaving" / "I'm back" from the top bar button. */
    public function presence(Request $request)
    {
        $data = $request->validate(['state' => 'required|in:away,in', 'back_at' => 'nullable|date_format:H:i', 'back_day' => 'nullable|in:today,tomorrow', 'note' => 'nullable|max:140']);
        $me = $request->user()->agent;
        if (! $me) {
            return response()->json(['error' => 'Your login is not linked to an employee yet. Ask the Director to add you under Team.'], 422);
        }
        if ($data['state'] === 'in') {
            $text = \App\Pilot\Presence::arrive($me);
        } else {
            $back = null;
            if (! empty($data['back_at'])) {
                [$h, $m] = array_map('intval', explode(':', $data['back_at']));
                $back = (($data['back_day'] ?? 'today') === 'tomorrow' ? now()->addDay() : now())->setTime($h, $m);
                if ($back->isPast()) {
                    $back->addDay();
                }
            }
            $text = \App\Pilot\Presence::leave($me, $back, (string) ($data['note'] ?? ''));
        }

        return response()->json(['ok' => true, 'text' => $text, 'presence' => \App\Pilot\Presence::state($me)]);
    }

    public function reportsRead(Request $request)
    {
        $q = $this->myReports($request)->whereNull('read_at');
        if ($request->filled('id')) {
            $q->whereKey((int) $request->input('id'));
        }
        $q->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    // ── talking to an employee ──────────────────────────────────────────────

    /**
     * The Director walks up to an employee and talks. An AI employee answers in character; when the Director asks for
     * something to be done, it becomes a task for that employee. A person gets the message as a task in their list.
     */
    public function talk(Request $request, Agent $agent, Brain $brain, LlmClient $llm)
    {
        $d = $request->validate(['text' => 'required|max:1500', 'history' => 'nullable|array|max:20', 'history.*.role' => 'in:me,them', 'history.*.text' => 'max:1500']);
        $user = $request->user();
        $text = trim($d['text']);
        $boss = $user->name;
        $working = Task::where('agent_id', $agent->id)->whereIn('status', ['queued', 'working'])->orderBy('id')->limit(4)->pluck('title')->all();
        $doneToday = Task::where('agent_id', $agent->id)->where('status', 'done')->where('finished_at', '>=', today())->pluck('title')->all();

        if ($agent->isHuman()) {
            $task = Task::create(['agent_id' => $agent->id, 'title' => mb_substr($text, 0, 200), 'details' => "Said by {$boss} in the office.", 'status' => 'queued', 'source' => 'owner']);
            Log::add($agent, 'task_new', "{$boss} asked {$agent->name}: ".mb_substr($text, 0, 120));

            return response()->json(['reply' => "Noted. {$agent->name} will see this in their task list and report back to you when it is done.", 'task' => ['id' => $task->id, 'title' => $task->title, 'url' => route('tasks', ['t' => $task->id])]]);
        }

        $reply = null;
        $newTask = null;
        if ($brain->mode() !== 'local') {
            $history = collect($d['history'] ?? [])->map(fn ($h) => ['role' => $h['role'] === 'me' ? 'user' : 'assistant', 'content' => (string) $h['text']])->all();
            $history[] = ['role' => 'user', 'content' => $text];
            $system = "You are {$agent->name}, {$agent->title} at the business below, an AI employee who works in the company's office. "
                ."The Director, {$boss}, has walked up to your desk and is talking to you face to face. Answer like a real, friendly colleague: short, natural, in the Director's language (Hinglish if they write Hinglish).\n"
                .($agent->persona ? "Your job: {$agent->persona}\n" : '')
                .($agent->job() ? 'Your automatic job: '.(\App\Pilot\Team::JOBS[$agent->job()] ?? $agent->job())."\n" : '')
                .'Working on now: '.($working ? implode('; ', $working) : 'nothing in the queue')."\n"
                .'Finished today: '.($doneToday ? implode('; ', array_slice($doneToday, -5)) : 'nothing yet')."\n\n"
                .\App\Pilot\Ai\Style::TEAM."\n\n"
                .Brain::businessBrief($text)."\n\n"
                ."If the Director asks you to DO something (send, find, prepare, follow up, call, write, check, research…), accept it as a task. "
                ."Answer with ONE JSON object only: {\"reply\":\"what you say\",\"task\":null or {\"title\":\"short task title\",\"details\":\"what exactly to do\"}}. "
                ."Never invent numbers or facts about the business; say you will check.";
            try {
                $out = LlmClient::json($llm->complete($system, $history, 700));
                $reply = trim((string) ($out['reply'] ?? ''));
                if (! empty($out['task']['title'])) {
                    $newTask = ['title' => mb_substr((string) $out['task']['title'], 0, 200), 'details' => mb_substr((string) ($out['task']['details'] ?? ''), 0, 2000)];
                }
            } catch (\Throwable $e) {
                $reply = null;
            }
        }
        if ($reply === null || $reply === '') {
            // Without an AI service: requests become tasks, questions get a status answer.
            $asks = (bool) preg_match('/^(please |pls |kindly )?(send|call|create|make|find|check|follow|prepare|write|add|share|give|do|update|research|collect|book|remind|draft|post|reply|contact|message|whatsapp|print|email|list|plan|schedule)\b|\b(kar do|karo|bhejo|bhej do|banao|dekho|check karo|follow up)\b/i', $text);
            if ($asks) {
                $newTask = ['title' => mb_substr($text, 0, 200), 'details' => "Asked by {$boss} in the office."];
                $reply = "Sure, I'll start on it right away and report back to you when it's done.";
            } else {
                $reply = $working ? 'Right now I am working on: '.implode('; ', array_slice($working, 0, 2)).'. '.(count($doneToday) ? 'Today I finished '.count($doneToday).' task'.(count($doneToday) === 1 ? '' : 's').'.' : '') : 'My queue is clear at the moment. Give me something to do!';
            }
        }
        $taskOut = null;
        if ($newTask) {
            if (! $user->can_do('assign_tasks')) {
                $reply .= ' (Your role cannot give tasks, so I have not started it.)';
            } else {
                $task = Task::create(['agent_id' => $agent->id, 'title' => $newTask['title'], 'details' => trim($newTask['details']."\n\nAsked by {$boss} face to face in the office.\nTheir words: {$text}"), 'status' => 'queued', 'source' => 'owner']);
                Log::add($agent, 'task_new', "{$boss} asked in person: ".$task->title);
                $taskOut = ['id' => $task->id, 'title' => $task->title, 'url' => route('tasks', ['t' => $task->id])];
            }
        }

        return response()->json(['reply' => $reply, 'task' => $taskOut]);
    }

    /** What an employee is doing, for the talk panel. */
    public function brief(Agent $agent)
    {
        return response()->json([
            'name' => $agent->name, 'title' => $agent->title, 'type' => $agent->type, 'status' => $agent->status_text,
            'working' => Task::where('agent_id', $agent->id)->whereIn('status', ['queued', 'working'])->orderBy('id')->limit(4)->get(['id', 'title', 'status']),
            'done_today' => Task::where('agent_id', $agent->id)->where('status', 'done')->where('finished_at', '>=', today())->count(),
            'actions_today' => AgentAction::where('agent_id', $agent->id)->where('created_at', '>=', today())->count(),
            'reports_to' => $agent->reportsTo?->name ?? 'the Director',
        ]);
    }

    // ── discussion: talk with several employees at once ───────────────────

    /**
     * One round of a discussion. The Director says something; each AI employee in the room answers in turn.
     * With "wrap": the minutes are written, saved in the Data room, and the action items become tasks.
     */
    public function discuss(Request $request, Brain $brain, LlmClient $llm)
    {
        $d = $request->validate(['ids' => 'required|array|min:1|max:8', 'ids.*' => 'integer|exists:agents,id', 'topic' => 'nullable|max:200', 'text' => 'nullable|max:2000',
            'transcript' => 'nullable|array|max:60', 'transcript.*.who' => 'max:60', 'transcript.*.text' => 'max:2000', 'wrap' => 'boolean']);
        $user = $request->user();
        $agents = Agent::whereIn('id', $d['ids'])->get();
        $topic = trim((string) ($d['topic'] ?? '')) ?: 'Team discussion';
        $lines = collect($d['transcript'] ?? [])->map(fn ($t) => ($t['who'] ?? '?').': '.($t['text'] ?? ''))->all();
        $text = trim((string) ($d['text'] ?? ''));
        if ($text !== '') {
            $lines[] = $user->name.' (Director): '.$text;
        }
        $roster = $agents->map(fn ($a) => "{$a->id}={$a->name} ({$a->title}".($a->isHuman() ? ', person' : ', AI').')')->implode('; ');
        $ai = $brain->mode() !== 'local';

        if ($request->boolean('wrap')) {
            $summary = null;
            $actions = [];
            if ($ai) {
                try {
                    $out = LlmClient::json($llm->complete(
                        "You write short, clear meeting minutes for {$user->name}, the Director. Participants: {$roster}.\n".Brain::businessBrief($topic)
                        ."\nAnswer with ONE JSON object only: {\"summary\":\"5-8 short bullet lines starting with •\",\"actions\":[{\"agent_id\":ID,\"title\":\"short task\",\"details\":\"what exactly\"}]}. Only actions that were really agreed.",
                        [['role' => 'user', 'content' => "Topic: {$topic}\n\n".implode("\n", $lines)]], 900));
                    $summary = trim((string) ($out['summary'] ?? ''));
                    $actions = is_array($out['actions'] ?? null) ? $out['actions'] : [];
                } catch (\Throwable $e) {
                    $summary = null;
                }
            }
            if (! $summary) { // without AI: the Director's own requests, addressed by name, become the actions
                $summary = '• '.implode("\n• ", array_map(fn ($l) => mb_substr($l, 0, 160), array_slice($lines, -8)));
                foreach (array_filter($lines, fn ($l) => str_starts_with($l, $user->name)) as $l) {
                    foreach ($agents as $a) {
                        if (mb_stripos($l, $a->name) !== false) {
                            $actions[] = ['agent_id' => $a->id, 'title' => mb_substr(trim(preg_replace('/^.*?:\s*/', '', $l)), 0, 200), 'details' => 'Agreed in the discussion "'.$topic.'".'];
                        }
                    }
                }
            }
            $made = [];
            if ($user->can_do('assign_tasks')) {
                foreach ($actions as $act) {
                    $a = $agents->firstWhere('id', (int) ($act['agent_id'] ?? 0));
                    if (! $a || empty($act['title'])) {
                        continue;
                    }
                    $same = Task::where('agent_id', $a->id)->where('title', mb_substr((string) $act['title'], 0, 200))->where('created_at', '>=', now()->subHours(2))->first();
                    if ($same) { // already given during the discussion
                        $made[] = ['who' => $a->name, 'title' => $same->title, 'url' => route('tasks', ['t' => $same->id])];
                        continue;
                    }
                    $task = Task::create(['agent_id' => $a->id, 'title' => mb_substr((string) $act['title'], 0, 200), 'details' => trim((string) ($act['details'] ?? '')."\n\nFrom the discussion \"{$topic}\" with {$user->name}."), 'status' => 'queued', 'source' => 'owner']);
                    $made[] = ['who' => $a->name, 'title' => $task->title, 'url' => route('tasks', ['t' => $task->id])];
                }
            }
            $doc = \App\Pilot\DataRoom::store($user->agent ?? $agents->first(), 'Minutes: '.$topic.' ('.now()->format('j M, H:i').')',
                "## {$topic}\n\nParticipants: ".$agents->pluck('name')->implode(', ')."\n\n### Summary\n{$summary}\n\n### Action items\n".($made ? implode("\n", array_map(fn ($m) => "- {$m['who']}: {$m['title']}", $made)) : '- None')."\n\n### Transcript\n".implode("\n\n", $lines), 'note');
            Log::add($user->agent, 'meeting', 'Discussion "'.$topic.'" wrapped up with '.count($made).' action item(s).');

            return response()->json(['summary' => $summary, 'tasks' => $made, 'doc' => route('dataroom.show', $doc)]);
        }

        $replies = [];
        $speakers = $agents->reject(fn ($a) => $a->isHuman());
        if ($ai && $speakers->isNotEmpty()) {
            try {
                $out = LlmClient::json($llm->complete(
                    "You play the AI employees in a meeting with {$user->name}, the Director. Participants: {$roster}.\n"
                    .$speakers->map(fn ($a) => "{$a->name}: {$a->title}".($a->persona ? " — {$a->persona}" : '').'. Working on: '.(Task::where('agent_id', $a->id)->whereIn('status', ['queued', 'working'])->limit(3)->pluck('title')->implode('; ') ?: 'nothing'))->implode("\n")
                    ."\n".\App\Pilot\Ai\Style::TEAM
                    ."\n".Brain::businessBrief($topic.' '.$text)
                    ."\nEach AI employee who has something useful to add answers in turn: short, natural, in the Director's language, building on each other. Nobody invents numbers or facts. "
                    ."If the Director gives someone a job, that person says they will do it and adds a task. Answer with ONE JSON object only: {\"replies\":[{\"agent_id\":ID,\"reply\":\"...\",\"task\":null or {\"title\":\"...\",\"details\":\"...\"}}]}",
                    [['role' => 'user', 'content' => "Topic: {$topic}\n\n".implode("\n", $lines)]], 1100));
                foreach ((array) ($out['replies'] ?? []) as $r) {
                    $a = $speakers->firstWhere('id', (int) ($r['agent_id'] ?? 0));
                    if ($a && trim((string) ($r['reply'] ?? '')) !== '') {
                        $replies[] = ['agent_id' => $a->id, 'name' => $a->name, 'reply' => trim((string) $r['reply']), 'task' => $r['task'] ?? null];
                    }
                }
            } catch (\Throwable $e) {
                $replies = [];
            }
        }
        if (! $replies) { // without AI: whoever is named answers, otherwise everyone gives a quick status
            $named = $speakers->filter(fn ($a) => $text !== '' && mb_stripos($text, $a->name) !== false);
            foreach (($named->isNotEmpty() ? $named : $speakers) as $a) {
                $busy = Task::where('agent_id', $a->id)->whereIn('status', ['queued', 'working'])->limit(2)->pluck('title')->all();
                $asks = $named->isNotEmpty() && preg_match('/\b(send|call|create|make|find|check|follow|prepare|write|share|update|research|plan|draft|reply|contact)\b|\b(kar do|karo|bhejo|banao|dekho)\b/i', $text);
                $replies[] = ['agent_id' => $a->id, 'name' => $a->name,
                    'reply' => $asks ? 'Yes, I will take that and report back.' : ($busy ? 'From my side: I am on '.implode(' and ', $busy).'.' : 'Nothing pending from my side. Happy to take something.'),
                    'task' => $asks ? ['title' => mb_substr($text, 0, 200), 'details' => 'Asked in the discussion "'.$topic.'".'] : null];
            }
        }
        foreach ($replies as &$r) {
            if (! empty($r['task']['title']) && $user->can_do('assign_tasks')) {
                $task = Task::create(['agent_id' => $r['agent_id'], 'title' => mb_substr((string) $r['task']['title'], 0, 200), 'details' => trim((string) ($r['task']['details'] ?? '')."\n\nFrom the discussion \"{$topic}\" with {$user->name}."), 'status' => 'queued', 'source' => 'owner']);
                $r['task'] = ['title' => $task->title, 'url' => route('tasks', ['t' => $task->id])];
            } else {
                $r['task'] = null;
            }
        }
        unset($r);

        return response()->json(['replies' => $replies, 'people' => $agents->filter(fn ($a) => $a->isHuman())->pluck('name')->values()]);
    }

    /** Voice to text for browsers without built-in speech recognition (uses the AI service, when it can hear). */
    public function transcribe(Request $request)
    {
        $request->validate(['audio' => 'required|file|max:12000']);
        $provider = LlmClient::provider();
        $key = (string) \App\Pilot\Settings::get('ai_api_key');
        $file = $request->file('audio');
        try {
            if ($provider === 'openai') {
                $res = \Illuminate\Support\Facades\Http::withToken($key)->timeout(60)
                    ->attach('file', file_get_contents($file->getRealPath()), 'voice.'.($file->getClientOriginalExtension() ?: 'webm'))
                    ->post('https://api.openai.com/v1/audio/transcriptions', ['model' => 'whisper-1']);
                $res->throw();

                return response()->json(['text' => trim((string) $res->json('text'))]);
            }
            if ($provider === 'gemini') {
                $model = \Illuminate\Support\Facades\Cache::get('pilot-ai-model-gemini') ?: (LlmClient::candidates('gemini')[0] ?? 'gemini-flash-latest');
                $res = \Illuminate\Support\Facades\Http::timeout(60)->withHeaders(['x-goog-api-key' => $key])
                    ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", ['contents' => [['parts' => [
                        ['text' => 'Write down exactly what is said in this recording, in the language spoken. Only the words.'],
                        ['inline_data' => ['mime_type' => \App\Support\Mime::of($file->getRealPath(), $file->getClientOriginalName()) ?: 'audio/webm', 'data' => base64_encode(file_get_contents($file->getRealPath()))]],
                    ]]]]);
                $res->throw();

                return response()->json(['text' => trim((string) $res->json('candidates.0.content.parts.0.text'))]);
            }
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'Could not turn the voice into text. Check the AI key in Settings.'], 422);
        }

        return response()->json(['error' => 'Voice typing needs Chrome, Edge or Safari, or an OpenAI or Gemini key in Settings.'], 422);
    }

    // ── data center ─────────────────────────────────────────────────────────

    public function unlock(Request $request)
    {
        $code = (string) $request->validate(['code' => 'required|digits_between:4,8'])['code'];
        if (! $request->user()->can_do('datacenter')) {
            return $this->dcReply($request, false, 'Your role does not include the data center. Ask the Director.');
        }
        if (! DataCenter::check($code)) {
            Log::add($request->user()->agent, 'security', 'Wrong passcode at the data center');

            return $this->dcReply($request, false, 'Wrong passcode.');
        }
        DataCenter::unlock($request);
        Log::add($request->user()->agent, 'security', $request->user()->name.' entered the data center');

        return $this->dcReply($request, true, 'Data center open for '.DataCenter::MINUTES.' minutes.');
    }

    public function lock(Request $request)
    {
        DataCenter::lock($request);

        return $this->dcReply($request, true, 'Data center locked.');
    }

    public function changeCode(Request $request)
    {
        abort_unless($request->user()->is_director, 403, 'Only the Director can change the data center passcode.');
        $d = $request->validate(['current' => 'required', 'code' => 'required|digits_between:4,8|confirmed'], ['code.digits_between' => 'The passcode must be 4 to 8 digits.', 'code.confirmed' => 'The two new passcodes are not the same.']);
        if (! DataCenter::check((string) $d['current'])) {
            return back()->with('err', 'The current passcode is not right.');
        }
        DataCenter::setCode((string) $d['code']);
        Log::add($request->user()->agent, 'security', 'Data center passcode changed');

        return back()->with('ok', 'Data center passcode changed.');
    }

    private function dcReply(Request $request, bool $ok, string $msg)
    {
        if ($request->expectsJson()) {
            return response()->json(['ok' => $ok, 'message' => $msg, 'url' => route('dataroom')], $ok ? 200 : 422);
        }

        return $ok ? redirect()->route('dataroom')->with('ok', $msg) : back()->with('err', $msg);
    }
}
