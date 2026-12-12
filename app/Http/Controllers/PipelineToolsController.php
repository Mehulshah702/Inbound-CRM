<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Order;
use App\Models\StageRule;
use App\Pilot\Log;
use App\Pilot\Pipeline;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Sales pipeline tools: Automate rules per stage, bulk actions, finding and merging duplicate leads. */
class PipelineToolsController extends Controller
{
    private function canEdit(Request $request): void
    {
        abort_unless($request->user()->is_director || $request->user()->can_do('settings'), 403, 'Only the Director or people with Settings access can change automations.');
    }

    public function ruleSave(Request $request)
    {
        $this->canEdit($request);
        $data = $request->validate([
            'id' => 'nullable|integer', 'pipeline' => 'nullable|string|max:24', 'stage' => 'required|string|max:24',
            'trigger' => ['required', Rule::in(array_keys(StageRule::TRIGGERS))], 'days' => 'nullable|integer|min:0|max:365',
            'action' => ['required', Rule::in(array_keys(StageRule::ACTIONS))], 'value' => 'nullable|string|max:2000', 'is_active' => 'nullable|boolean',
        ]);
        $pipe = ($data['pipeline'] ?? '') && $data['pipeline'] !== Pipeline::MAIN ? $data['pipeline'] : null;
        if (! Pipeline::exists($data['stage'], $pipe)) {
            return response()->json(['error' => 'Pick a stage from this pipeline.'], 422);
        }
        $need = ['message' => 'Write the message.', 'ai_message' => 'Tell the AI what to say.', 'file' => 'Pick a file.', 'move' => 'Pick the stage to move to.', 'tag' => 'Type the tag.', 'assign' => 'Pick a person.'];
        if (isset($need[$data['action']]) && trim((string) ($data['value'] ?? '')) === '') {
            return response()->json(['error' => $need[$data['action']]], 422);
        }
        if ($data['trigger'] !== 'enter' && empty($data['days'])) {
            return response()->json(['error' => 'Say after how many days.'], 422);
        }
        $row = ['pipeline' => $pipe, 'stage' => $data['stage'], 'trigger' => $data['trigger'], 'days' => (int) ($data['days'] ?? 0), 'action' => $data['action'],
            'value' => $data['value'] ?? null, 'is_active' => $request->boolean('is_active', true)];
        $rule = ! empty($data['id']) ? tap(StageRule::findOrFail($data['id']))->update($row) : StageRule::create($row);

        return response()->json(['ok' => true, 'rule' => $rule->fresh()]);
    }

    public function ruleDelete(Request $request, StageRule $rule)
    {
        $this->canEdit($request);
        $rule->delete();

        return response()->json(['ok' => true]);
    }

    /** One action on many leads: move, pipeline, tag, untag, assign, priority, follow-up, remove. */
    public function bulk(Request $request)
    {
        $data = $request->validate(['ids' => 'required|array|min:1|max:500', 'ids.*' => 'integer', 'action' => 'required|in:stage,pipeline,tag,untag,assign,temperature,followup,remove,mode', 'value' => 'nullable|string|max:60']);
        $leads = Lead::whereIn('id', $data['ids'])->get();
        $v = (string) ($data['value'] ?? '');
        $n = 0;
        foreach ($leads as $lead) {
            switch ($data['action']) {
                case 'stage':
                    if (Pipeline::exists($v, $lead->pipeline) && $lead->stage !== $v) {
                        $lead->update(['stage' => $v] + ($v === 'won' ? ['won_at' => now()] : []));
                        $n++;
                    }
                    break;
                case 'pipeline':
                    if (Pipeline::has($v)) {
                        $lead->update(['pipeline' => $v === Pipeline::MAIN ? null : $v] + (Pipeline::exists($lead->stage, $v) ? [] : ['stage' => 'new']));
                        $n++;
                    }
                    break;
                case 'tag':
                case 'untag':
                    $t = mb_substr(trim($v), 0, 30);
                    if ($t === '') {
                        break;
                    }
                    $tags = (array) $lead->labels;
                    $tags = $data['action'] === 'tag' ? array_values(array_unique(array_merge($tags, [$t]))) : array_values(array_diff($tags, [$t]));
                    $lead->update(['labels' => $tags ?: null]);
                    $n++;
                    break;
                case 'assign':
                    $lead->update(['assigned_agent_id' => (int) $v ?: null]);
                    $n++;
                    break;
                case 'temperature':
                    if (in_array($v, ['hot', 'warm', 'cold'], true)) {
                        $lead->update(['temperature' => $v]);
                        $n++;
                    }
                    break;
                case 'followup':
                    $at = $v === '' ? null : now()->addDays((int) $v)->setTime(10, 0);
                    if ($at && $at->isPast()) {
                        $at = now()->addHour()->startOfHour();
                    }
                    $lead->update(['next_followup_at' => $at]);
                    $n++;
                    break;
                case 'mode': // who answers these chats: the AI team or a person
                    if (in_array($v, ['ai', 'human'], true)) {
                        if ($v === 'human' && isset(((array) $lead->memory)['kickoff'])) {
                            $mem = (array) $lead->memory;
                            unset($mem['kickoff']);
                            $lead->memory = $mem;
                        }
                        $lead->update(['mode' => $v, 'handoff_reason' => $v === 'human' ? (($request->user()->agent?->name ?? 'You').' took over the chat') : null]
                            + ($v === 'human' ? ['assigned_agent_id' => $request->user()->agent?->id] : []));
                        $n++;
                    }
                    break;
                case 'remove':
                    Conversation::where('lead_id', $lead->id)->update(['lead_id' => null]);
                    $lead->delete();
                    $n++;
                    break;
            }
        }
        Log::add($request->user()->agent, 'stage', 'Changed '.$n.' lead'.($n === 1 ? '' : 's').' at once ('.$data['action'].')');

        return response()->json(['ok' => true, 'changed' => $n]);
    }

