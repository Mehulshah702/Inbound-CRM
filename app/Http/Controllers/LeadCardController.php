<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Conversation;
use App\Models\Lead;
use App\Pilot\Accounts\Books;
use App\Pilot\Pipeline;
use App\Pilot\Sales\LeadCard;
use Carbon\Carbon;
use Illuminate\Http\Request;

/** The full lead card: details on the left (fields the owner chooses), the whole story on the right. */
class LeadCardController extends Controller
{
    public function show(Request $request, Lead $lead)
    {
        $lead->load('contact', 'assignee');
        $c = $lead->contact;
        $pipe = $lead->pipeline ?: Pipeline::MAIN;
        $conv = Conversation::where('lead_id', $lead->id)->latest('last_message_at')->first()
            ?? ($c ? Conversation::where('contact_id', $c->id)->latest('last_message_at')->first() : null);
        $canMoney = $request->user()->allows('accounts');

        $owes = 0;
        $docs = [];
        $feed = $this->buildFeed($lead, $c, $conv, $canMoney, $owes, $docs);

        $allTags = [];
        foreach (Lead::whereNotNull('labels')->pluck('labels') as $ls) {
            foreach ((array) $ls as $t) {
                $allTags[$t] = true;
            }
        }
        $inPipe = fn ($w) => $pipe === Pipeline::MAIN ? $w->whereNull('pipeline')->orWhere('pipeline', '')->orWhere('pipeline', Pipeline::MAIN) : $w->where('pipeline', $pipe);
        $openTask = Activity::where('lead_id', $lead->id)->where('type', 'task')->latest('id')->first();

        return view('crm.lead', [
            'lead' => $lead, 'c' => $c, 'conv' => $conv, 'feed' => $feed, 'pipe' => $pipe, 'cfg' => LeadCard::config(),
            'stages' => Pipeline::stages($pipe), 'pipelines' => Pipeline::all(), 'owes' => $owes, 'docs' => $docs, 'canMoney' => $canMoney,
            'next' => \App\Pilot\Sales\NextStep::for($lead, $owes), 'allTags' => array_keys($allTags),
            'win' => \App\Pilot\Sales\WinChance::for($lead, $lead->orders()->count()),
            'canCustomize' => $request->user()->is_director || $request->user()->can_do('settings'),
            'openTask' => $lead->next_followup_at && $openTask ? $openTask : null,
            'counts' => ['msg' => $feed->where('kind', 'msg')->count(), 'note' => $feed->whereIn('kind', ['note', 'task'])->count(), 'money' => $feed->where('kind', 'money')->count()],
            'people' => \App\Models\Agent::where('enabled', true)->orderByRaw("type = 'ai'")->orderBy('name')->get(['id', 'name', 'type']),
            'prev' => Lead::where('id', '<', $lead->id)->where($inPipe)->max('id'),
            'nextId' => Lead::where('id', '>', $lead->id)->where($inPipe)->min('id'),
        ]);
    }

