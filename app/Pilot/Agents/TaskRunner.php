<?php

namespace App\Pilot\Agents;

use App\Models\ContentDraft;
use App\Models\Lead;
use App\Models\Order;
use App\Models\Task;
use App\Models\Ticket;
use App\Pilot\Ai\Brain;
use App\Pilot\Log;

/** Carries out tasks the owner assigns to an AI employee from the office. */
class TaskRunner
{
    public function __construct(private Brain $brain, private AdsAnalyst $ads, private Manager $manager, private Followups $followups)
    {
    }

    public function runDue(int $limit = 3): int
    {
        $done = 0;
        $tasks = Task::where('status', 'queued')->where(fn ($q) => $q->whereNull('due_at')->orWhere('due_at', '<=', now()))->with('agent')->orderBy('id')->limit($limit + 5)->get();
        foreach ($tasks as $task) {
            if (! $task->agent?->enabled) {
                continue;
            }
            if ($task->agent->type === 'human' && $task->agent->phone) {
                continue;   // office staff do their own tasks (sent on WhatsApp; they reply "done")
            }
            if ($task->parent_task_id && Task::where('id', $task->parent_task_id)->whereIn('status', ['queued', 'working'])->exists()) {
                continue; // waits for the colleague's result
            }
            $task->update(['status' => 'working']);
            Log::add($task->agent, 'task_start', 'Working on: '.$task->title);
            try {
                $out = $this->run($task);
                $out = is_array($out) ? $out : ['text' => (string) $out, 'sources' => [], 'web' => false, 'kind' => 'result'];
                $doc = \App\Pilot\DataRoom::store($task->agent, $task->title, $out['text'], $out['kind'] ?? 'result', $task, $out['sources'] ?? [], (bool) ($out['web'] ?? false));
                $task->update(['status' => 'done', 'result' => $out['text'], 'document_id' => $doc->id, 'finished_at' => now()]);
                Log::add($task->agent, 'task', 'Finished: '.$task->title.' (result is in the Data room)');

                // Pass the result on, if the owner asked for that.
                if ($task->next_agent_id && ($next = \App\Models\Agent::find($task->next_agent_id)) && $next->enabled) {
                    Task::create([
                        'agent_id' => $next->id, 'parent_task_id' => $task->id, 'status' => 'queued', 'source' => 'handoff', 'priority' => $task->priority,
                        'title' => mb_substr(($task->next_instructions ?: 'Use the result of: '.$task->title), 0, 200),
                        'details' => 'Work from the material '.$task->agent->name.' prepared ("'.$task->title.'"). '.($task->next_instructions ?: ''),
                    ]);
                    Log::add($task->agent, 'handoff', "Passed the result to {$next->name}: ".mb_substr($task->title, 0, 80));
                }
            } catch (\App\Pilot\Agents\CannotDo $e) {
                $task->update(['status' => 'failed', 'result' => $e->getMessage(), 'finished_at' => now()]);
                Log::add($task->agent, 'task_failed', 'Could not do: '.$task->title.' ('.mb_substr($e->getMessage(), 0, 90).')');
            } catch (\Throwable $e) {
                $task->update(['status' => 'failed', 'result' => 'Could not finish: '.$e->getMessage(), 'finished_at' => now()]);
                Log::add($task->agent, 'task_failed', 'Could not finish task: '.$task->title);
            }
            if ($task->repeat) {
                Task::create($task->only(['agent_id', 'title', 'details', 'priority', 'source', 'repeat', 'kind', 'next_agent_id', 'next_instructions']) + [
                    'status' => 'queued',
                    'due_at' => $task->repeat === 'weekly' ? now()->addWeek() : now()->addDay(),
                ]);
            }
            $done++;
        }

        return $done;
    }

