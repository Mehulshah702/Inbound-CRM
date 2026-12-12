<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\Lead;
use App\Models\Prospect;
use App\Models\ProspectList;
use App\Pilot\Leads\Bank;
use App\Pilot\Leads\Finder;
use App\Pilot\Leads\Outreach;
use App\Pilot\Leads\Sheet;
use App\Pilot\Log;
use App\Pilot\Pipeline;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** The Lead Bank: one place for every saved lead, with lists, filters, current status and full details. */
class LeadBankController extends Controller
{
    private const FILTERS = ['q', 'list', 'status', 'stage', 'city', 'category', 'source', 'phone', 'wa', 'added', 'fit', 'sort'];

    public function index(Request $request)
    {
        return view('leadbank.index', [
            'lists' => $this->lists(),
            'stages' => Pipeline::stages(),
            'statuses' => Bank::STATUSES,
            'sources' => Bank::SOURCES,
            'cities' => Prospect::whereNotNull('city')->where('city', '!=', '')->selectRaw('city, COUNT(*) n')->groupBy('city')->orderByDesc('n')->limit(300)->pluck('city'),
            'categories' => Prospect::whereNotNull('category')->where('category', '!=', '')->selectRaw('category, COUNT(*) n')->groupBy('category')->orderByDesc('n')->limit(300)->pluck('category'),
            'agents' => Agent::where('type', 'ai')->where('enabled', true)->orderBy('name')->get(['id', 'name', 'title']),
            'fields' => Finder::FIELDS,
            'filters' => array_filter($request->only(self::FILTERS), fn ($v) => $v !== null && $v !== ''),
        ]);
    }

    /** JSON: one page of leads for the filters, plus the numbers on top. */
    public function data(Request $request)
    {
        $f = $request->only(self::FILTERS);
        $per = in_array((int) $request->query('per'), [25, 50, 100, 200], true) ? (int) $request->query('per') : 50;
        $page = Bank::query($f)->paginate($per);
        $leads = Lead::whereIn('id', collect($page->items())->pluck('bank_lead_id')->filter()->unique())->with('assignee:id,name')->get()->keyBy('id');
        $lists = ProspectList::whereIn('id', collect($page->items())->pluck('prospect_list_id')->unique())->pluck('name', 'id');

        $base = $f;
        unset($base['status'], $base['stage'], $base['sort']);

        return response()->json([
            'rows' => collect($page->items())->map(fn ($p) => $this->row($p, $leads[$p->bank_lead_id] ?? null, $lists[$p->prospect_list_id] ?? ''))->values(),
            'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total(), 'per' => $per,
            'counts' => [
                'all' => Bank::query($base)->count(),
                'new' => Bank::query($base + ['status' => 'new'])->count(),
                'pipeline' => Bank::query($base + ['status' => 'pipeline'])->count(),
                'won' => Bank::query($base + ['status' => 'won'])->count(),
                'nophone' => Bank::query($base + ['status' => 'nophone'])->count(),
                'week' => Bank::query($base + ['added' => '7d'])->count(),
            ],
        ]);
    }

    private function row(Prospect $p, ?Lead $lead, string $list): array
    {
        [$key, $label, $tone] = Bank::status($p, $lead);

        return ['id' => $p->id, 'name' => $p->name, 'company' => $p->company, 'phone' => $p->phone, 'city' => $p->city, 'category' => $p->category,
            'fit' => $p->fit, 'wa' => $p->wa, 'list' => $list, 'list_id' => $p->prospect_list_id, 'status' => $key, 'label' => $label, 'tone' => $tone,
            'lead_id' => $lead?->id, 'agent' => $lead?->assignee?->name, 'added' => $p->created_at?->toIso8601String()];
    }