    /** The lead's whole story: chats, notes, tasks, changes, orders, PIs, invoices and payments. */
    private function buildFeed(Lead $lead, $c, ?Conversation $conv, bool $canMoney, &$owes = 0, &$docs = [])
    {
        // The full story, oldest first, so the newest sits right above the box you type in.
        $feed = collect([['key' => 'created', 'kind' => 'event', 'icon' => 'plus', 'at' => $lead->created_at, 'who' => 'Pilot', 'text' => 'Lead created'.($lead->source ? ' from '.strtolower(\App\Models\Lead::SOURCES[$lead->source] ?? $lead->source) : '')]]);
        // Every WhatsApp chat with this customer (an old number change or a removed chat can leave more than one).
        $convIds = $c ? Conversation::where('contact_id', $c->id)->pluck('id')->push($conv?->id)->filter()->unique() : collect([$conv?->id])->filter();
        if ($convIds->isNotEmpty()) {
            foreach (\App\Models\Message::whereIn('conversation_id', $convIds)->with('agent')->orderBy('id')->limit(5000)->get() as $m) {
                $hasFile = $m->hasFile() || ! empty($m->meta['gateway_file']);
                $feed->push(['key' => 'm'.$m->id, 'kind' => 'msg', 'at' => $m->sent_at ?? $m->created_at, 'dir' => $m->direction, 'ai' => $m->sender === 'ai', 'type' => $m->type ?: 'text',
                    'who' => $m->direction === 'in' ? ($c?->name ?: 'Customer') : ($m->sender === 'ai' ? ($m->agent?->name ?? 'AI').' · AI' : ($m->sender === 'phone' ? 'From phone' : ($m->agent?->name ?? 'You'))),
                    'text' => (string) $m->body, 'label' => $m->type && $m->type !== 'text' ? $m->label() : null, 'status' => $m->status,
                    'file' => $hasFile ? route('inbox.media', $m) : null, 'mime' => (string) $m->media_mime, 'fname' => $m->media_name ?: ($m->media_path ? basename($m->media_path) : null),
                    'size' => $m->media_size, 'ptt' => (bool) ($m->meta['ptt'] ?? false), 'loc' => $m->meta['location'] ?? null]);
            }
        }
        foreach (Activity::where('lead_id', $lead->id)->with('agent')->orderBy('id')->get() as $a) {
            $kind = in_array($a->type, ['note', 'task', 'task_done'], true) ? ($a->type === 'note' ? 'note' : 'task') : 'event';
            $feed->push(['key' => 'a'.$a->id, 'kind' => $kind, 'type' => $a->type, 'id' => $a->id, 'at' => $a->created_at, 'who' => $a->agent?->name ?? 'Pilot', 'text' => $a->text,
                'icon' => str_contains($a->text, 'Moved') ? 'arrow' : ($a->type === 'followup' || str_contains(strtolower($a->text), 'follow-up') ? 'followup' : 'clock')]);
        }
        foreach ($lead->orders()->get() as $o) {
            $feed->push(['key' => 'o'.$o->id, 'kind' => 'money', 'icon' => 'orders', 'at' => $o->created_at, 'who' => 'Order', 'text' => 'Order #'.$o->id.' · '.ucfirst((string) $o->status), 'amount' => 'Rs '.number_format((float) $o->total)]);
        }

        if ($c && $canMoney) {
            $party = Books::partyByPhone($c->phone);
            $owes = $party ? Books::balance($party['id']) : 0;
            $d = Books::data();
            $mine = fn ($x) => (($x['pilot']['lead_id'] ?? null) === $lead->id) || ($party && ($x['partyId'] ?? '') === $party['id']);
            foreach ([['pis', 'PI'], ['invoices', 'Invoice']] as [$k, $label]) {
                foreach ($d[$k] as $x) {
                    if (! $mine($x)) {
                        continue;
                    }
                    $at = $this->date($x['sentAt'] ?? $x['date'] ?? null);
                    $docs[] = ['label' => $label, 'number' => $x['number'] ?? '', 'total' => Books::money((float) ($x['total'] ?? 0)), 'sent' => ! empty($x['sentAt']), 'date' => $x['date'] ?? ''];
                    if ($at) {
                        $feed->push(['key' => 'd'.$label.($x['number'] ?? '').(! empty($x['sentAt']) ? 's' : ''), 'kind' => 'money', 'icon' => 'rupee', 'at' => $at, 'who' => 'Accounts', 'text' => $label.' '.($x['number'] ?? '').(! empty($x['sentAt']) ? ' sent' : ' made'), 'amount' => Books::money((float) ($x['total'] ?? 0))]);
                    }
                }
            }
            foreach ($d['payments'] as $x) {
                if ($party && ($x['partyId'] ?? '') === $party['id'] && ($x['type'] ?? '') === 'in' && ($at = $this->date($x['date'] ?? null))) {
                    $feed->push(['key' => 'p'.($x['id'] ?? md5(json_encode($x))), 'kind' => 'money', 'icon' => 'check', 'at' => $at, 'who' => 'Accounts', 'text' => 'Payment received'.(! empty($x['mode']) ? ' · '.$x['mode'] : ''), 'amount' => Books::money((float) ($x['amount'] ?? 0)), 'good' => true]);
                }
            }
            $docs = array_slice(array_reverse($docs), 0, 6);
        }
        $feed = $feed->filter(fn ($f) => $f['at'])->sortBy(fn ($f) => $f['at']->timestamp)->values();

        return $feed;

    }

