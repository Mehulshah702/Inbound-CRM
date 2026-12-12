<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Task extends Model
{
    protected $guarded = [];
    protected $casts = ['due_at' => 'datetime', 'finished_at' => 'datetime'];

    /** Everyone reports to the Director (or the person they report to) when a piece of work is finished or could not be done. */
    protected static function booted(): void
    {
        // A task for office staff with a WhatsApp number goes to them on WhatsApp.
        static::created(function (Task $task) {
            if ($task->agent_id && $task->status === 'queued') {
                \App\Pilot\Staff\StaffDesk::sendTask($task);
            }
        });
        static::updated(function (Task $task) {
            if (! $task->wasChanged('status') || ! in_array($task->status, ['done', 'failed'], true) || ! $task->agent_id) {
                return;
            }
            $agent = $task->agent;
            if ($task->source === 'owner_wa') {
                $plainWa = trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('/[#*_`>|]+/', ' ', (string) $task->result))));
                \App\Pilot\Presence::tellOwner(($task->status === 'done' ? '✅ Done: ' : '⚠️ Could not finish: ').$task->title.($agent ? ' ('.$agent->name.')' : '').($plainWa !== '' ? "\n".mb_substr($plainWa, 0, 700) : ''));
            }
            if (! $agent || $agent->user?->is_director) {
                return;   // the Director does not report to themselves
            }
            $plain = trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('/[#*_`>|]+/', ' ', (string) $task->result))));
            DirectorReport::create([
                'agent_id' => $agent->id, 'task_id' => $task->id, 'to_agent_id' => $agent->reports_to_id,
                'kind' => $task->status, 'title' => mb_substr(($task->status === 'done' ? 'Done: ' : 'Could not finish: ').$task->title, 0, 250),
                'summary' => mb_substr($plain, 0, 600),
            ]);
        });
    }

    public function agent()
    {
        return $this->belongsTo(Agent::class);
    }

    public function document()
    {
        return $this->belongsTo(Document::class);
    }

    public function nextAgent()
    {
        return $this->belongsTo(Agent::class, 'next_agent_id');
    }

    public function parent()
    {
        return $this->belongsTo(Task::class, 'parent_task_id');
    }
}