    /** "Start AI" on the chosen leads: an AI employee picks up each chat and writes the next message, one lead at a time. */
    public function startAi(Request $request)
    {
        $d = $request->validate(['ids' => 'required|array|min:1|max:500', 'ids.*' => 'integer', 'agent_id' => 'nullable|integer|exists:agents,id',
            'channel_id' => 'nullable|integer|exists:channels,id', 'goal' => 'nullable|string|max:400', 'gap' => 'nullable|integer|min:60|max:1800']);
        $n = \App\Pilot\Agents\Kickoff::queue(Lead::with('contact')->whereIn('id', $d['ids'])->get(), $d, $request->user()->agent?->name);
        Log::add($request->user()->agent, 'mode', "Asked the AI to pick up {$n} chat".($n === 1 ? '' : 's').(! empty($d['goal']) ? ': '.mb_substr($d['goal'], 0, 80) : ''));
        $hours = ! \App\Pilot\Settings::withinWorkHours() ? ' Starts in working hours ('.\App\Pilot\Settings::get('work_start').'–'.\App\Pilot\Settings::get('work_end').').' : '';
        $off = \App\Pilot\Settings::get('ai_replies', '1') !== '1' ? ' AI replies are switched off in the top bar: switch them on to start.' : '';

        return response()->json(['ok' => true, 'queued' => $n, 'skipped' => count($d['ids']) - $n, 'waiting' => \App\Pilot\Agents\Kickoff::waiting(),
            'note' => trim("The AI messages them one by one, about ".max(1, round(($d['gap'] ?? 180) / 60))." min apart.".$hours.$off)]);
    }

    /**
     * Possible duplicates: a person with more than one open lead, and different contacts with the same name (and city).
     * [{reason, leads:[{id, name, phone, city, stage, pipeline, created, value}]}]
     */
    public function duplicates()
    {
        $groups = [];
        $open = Lead::with('contact')->whereNotIn('stage', Pipeline::CLOSED)->get();
        foreach ($open->groupBy('contact_id') as $ls) {
            if ($ls->count() > 1) {
                $groups[] = ['reason' => 'Same person, '.$ls->count().' open leads', 'kind' => 'lead', 'leads' => $ls->map(fn ($l) => $this->row($l))->values()];
            }
        }
        $byName = $open->filter(fn ($l) => trim((string) $l->contact?->name) !== '' && ! preg_match('/^\+?\d[\d\s]+$/', $l->contact->name))
            ->groupBy(fn ($l) => mb_strtolower(preg_replace('/\s+/', ' ', trim($l->contact->name))).'|'.mb_strtolower(trim((string) $l->contact->city)));
        foreach ($byName as $ls) {
            if ($ls->pluck('contact_id')->unique()->count() > 1) {
                $groups[] = ['reason' => 'Same name'.($ls->first()->contact->city ? ' and city' : '').', different numbers', 'kind' => 'contact', 'leads' => $ls->map(fn ($l) => $this->row($l))->values()];
            }
        }

        return response()->json(['groups' => array_slice($groups, 0, 100)]);
    }

