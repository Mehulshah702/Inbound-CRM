<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\Conversation;
use App\Models\Task;
use App\Pilot\Staff\StaffDesk;
use Illuminate\Http\Request;

/** Office staff on WhatsApp: mark a chat as staff, give them tasks, mark tasks done. */
class StaffController extends Controller
{
    public function mark(Request $request, Conversation $conversation)
    {
        abort_unless($request->user()->is_director || $request->user()->allows('team'), 403, 'Only the Director or people with Team access can add staff.');
        $data = $request->validate(['name' => 'required|string|max:60', 'department_id' => 'nullable|integer', 'department' => 'nullable|string|max:60', 'title' => 'nullable|string|max:80']);
        $dept = StaffDesk::department($data['department_id'] ?? null, $data['department'] ?? null);
        $agent = StaffDesk::mark($conversation->contact, $data['name'], $dept, (string) ($data['title'] ?? ''), $request->user()->agent);

        return response()->json(['ok' => true, 'agent' => $agent->id]);
    }

    public function unmark(Request $request, Conversation $conversation)
    {
        abort_unless($request->user()->is_director || $request->user()->allows('team'), 403, 'Only the Director or people with Team access can change staff.');
        StaffDesk::unmark($conversation->contact);

        return response()->json(['ok' => true]);
    }

    public function task(Request $request, Agent $agent)
    {
        abort_unless($request->user()->allows('tasks'), 403, 'Your role does not include giving tasks.');
        $data = $request->validate(['title' => 'required|string|max:190', 'details' => 'nullable|string|max:3000', 'due_at' => 'nullable|date', 'priority' => 'nullable|in:low,normal,high,urgent']);
        if ($agent->type !== 'human' || ! $agent->phone) {
            return response()->json(['error' => 'This person has no WhatsApp number in Pilot.'], 422);
        }
        $task = Task::create(['agent_id' => $agent->id, 'title' => $data['title'], 'details' => $data['details'] ?? null, 'status' => 'queued', 'priority' => $data['priority'] ?? 'normal',
            'source' => 'owner', 'kind' => 'task', 'due_at' => $data['due_at'] ?? null]);

        return response()->json(['ok' => true, 'task' => $task->fresh()->only(['id', 'title', 'status'])]);
    }

    public function done(Request $request, Task $task)
    {
        abort_unless($request->user()->allows('tasks'), 403, 'Your role does not include tasks.');
        $task->update(['status' => 'done', 'finished_at' => now(), 'result' => 'Marked done by '.$request->user()->name.' in Pilot.']);

        return response()->json(['ok' => true]);
    }
}