    /** New timeline items since the page was opened (live updates on the open lead card). */
    public function feed(Request $request, Lead $lead)
    {
        $lead->load('contact');
        $c = $lead->contact;
        $conv = Conversation::where('lead_id', $lead->id)->latest('last_message_at')->first()
            ?? ($c ? Conversation::where('contact_id', $c->id)->latest('last_message_at')->first() : null);
        $since = Carbon::createFromTimestamp((int) $request->query('since', time() - 60))->subSeconds(2);
        $skip = array_flip(array_filter(explode(',', (string) $request->query('have', ''))));
        $items = $this->buildFeed($lead, $c, $conv, $request->user()->allows('accounts'))
            ->filter(fn ($f) => $f['at']->gte($since) && ! isset($skip[$f['key'] ?? '']) && ($f['key'] ?? '') !== 'created')->values();
        $day = (string) $request->query('day', '');

        return response()->json([
            'html' => $items->isEmpty() ? '' : view('crm._lead_feed', ['feed' => $items, 'day' => $day])->render(),
            'n' => $items->count(), 'now' => now()->timestamp, 'keys' => $items->pluck('key')->all(),
            'day' => $items->isEmpty() ? $day : ($items->last()['at']->isToday() ? 'Today' : ($items->last()['at']->isYesterday() ? 'Yesterday' : $items->last()['at']->format('d M Y'))),
            'stage' => $lead->stage, 'mode' => $lead->mode,
        ]);
    }