    /** JSON: everything about one saved lead. */
    public function show(Prospect $prospect)
    {
        $leadId = Bank::query([])->where('prospects.id', $prospect->id)->value('bank_lead_id');
        $lead = $leadId ? Lead::with('contact', 'assignee:id,name')->find($leadId) : null;
        [$key, $label, $tone] = Bank::status($prospect, $lead);
        $others = $prospect->phone_key ? Prospect::where('phone_key', $prospect->phone_key)->where('id', '!=', $prospect->id)->with('list:id,name')->limit(10)->get()
            ->map(fn ($o) => ['id' => $o->id, 'list' => $o->list?->name, 'list_id' => $o->prospect_list_id, 'added' => $o->created_at?->format('d M Y')]) : collect();
        $orders = $lead ? \App\Models\Order::where('contact_id', $lead->contact_id)->count() : 0;
        $conv = $lead ? \App\Models\Conversation::where('lead_id', $lead->id)->latest('id')->first() : null;
        $lastMsg = $conv ? \App\Models\Message::where('conversation_id', $conv->id)->latest('id')->first() : null;

        $timeline = array_values(array_filter([
            ['when' => $prospect->created_at, 'text' => 'Saved in "'.($prospect->list?->name ?? 'a list').'"'],
            $prospect->sent_at ? ['when' => $prospect->sent_at, 'text' => 'First message sent'.($prospect->message ? ': "'.Str::limit($prospect->message, 140).'"' : '')] : null,
            $lead ? ['when' => $lead->created_at, 'text' => 'Became a lead in the sales pipeline'] : null,
            $lastMsg ? ['when' => $lastMsg->created_at, 'text' => ($lastMsg->direction === 'in' ? 'Last message from them' : 'Last message to them').($lastMsg->body ? ': "'.Str::limit($lastMsg->body, 120).'"' : '')] : null,
            $lead && in_array($lead->stage, ['won', 'lost'], true) ? ['when' => $lead->updated_at, 'text' => $lead->stage === 'won' ? 'Won: now a customer' : 'Marked lost'] : null,
        ]));
        usort($timeline, fn ($a, $b) => $a['when'] <=> $b['when']);

        return response()->json([
            'p' => $prospect->only(['id', 'name', 'company', 'phone', 'email', 'city', 'address', 'website', 'category', 'notes', 'source_url', 'fit', 'fit_reason', 'wa', 'error', 'message']) + [
                'extra' => (object) ($prospect->extra ?? []), 'list' => $prospect->list?->name, 'list_id' => $prospect->prospect_list_id,
                'source' => Bank::SOURCES[$prospect->list?->source ?? ''] ?? 'Saved', 'added' => $prospect->created_at?->format('d M Y, g:i A')],
            'status' => ['key' => $key, 'label' => $label, 'tone' => $tone],
            'lead' => $lead ? ['id' => $lead->id, 'url' => route('leads.show', $lead), 'stage' => $label, 'temperature' => $lead->temperature, 'score' => $lead->score,
                'agent' => $lead->assignee?->name, 'chat' => $conv ? route('inbox', ['c' => $conv->id]) : null, 'orders' => $orders] : null,
            'others' => $others,
            'timeline' => array_map(fn ($t) => ['when' => $t['when']?->format('d M Y, g:i A'), 'text' => $t['text']], $timeline),
        ]);
    }

    public function update(Request $request, Prospect $prospect)
    {
        $d = $request->validate(['name' => 'nullable|string|max:150', 'company' => 'nullable|string|max:150', 'phone' => 'nullable|string|max:40', 'email' => 'nullable|string|max:150',
            'city' => 'nullable|string|max:120', 'address' => 'nullable|string|max:300', 'website' => 'nullable|string|max:300', 'category' => 'nullable|string|max:150', 'notes' => 'nullable|string|max:2000']);
        if (array_key_exists('phone', $d)) {
            $phone = Finder::phone($d['phone']);
            if ($d['phone'] && ! $phone) {
                return response()->json(['error' => 'That phone number looks incomplete.'], 422);
            }
            $d['phone'] = $phone;
            $d['phone_key'] = $phone ? \App\Pilot\WhatsApp\Inbound::phoneKey($phone) : null;
            if ($phone !== $prospect->phone) {
                $d['wa'] = 'unknown';
            }
        }
        $prospect->update($d);

        return response()->json(['ok' => true]);
    }

    /** Adds one lead by hand. */
    public function store(Request $request)
    {
        $d = $request->validate(['name' => 'nullable|string|max:150', 'company' => 'nullable|string|max:150', 'phone' => 'nullable|string|max:40', 'email' => 'nullable|string|max:150',
            'city' => 'nullable|string|max:120', 'address' => 'nullable|string|max:300', 'website' => 'nullable|string|max:300', 'category' => 'nullable|string|max:150', 'notes' => 'nullable|string|max:2000',
            'list_id' => 'nullable|integer|exists:prospect_lists,id', 'list_name' => 'nullable|string|max:120']);
        if (! trim(($d['name'] ?? '').($d['company'] ?? '').($d['phone'] ?? ''))) {
            return response()->json(['error' => 'Give at least a name, business or phone number.'], 422);
        }
        if (! empty($d['phone']) && ! Finder::phone($d['phone'])) {
            return response()->json(['error' => 'That phone number looks incomplete.'], 422);
        }
        $list = $this->listFor($request, $d['list_id'] ?? null, $d['list_name'] ?? null, 'Added by hand', 'manual');
        $res = Finder::add($list, [array_intersect_key($d, Finder::FIELDS) + ['keep_without_phone' => true]], ['bank_dupes' => false]);
        if (! $res['added']) {
            return response()->json(['error' => 'That number is already in "'.$list->name.'".'], 422);
        }
        $list->touch();

        return response()->json(['ok' => true, 'id' => $res['ids'][0] ?? null]);
    }

