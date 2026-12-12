<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\Department;
use App\Models\Lead;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Pilot\Log;
use App\Pilot\Team;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

/** Build the company: offices, AI employees, human employees with logins, and roles. */
class TeamController extends Controller
{
    public function index()
    {
        return view('team.index', [
            'offices' => Department::withCount('agents')->orderBy('sort')->orderBy('id')->get(),
            'employees' => Agent::with('department', 'user.role')->orderBy('department_id')->orderBy('id')->get(),
            'roles' => Role::withCount('users')->orderBy('id')->get(),
            'areas' => Team::AREAS, 'jobs' => Team::JOBS, 'abilities' => Role::ABILITIES,
        ]);
    }

    public function officeSave(Request $request)
    {
        $data = $request->validate(['id' => 'nullable|exists:departments,id', 'name' => 'required|max:60', 'kind' => 'required|in:director,cabin,team', 'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'], 'sort' => 'nullable|integer|min:0|max:999', 'floor' => 'nullable|integer|min:0|max:9']);
        $data['floor'] = isset($data['floor']) && $data['floor'] !== '' ? min((int) $data['floor'], max(0, (int) \App\Pilot\Settings::get('office_floors', 3) - 1)) : null;
        $data['sort'] = (int) ($data['sort'] ?? (Department::max('sort') + 1));
        $office = Department::updateOrCreate(['id' => $data['id'] ?? null], collect($data)->except('id')->all());
        // Anyone without a seat yet (the Director, on a new business) sits in the first office made.
        Agent::whereNull('department_id')->update(['department_id' => $office->id]);

        return back()->with('ok', $office->wasRecentlyCreated ? "Office \"{$office->name}\" added to the floor." : "Office \"{$office->name}\" updated.");
    }

    public function officeDelete(Department $department)
    {
        if ($department->agents()->exists()) {
            return back()->with('err', 'Move or remove the employees in this office first.');
        }
        $department->delete();

        return back()->with('ok', 'Office removed.');
    }

    public function employeeSave(Request $request)
    {
        $agent = $request->filled('id') ? Agent::findOrFail($request->input('id')) : null;
        $type = $agent?->type ?? $request->input('type');
        $data = $request->validate([
            'type' => 'nullable|in:ai,human', 'name' => 'required|max:60', 'title' => 'required|max:80', 'department_id' => 'required|exists:departments,id',
            'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'], 'look' => 'nullable|integer|min:0|max:6', 'persona' => 'nullable|max:2000',
            'email' => [Rule::requiredIf($type === 'human'), 'nullable', 'email', 'max:150', Rule::unique('users', 'email')->ignore($agent?->user_id)],
            'password' => [Rule::requiredIf($type === 'human' && ! $agent), 'nullable', 'min:8', 'max:100'],
            'role_id' => [Rule::requiredIf($type === 'human' && ! $agent?->user?->is_director), 'nullable', 'exists:roles,id'],
            'job' => ['nullable', Rule::in(array_keys(Team::JOBS))],
            'reports_to_id' => ['nullable', 'exists:agents,id', Rule::notIn([$agent?->id ?? 0])],
        ]);
        $job = $type === 'ai' ? ($data['job'] ?? null) : null;
        if ($job && ($holder = Agent::where('key', $job)->where('id', '!=', $agent?->id ?? 0)->first())) {
            return back()->withInput()->with('err', "{$holder->name} already has the job \"".Team::JOBS[$job].'". Change their job first, or pick another.');
        }
        abort_unless(in_array($type, ['ai', 'human']), 422);

        $fields = ['name' => $data['name'], 'title' => $data['title'], 'department_id' => $data['department_id'], 'color' => $data['color'], 'look' => (int) ($data['look'] ?? 0), 'persona' => $data['persona'] ?? null, 'enabled' => $request->boolean('enabled', true), 'reports_to_id' => $data['reports_to_id'] ?? null];

        if ($type === 'human') {
            $user = $agent?->user ?? new User();
            $user->name = $data['name'];
            $user->email = $data['email'];
            if (! empty($data['password'])) {
                $user->password = Hash::make($data['password']);
            }
            if (! $user->is_director) {
                $user->role_id = $data['role_id'];
            } else {
                $fields['enabled'] = true; // the Director is always on the floor
            }
            $user->save();
            $fields['user_id'] = $user->id;
        }

        if ($type === 'ai') {
            $fields['key'] = $job ?: ($agent && ! $agent->isCore() ? $agent->key : 'custom-'.uniqid());
        }
        if ($agent) {
            $agent->update($fields);
        } else {
            $agent = Agent::create($fields + ['type' => $type, 'key' => $fields['key'] ?? 'person-'.uniqid(), 'status_text' => $type === 'human' ? 'Joined the team' : 'Ready for work']);
            Log::add($agent, 'joined', 'Joined the team as '.$agent->title);
        }
        Team::flush();

        return back()->with('ok', $agent->wasRecentlyCreated ? "{$agent->name} joined the team." : "{$agent->name} updated.");
    }

    public function employeeDelete(Request $request, Agent $agent)
    {
        if ($agent->user?->is_director) {
            return back()->with('err', 'The Director cannot be removed.');
        }
        Lead::where('assigned_agent_id', $agent->id)->update(['assigned_agent_id' => null]);
        Task::where('agent_id', $agent->id)->whereIn('status', ['queued', 'working'])->delete();
        $agent->user?->delete();
        $agent->delete();
        Team::flush();

        return back()->with('ok', "{$agent->name} removed. Their chats are unassigned.");
    }

    public function roleSave(Request $request)
    {
        $data = $request->validate(['id' => 'nullable|exists:roles,id', 'name' => 'required|max:60', 'permissions' => 'nullable|array', 'permissions.*' => Rule::in(array_keys(Team::AREAS)),
            'abilities' => 'nullable|array', 'abilities.*' => Rule::in(array_keys(Role::ABILITIES)), 'data_scope' => 'nullable|in:own,all', 'description' => 'nullable|max:300']);
        $role = $request->filled('id') ? Role::findOrFail($data['id']) : new Role();
        if ($role->is_system) {
            return back()->with('err', 'The Director role always has full access and cannot be changed.');
        }
        $role->fill(['name' => $data['name'], 'permissions' => array_values($data['permissions'] ?? []), 'description' => $data['description'] ?? null, 'data_scope' => $data['data_scope'] ?? 'all',
            'abilities' => $request->has('abilities_sent') ? array_values($data['abilities'] ?? []) : $role->abilities])->save();

        return back()->with('ok', "Role \"{$role->name}\" saved.");
    }

    public function roleDelete(Role $role)
    {
        if ($role->is_system || $role->users()->exists()) {
            return back()->with('err', $role->is_system ? 'The Director role cannot be removed.' : 'People still have this role. Give them another role first.');
        }
        $role->delete();

        return back()->with('ok', 'Role removed.');
    }
}