    private function row(Lead $l): array
    {
        return ['id' => $l->id, 'name' => $l->contact?->name ?: ('+'.$l->contact?->phone), 'phone' => $l->contact?->phone ? '+'.$l->contact->phone : '', 'city' => $l->contact?->city,
            'stage' => Pipeline::label($l->stage, $l->pipeline), 'pipeline' => Pipeline::name($l->pipeline), 'created' => $l->created_at?->format('d M Y'), 'value' => (float) $l->value, 'interest' => $l->interest];
    }

    /** Merge leads into one. With different contacts, chats and orders move to the kept person; the other contact stays as a second number. */
    public function merge(Request $request)
    {
        $data = $request->validate(['keep' => 'required|integer', 'merge' => 'required|array|min:1|max:20', 'merge.*' => 'integer']);
        $keep = Lead::with('contact')->findOrFail($data['keep']);
        $others = Lead::with('contact')->whereIn('id', array_diff($data['merge'], [$keep->id]))->get();
        $notes = [];
        foreach ($others as $o) {
            Conversation::where('lead_id', $o->id)->update(['lead_id' => $keep->id]);
            Order::where('lead_id', $o->id)->update(['lead_id' => $keep->id]);
            $keep->labels = array_values(array_unique(array_merge((array) $keep->labels, (array) $o->labels))) ?: null;
            $keep->value = max((float) $keep->value, (float) $o->value);
            $keep->interest = $keep->interest ?: $o->interest;
            $keep->summary = $keep->summary ?: $o->summary;
            $keep->profile = array_merge((array) $o->profile, array_filter((array) $keep->profile));
            if ($o->notes) {
                $notes[] = $o->notes;
            }
            if ($o->contact_id !== $keep->contact_id && $o->contact) {
                $notes[] = 'Also reachable on +'.$o->contact->phone.($o->contact->name && $o->contact->name !== $keep->contact?->name ? ' ('.$o->contact->name.')' : '');
            }
            $o->delete();
        }
        if ($notes) {
            $keep->notes = trim(($keep->notes ? $keep->notes."\n" : '').implode("\n", $notes));
        }
        $keep->save();
        Log::add($request->user()->agent, 'stage', 'Merged '.$others->count().' duplicate lead'.($others->count() === 1 ? '' : 's').' into '.($keep->contact?->name ?: '+'.$keep->contact?->phone), $keep->id);

        return response()->json(['ok' => true, 'merged' => $others->count()]);
    }

    /** Quick peek: what a hover card on a lead shows. */
    public function peek(Lead $lead)
    {
        $lead->load('contact', 'conversation');
        $c = $lead->contact;
        $conv = Conversation::where('lead_id', $lead->id)->latest('last_message_at')->first() ?? ($c ? Conversation::where('contact_id', $c->id)->latest('last_message_at')->first() : null);
        $msgs = $conv ? $conv->messages()->orderByDesc('id')->limit(3)->get()->reverse()->values()->map(fn ($m) => ['dir' => $m->direction, 'text' => \Illuminate\Support\Str::limit($m->forAi(), 140), 'at' => $m->created_at?->diffForHumans(null, true)]) : [];
        $owes = 0;
        $pis = [];
        if ($c && request()->user()->allows('accounts')) {
            $party = \App\Pilot\Accounts\Books::partyByPhone($c->phone);
            $owes = $party ? \App\Pilot\Accounts\Books::balance($party['id']) : 0;
            foreach (array_reverse(\App\Pilot\Accounts\Books::data()['pis']) as $pi) {
                if ((($pi['pilot']['lead_id'] ?? null) === $lead->id) || ($party && ($pi['partyId'] ?? '') === $party['id'])) {
                    $pis[] = ['number' => $pi['number'] ?? '', 'total' => \App\Pilot\Accounts\Books::money((float) ($pi['total'] ?? 0)), 'sent' => ! empty($pi['sentAt'])];
                }
                if (count($pis) >= 2) {
                    break;
                }
            }
        }
        $ns = \App\Pilot\Sales\NextStep::for($lead, $owes);

        return response()->json([
            'name' => $c?->name ?: ('+'.$c?->phone), 'phone' => $c?->phone, 'city' => $c?->city, 'stage' => Pipeline::label($lead->stage, $lead->pipeline),
            'interest' => $lead->interest, 'value' => $lead->value ? \App\Pilot\Accounts\Books::money((float) $lead->value) : null,
            'owes' => $owes > 0.5 ? \App\Pilot\Accounts\Books::money($owes) : null, 'pis' => $pis, 'msgs' => $msgs, 'next' => $ns[0] ?? null,
            'chat' => $conv ? route('inbox', ['c' => $conv->id]) : null, 'pi' => request()->user()->allows('accounts') ? route('accounts', ['make' => 'pi', 'lead' => $lead->id]) : null,
        ]);
    }
}