    /**
     * One tap on a row: put the lead in the pipeline and have an AI employee start the WhatsApp conversation.
     * The AI writes a personal first message (or answers, if the customer wrote last). It goes out in working hours,
     * spaced from other first messages so the number stays safe.
     */
    public function start(Request $request, Prospect $prospect)
    {
        if (! $prospect->phone) {
            return response()->json(['error' => 'This lead has no phone number. Add one first.'], 422);
        }
        if (\App\Pilot\Settings::get('ai_replies', '1') !== '1') {
            return response()->json(['error' => 'AI replies are turned off. Turn on "AI on" in the side menu first.'], 422);
        }
        $channel = \App\Models\Channel::where('is_active', true)->orderByRaw("status = 'connected' desc")->orderBy('id')->first();
        if (! $channel) {
            return response()->json(['error' => 'No WhatsApp number is linked yet. Link one under WhatsApp first.', 'url' => route('channels')], 422);
        }
        $agent = $this->starter();
        $lead = Bank::toPipeline($prospect, ['agent_id' => $agent?->id, 'label' => 'lead bank']);
        if (! $lead) {
            return response()->json(['error' => 'Could not add this lead.'], 422);
        }
        $lead->load('contact');
        if ($lead->contact?->opted_out || $lead->contact?->blocked_at) {
            return response()->json(['error' => 'This person asked not to be messaged.'], 422);
        }
        if (in_array($lead->stage, ['won', 'lost'], true)) {
            $lead->update(['stage' => 'new']);
        }
        if (! $lead->assigned_agent_id && $agent) {
            $lead->update(['assigned_agent_id' => $agent->id]);
        }
        $about = trim((string) \App\Pilot\Settings::get('business_name')) ?: 'our company';
        $n = \App\Pilot\Agents\Kickoff::queue([$lead], ['goal' => 'Introduce '.$about.' and its products, learn what they need, and ask if they would like to buy or stock them.',
            'channel_id' => $channel->id, 'gap' => 60, 'agent_id' => $lead->assigned_agent_id], $request->user()->name);
        if (! $n) {
            return response()->json(['error' => 'Could not start this conversation.'], 422);
        }
        $who = optional(\App\Models\Agent::find($lead->assigned_agent_id))->name ?? 'The AI';
        $ahead = max(0, \App\Pilot\Agents\Kickoff::waiting() - 1);
        $when = ! \App\Pilot\Settings::withinWorkHours() ? 'when work starts at '.\App\Pilot\Settings::nextWorkStart()->format('g:i A, D')
            : ($channel->status !== 'connected' ? 'as soon as WhatsApp reconnects' : ($ahead ? 'after '.$ahead.' other '.($ahead === 1 ? 'chat' : 'chats').' (about '.max(1, $ahead).' min)' : 'within a minute'));
        Log::add($request->user()->agent, 'outreach', 'Started a WhatsApp conversation with '.($prospect->company ?: $prospect->name ?: '+'.$prospect->phone).' from the Lead Bank', $lead->id);

        return response()->json(['ok' => true, 'lead_id' => $lead->id, 'agent' => $who, 'message' => $who.' will message '.($prospect->name ?: $prospect->company ?: 'them').' '.$when.'.']);
    }

    /** The AI employee who starts conversations: the sales head if there is one, else the sales desk. */
    private function starter(): ?Agent
    {
        $ai = Agent::where('type', 'ai')->where('enabled', true);

        return (clone $ai)->where('title', 'like', '%sales%')->orderByRaw("title like '%head%' desc")->orderBy('id')->first()
            ?? (clone $ai)->where('key', 'sales')->first();
    }