    private function date($v): ?Carbon
    {
        if (! $v) {
            return null;
        }
        try {
            return is_numeric($v) ? Carbon::createFromTimestampMs((int) $v) : Carbon::parse($v);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Where this customer is on the map, your customers nearby, and a tip for the conversation. */
    public function where(Lead $lead)
    {
        $c = $lead->contact;
        if (! $c) {
            return response()->json(['point' => null, 'nearby' => []]);
        }
        $pt = \App\Pilot\Sales\Nearby::locate($c, $lead);
        $near = \App\Pilot\Sales\Nearby::around($c, $pt);
        $buyers = array_values(array_filter($near, fn ($n) => $n['won']));
        $tip = null;
        if ($lead->stage !== 'won') {
            if ($buyers) {
                $b = $buyers[0];
                $tip = $b['name'].($b['km'] !== null ? ' ('.$b['km'].' km away)' : ' (same city)').' already buys from you'.(count($buyers) > 1 ? ', and '.(count($buyers) - 1).' more customer'.(count($buyers) > 2 ? 's' : '').' nearby' : '').'. Mention them: people trust what their neighbours use.';
            } elseif ($near) {
                $tip = count($near).' other lead'.(count($near) === 1 ? ' is' : 's are').' near here. Win one and the rest get easier: plan one visit for all of them.';
            } else {
                $tip = 'No customer near here yet: a new area for you. Your first customer here can become your reference for the whole area.';
            }
        }

        return response()->json([
            'point' => $pt, 'text' => \App\Pilot\Sales\Nearby::placeText($c, $lead), 'nearby' => $near, 'tip' => $tip,
            'tiles' => \App\Pilot\Leads\MapSearch::styles()[\App\Pilot\Settings::get('map_style', 'osm')] ?? \App\Pilot\Leads\MapSearch::styles()['osm'],
        ]);
    }

    /** A note on the lead's timeline. Only people see notes; the customer never does. */
    public function note(Request $request, Lead $lead)
    {
        $text = trim($request->validate(['text' => 'required|string|max:490'])['text']);
        $me = $request->user()->agent;
        $a = Activity::create(['agent_id' => $me?->id, 'lead_id' => $lead->id, 'type' => 'note', 'text' => $text, 'created_at' => now()]);
        $lead->touch();

        return response()->json(['ok' => true, 'id' => $a->id, 'who' => $me?->name ?? 'You']);
    }

    /** A task (call, visit, send rate…) with a time: becomes the lead's follow-up and shows on My day. */
    public function task(Request $request, Lead $lead)
    {
        $data = $request->validate(['text' => 'required|string|max:300', 'at' => 'required|date']);
        $at = Carbon::parse($data['at']);
        $me = $request->user()->agent;
        $lead->update(['next_followup_at' => $at]);
        $a = Activity::create(['agent_id' => $me?->id, 'lead_id' => $lead->id, 'type' => 'task', 'text' => trim($data['text']).' — by '.$at->format('d M, H:i'), 'created_at' => now()]);

        return response()->json(['ok' => true, 'id' => $a->id, 'who' => $me?->name ?? 'You', 'text' => $a->text]);
    }

    public function taskDone(Request $request, Lead $lead)
    {
        $me = $request->user()->agent;
        $last = Activity::where('lead_id', $lead->id)->where('type', 'task')->latest('id')->first();
        $lead->update(['next_followup_at' => null]);
        $last?->update(['type' => 'task_done']);
        Activity::create(['agent_id' => $me?->id, 'lead_id' => $lead->id, 'type' => 'lead', 'text' => 'Task done'.($last ? ': '.preg_replace('/ — by .*$/', '', $last->text) : ''), 'created_at' => now()]);

        return response()->json(['ok' => true]);
    }

    /** Delete a lead. The WhatsApp chat and the contact stay; only the deal leaves the pipeline. */
    public function destroy(Request $request, Lead $lead)
    {
        $who = $lead->contact?->name ?: ('+'.$lead->contact?->phone);
        Conversation::where('lead_id', $lead->id)->update(['lead_id' => null]);
        Activity::where('lead_id', $lead->id)->update(['lead_id' => null]);
        $lead->delete();
        \App\Pilot\Log::add($request->user()->agent, 'stage', 'Deleted the lead for '.$who);

        return $request->expectsJson() ? response()->json(['ok' => true]) : redirect()->route('leads')->with('ok', 'Lead deleted. The chat is still in Chats.');
    }

    /** Save one of the owner's own fields on this lead. */
    public function custom(Request $request, Lead $lead)
    {
        $data = $request->validate(['key' => 'required|string|max:30', 'value' => 'nullable|max:500']);
        $f = collect(LeadCard::config()['custom'])->firstWhere('key', $data['key']);
        abort_unless($f, 422, 'That field no longer exists. Reload the page.');
        $v = $data['value'];
        if ($f['type'] === 'select' && $v !== null && $v !== '' && ! in_array($v, $f['options'], true)) {
            return response()->json(['error' => 'Pick one of the listed choices.'], 422);
        }
        $all = (array) $lead->custom;
        if ($v === null || $v === '') {
            unset($all[$f['key']]);
        } else {
            $all[$f['key']] = mb_substr((string) $v, 0, 500);
        }
        $lead->update(['custom' => $all ?: null]);

        return response()->json(['ok' => true]);
    }

    /** Save how the card looks for everyone: fields, order, own fields, spacing. */
    public function config(Request $request)
    {
        abort_unless($request->user()->is_director || $request->user()->can_do('settings'), 403, 'Only the Director or people with Settings access can change the lead card.');
        $in = $request->validate(['fields' => 'required|array|max:60', 'custom' => 'nullable|array|max:30', 'density' => 'nullable|in:compact,comfy',
            'ai_tab' => 'boolean', 'next_step' => 'boolean', 'money' => 'boolean']);

        return response()->json(['ok' => true, 'config' => LeadCard::save($in)]);
    }
}