    /** @return string|array{text:string, sources:array, web:bool, kind:string} */
    public function run(Task $task)
    {
        $key = $task->agent->key;
        $text = mb_strtolower($task->title.' '.$task->details);

        // Material handed over by a colleague's finished task.
        $material = '';
        if ($task->parent_task_id && ($parent = Task::with('agent')->find($task->parent_task_id)) && $parent->result) {
            $material = "\n\nMATERIAL FROM ".strtoupper($parent->agent?->name ?? 'a colleague').' ("'.$parent->title."\"):\n".mb_substr($parent->result, 0, 12000);
        }

        // With an AI service: the employee works with real actions (leads, WhatsApp, research, data room, hand-offs).
        if ($this->brain->mode() !== 'local' && $task->agent->type === 'ai') {
            return app(AgentWorker::class)->run($task, $material);
        }
        if ($local = LocalCommands::try($task)) {
            return $local;
        }

        if ($key === 'content') {
            $kind = match (true) {
                str_contains($text, 'reel') || str_contains($text, 'video') || str_contains($text, 'script') => 'reel_script',
                str_contains($text, 'broadcast') || str_contains($text, 'whatsapp message') => 'broadcast',
                str_contains($text, 'creative') || str_contains($text, 'design') || str_contains($text, 'image') || str_contains($text, 'poster') => 'creative_brief',
                default => $material ? 'task' : 'ad_copy',
            };
            if ($kind === 'task') { // working from a colleague's material: do what was asked with it
                return ['text' => $this->brain->write('task', ['role' => $task->agent->title, 'title' => $task->title, 'details' => (string) $task->details.$material, 'data' => 'See the material above.']), 'sources' => [], 'web' => false, 'kind' => 'writing'];
            }
            $body = $this->brain->write($kind, ['role' => 'content creator', 'brief' => trim($task->title.'. '.$task->details).$material]);
            ContentDraft::create(['agent_id' => $task->agent_id, 'kind' => $kind, 'title' => $task->title, 'body' => $body]);

            return "Saved in Content studio.\n\n".$body;
        }

        if ($key === 'manager' && (str_contains($text, 'report') || str_contains($text, 'summary'))) {
            $report = $this->manager->dailyReport();
            $b = json_decode($report->body, true);

            return "Daily report is ready under Reports.\n\n".$b['note'];
        }

        if ($key === 'followup' && (str_contains($text, 'follow') || str_contains($text, 'chase') || str_contains($text, 'remind'))) {
            $n = $this->followups->run();

            return $n ? "Sent {$n} follow-up message(s) just now." : 'No follow-ups were due right now (or it is outside working hours).';
        }

        $kind = $task->kind && $task->kind !== 'auto' ? $task->kind : (
            preg_match('/\b(collect|find|search|look ?up|research|list of|leads?|contacts?|suppliers?|dealers?|distributors?|retailers?|stores?|shops?|competitors?|prices? of|market|trends?|news|who (is|are)|addresses|phone numbers?|websites?)\b/i', $text) && ! $material ? 'research' : 'auto'
        );

        if ($kind === 'research') {
            if ($this->brain->mode() === 'local') {
                throw new CannotDo('Not done. This task needs the live web, and no AI service is connected. Add a Claude, OpenAI or Gemini key under Settings → AI and automation, press "Save and test", then assign the task again.');
            }
            $system = "You are {$task->agent->name}, {$task->agent->title} at the business below. You do research tasks for the owner using live web search.\n".\App\Pilot\Ai\Style::TEAM."\n\n".Brain::businessBrief(trim($task->title.' '.$task->details))."\n\n"
                ."RULES:\n- Search the web and use only what you actually find. Never invent a name, phone number, address, email or link.\n"
                ."- For lists (leads, shops, suppliers, competitors): give a Markdown table with the useful columns (name, area/address, phone, website or source link, a short note). One row per real entry.\n"
                ."- If you find fewer than asked, give what you found and say plainly how many are missing and why. Leave a cell empty when a detail was not found.\n"
                ."- Start with a one-line summary, then the table or findings, then 'Next steps' with 2 or 3 practical suggestions.\n- Write in plain English. No preamble about what you are going to do.";
            $r = app(\App\Pilot\Ai\LlmClient::class)->research($system, "TASK: {$task->title}\nDETAILS: ".((string) $task->details ?: 'none').$material, 4500);
            if (trim($r['text']) === '') {
                throw new CannotDo('The AI service returned nothing for this task. Try again, or make the task more specific.');
            }
            if (! $r['web']) {
                $r['text'] = '> Note: this was written WITHOUT live web search ('.(\App\Pilot\Ai\LlmClient::canSearch() ? 'the search did not run' : 'the connected AI service did not search').'). Treat names, numbers and links as unverified.'."\n\n".$r['text'];
            }

            return $r + ['kind' => 'research'];
        }

        if ($this->brain->mode() === 'local' && ! in_array($key, ['ads', 'orders', 'support', 'manager', 'sales', 'followup', 'reception'])) {
            throw new CannotDo('Not done. This employee works on written tasks through an AI service, and none is connected. Add a key under Settings → AI and automation.');
        }

        $data = match ($key) {
            'ads' => collect($this->ads->insights())->pluck(1)->implode("\n"),
            'orders' => 'Awaiting payment: '.Order::where('status', 'awaiting_payment')->count().', to ship: '.Order::whereIn('status', ['confirmed', 'packed'])->count().', shipped: '.Order::where('status', 'shipped')->count().', delivered: '.Order::where('status', 'delivered')->count(),
            'support' => 'Open tickets: '.Ticket::where('status', 'open')->get()->map(fn ($t) => "#{$t->id} {$t->category}: {$t->subject}")->implode('; '),
            default => 'Leads by stage: '.Lead::selectRaw('stage, count(*) as n')->groupBy('stage')->pluck('n', 'stage')->map(fn ($n, $s) => "$s $n")->implode(', ')
                .'. Hot leads: '.Lead::where('temperature', 'hot')->whereNotIn('stage', ['won', 'lost'])->count()
                .'. Waiting for you: '.Lead::where('mode', 'human')->whereNotIn('stage', ['won', 'lost'])->count(),
        };

        $textOut = $this->brain->write('task', ['role' => $task->agent->title, 'title' => $task->title, 'details' => (string) $task->details.$material, 'data' => $data]);

        return ['text' => $textOut, 'sources' => [], 'web' => false, 'kind' => $kind === 'write' ? 'writing' : ($kind === 'analyse' ? 'analysis' : 'result')];
    }
}