    /**
     * Read a photo of a visiting card (or a shop board, letterhead, bill, WhatsApp screenshot) and return the lead details
     * found on it. Nothing is saved here: the person checks the details and saves them.
     */
    public function scan(Request $request)
    {
        $request->validate(['photo' => 'required|file|max:12288|mimetypes:image/jpeg,image/png,image/webp,image/gif']);
        $file = $request->file('photo');
        if (\App\Pilot\Ai\LlmClient::provider() === 'local') {
            return response()->json(['error' => 'Reading cards needs an AI key. Add one in Settings, AI.', 'url' => route('settings').'#ai'], 422);
        }
        $prompt = "This is a photo of a business visiting card, or something similar (shop board, letterhead, bill, flyer, screenshot). It may show one or more cards, maybe a front and a back.\n"
            ."Read every business or person on it. Reply with JSON only, no other text, in this shape:\n"
            .'{"cards":[{"name":"person\'s name","company":"business name","phone":"main mobile number with country code if shown","phone2":"other number","email":"","city":"city or town","address":"full address","website":"","category":"what the business does, a few words, e.g. Agro dealer, Pesticide shop","notes":"designation, GST number, products or anything else useful"}]}'
            ."\nUse an empty string for anything not shown. Do not make anything up. Prefer a mobile number for phone. If nothing readable is on it, reply {\"cards\":[]}.";
        try {
            $text = app(\App\Pilot\Ai\LlmClient::class)->see($prompt, $file->getRealPath(), $file->getMimeType() ?: 'image/jpeg', 1200);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[Pilot] card scan failed: '.$e->getMessage());

            return response()->json(['error' => 'Could not read the photo: '.Str::limit($e->getMessage(), 160)], 422);
        }
        $j = \App\Pilot\Ai\LlmClient::json($text) ?? [];
        $cards = [];
        foreach ((array) ($j['cards'] ?? (isset($j['name']) || isset($j['phone']) ? [$j] : [])) as $c) {
            if (! is_array($c)) {
                continue;
            }
            $c = array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', $c);
            $phone = Finder::phone($c['phone'] ?? '') ?: Finder::phone($c['phone2'] ?? '');
            $other = Finder::phone($c['phone2'] ?? '');
            $notes = trim(($c['notes'] ?? '').($other && $other !== $phone ? "\nOther number: +".$other : ''));
            $card = ['name' => Str::limit($c['name'] ?? '', 150, ''), 'company' => Str::limit($c['company'] ?? '', 150, ''), 'phone' => $phone ?: ($c['phone'] ?? ''),
                'email' => Str::limit($c['email'] ?? '', 150, ''), 'city' => Str::limit($c['city'] ?? '', 120, ''), 'address' => Str::limit($c['address'] ?? '', 300, ''),
                'website' => Str::limit($c['website'] ?? '', 300, ''), 'category' => Str::limit($c['category'] ?? '', 150, ''), 'notes' => Str::limit($notes, 2000, '')];
            if (trim($card['name'].$card['company'].$card['phone'])) {
                $key = $phone ? \App\Pilot\WhatsApp\Inbound::phoneKey($phone) : null;
                $card['saved'] = $key ? Prospect::where('phone_key', $key)->exists() : false;
                $cards[] = $card;
            }
        }

        return response()->json(['ok' => true, 'cards' => $cards]);
    }

    /** Actions on many leads at once: the ids chosen, or everything matching the filters ("all"). */
    public function bulk(Request $request)
    {
        $d = $request->validate(['action' => 'required|in:pipeline,move,copy,delete,skip,restore,talk', 'ids' => 'nullable|array|max:5000', 'ids.*' => 'integer',
            'all' => 'nullable|boolean', 'filters' => 'nullable|array', 'list_id' => 'nullable|integer|exists:prospect_lists,id', 'list_name' => 'nullable|string|max:120',
            'agent_id' => 'nullable|integer|exists:agents,id']);
        $ids = ! empty($d['all']) ? Bank::query(array_intersect_key((array) ($d['filters'] ?? []), array_flip(self::FILTERS)))->limit(5000)->pluck('prospects.id')->all() : ($d['ids'] ?? []);
        if (! $ids) {
            return response()->json(['error' => 'Choose some leads first.'], 422);
        }
        $q = fn () => Prospect::whereIn('id', $ids);
        $n = 0;
        switch ($d['action']) {
            case 'pipeline':
                foreach ($q()->get() as $p) {
                    $n += Bank::toPipeline($p, ['agent_id' => $d['agent_id'] ?? null]) ? 1 : 0;
                }
                Log::add($request->user()->agent, 'leads', "Added {$n} leads from the Lead Bank to the pipeline");

                return response()->json(['ok' => true, 'count' => $n, 'skipped' => count($ids) - $n, 'url' => route('leads')]);
            case 'move':
            case 'copy':
            case 'talk':
                $list = $this->listFor($request, $d['action'] === 'talk' ? null : ($d['list_id'] ?? null), $d['list_name'] ?? ($d['action'] === 'talk' ? 'Talk to '.count($ids).' leads, '.now()->format('d M') : null), 'Lead Bank list', 'manual');
                if ($d['action'] === 'move') {
                    $n = $q()->where('prospect_list_id', '!=', $list->id)->update(['prospect_list_id' => $list->id]);
                } else {
                    $items = $q()->get()->map(fn ($p) => $p->only(array_keys(Finder::FIELDS)) + ['source_url' => $p->source_url, 'fit' => $p->fit, 'fit_reason' => $p->fit_reason, 'extra' => $p->extra, 'keep_without_phone' => $d['action'] === 'copy'])->all();
                    $n = Finder::add($list, $items)['added'];
                }
                $list->touch();

                return response()->json(['ok' => true, 'count' => $n, 'list_id' => $list->id,
                    'url' => $d['action'] === 'talk' ? route('leadfinder', ['list' => $list->id, 'start' => 1]) : null]);
            case 'delete':
                $n = $q()->where('status', '!=', 'contacted')->delete();

                return response()->json(['ok' => true, 'count' => $n, 'kept' => count($ids) - $n]);
            case 'skip':
                $n = $q()->whereIn('status', ['new', 'queued', 'failed', 'existing'])->update(['status' => 'skipped']);

                return response()->json(['ok' => true, 'count' => $n]);
            case 'restore':
                $n = $q()->whereIn('status', ['skipped', 'failed', 'queued'])->update(['status' => 'new', 'error' => null]);

                return response()->json(['ok' => true, 'count' => $n]);
        }

        return response()->json(['ok' => true]);
    }

    /** Excel or CSV of the chosen leads, or of everything matching the filters. */
    public function export(Request $request)
    {
        $q = Bank::query($request->only(self::FILTERS));
        if ($ids = array_filter(array_map('intval', explode(',', (string) $request->query('ids'))))) {
            $q->whereIn('prospects.id', $ids);
        }
        $rows = $q->limit(20000)->get();
        $leads = Lead::whereIn('id', $rows->pluck('bank_lead_id')->filter()->unique())->get()->keyBy('id');
        $lists = ProspectList::pluck('name', 'id');
        $extraKeys = $rows->flatMap(fn ($p) => array_keys((array) $p->extra))->unique()->take(30)->values()->all();
        $header = array_merge(['Name', 'Business', 'Phone', 'Email', 'City', 'Address', 'Website', 'Type', 'Status', 'List', 'Fit', 'On WhatsApp', 'Notes', 'Added'], $extraKeys);
        $out = $rows->map(function ($p) use ($leads, $lists, $extraKeys) {
            [, $label] = Bank::status($p, $leads[$p->bank_lead_id] ?? null);

            return array_merge([(string) $p->name, (string) $p->company, $p->phone ? '+'.$p->phone : '', (string) $p->email, (string) $p->city, (string) $p->address, (string) $p->website,
                (string) $p->category, $label, (string) ($lists[$p->prospect_list_id] ?? ''), (string) $p->fit, $p->wa, (string) $p->notes, $p->created_at?->format('Y-m-d')],
                array_map(fn ($k) => (string) (((array) $p->extra)[$k] ?? ''), $extraKeys));
        })->all();
        $name = 'lead-bank-'.now()->format('Y-m-d');
        if ($request->query('format') === 'csv') {
            return response(Sheet::toCsv($header, $out), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"{$name}.csv\""]);
        }

        return response(Sheet::toXlsx($header, $out, 'Lead Bank'), 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => "attachment; filename=\"{$name}.xlsx\""]);
    }

    /** New empty list. */
    public function list(Request $request)
    {
        $d = $request->validate(['name' => 'required|string|max:120']);
        $list = ProspectList::create(['name' => $d['name'], 'source' => 'manual', 'query' => $d['name'], 'created_by' => $request->user()->id, 'outreach' => 'draft']);

        return response()->json(['ok' => true, 'id' => $list->id, 'lists' => $this->lists()]);
    }

    /** JSON list of lists (also used by the lead map's Save window). */
    public function lists()
    {
        return ProspectList::withCount('prospects')->latest('updated_at')->get(['id', 'name', 'source', 'outreach', 'updated_at'])
            ->map(fn ($l) => ['id' => $l->id, 'name' => $l->name, 'source' => $l->source, 'outreach' => $l->outreach, 'count' => $l->prospects_count,
                'waiting' => $l->outreach === 'sending' ? Outreach::waiting($l)['text'] : null])->values();
    }

    private function listFor(Request $request, ?int $id, ?string $name, string $fallback, string $source): ProspectList
    {
        if ($id) {
            return ProspectList::findOrFail($id);
        }

        return ProspectList::create(['name' => Str::limit(trim((string) $name) ?: $fallback, 140, ''), 'source' => $source, 'query' => trim((string) $name) ?: $fallback,
            'created_by' => $request->user()->id, 'outreach' => 'draft']);
    }
}
