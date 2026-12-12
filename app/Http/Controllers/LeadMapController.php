<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\ProspectList;
use App\Pilot\Leads\Finder;
use App\Pilot\Leads\MapSearch;
use App\Pilot\Log;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Lead map: say what and where, watch the map search the area and pin the businesses it finds. */
class LeadMapController extends Controller
{
    public function index()
    {
        $styles = MapSearch::styles();
        $want = (string) \App\Pilot\Settings::get('map_style', 'osm');

        $agents = \App\Models\Agent::where('type', 'ai')->where('enabled', true)->orderByRaw("CASE key WHEN 'sales' THEN 0 WHEN 'leadgen' THEN 1 WHEN 'followup' THEN 2 ELSE 3 END")->get(['id', 'name', 'title', 'key']);
        $channels = \App\Models\Channel::where('is_active', true)->orderByRaw("status = 'connected' desc")->orderBy('id')->get(['id', 'name', 'driver', 'status', 'phone']);
        $resume = \App\Models\LeadMapSearch::where('created_by', auth()->id())->where('status', 'running')->where('updated_at', '>=', now()->subMinutes(6))->latest('id')->value('id');

        return view('leadmap.index', [
            'agents' => $agents, 'channels' => $channels, 'resume' => request('s') ?: $resume,
            'about' => trim((string) \App\Pilot\Settings::get('business_about')),
            'ai' => MapSearch::aiReady(), 'google' => MapSearch::googleReady() && isset($styles['google']), 'osm' => \App\Pilot\Settings::get('map_osm', '0') === '1',
            'styles' => $styles, 'style' => isset($styles[$want]) ? $want : 'osm',
            'googleError' => MapSearch::googleKey() !== '' && ! isset($styles['google']) ? \Illuminate\Support\Facades\Cache::get('leadmap:gtiles-error', 'The Google map could not start.') : null,
            'lists' => ProspectList::withCount('prospects')->latest('updated_at')->limit(200)->get(['id', 'name']),
        ]);
    }

    // ------------------------------------------------------------------ searches that keep running

    /** Starts a search: reads it, finds the place, saves it. The work itself runs in work(), even if you leave the page. */
    public function run(Request $request)
    {
        $data = $request->validate(['text' => 'required|string|max:300', 'google' => 'boolean', 'osm' => 'boolean', 'web' => 'boolean', 'dir' => 'boolean', 'gov' => 'boolean', 'count' => 'nullable|integer|min:5|max:40', 'gcount' => 'nullable|integer|min:20|max:300']);
        $q = MapSearch::parse($data['text']);
        if ($q['where'] === '') {
            return response()->json(['error' => 'Say where to look, e.g. "pesticide dealers in Vadodara".'], 422);
        }
        try {
            $place = MapSearch::place($q['where']);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }
        if (! $place) {
            return response()->json(['error' => 'Could not find "'.$q['where'].'" on the map. Try the city with the state, e.g. "Vadodara, Gujarat".'], 422);
        }
        $s = \App\Models\LeadMapSearch::create([
            'text' => $data['text'], 'what' => mb_substr($q['what'], 0, 120), 'where_name' => mb_substr($place['short'], 0, 120), 'place' => $place,
            'query' => ['tags' => $q['tags'], 'words' => $q['words'], 'guessed' => $q['guessed'] ?? false],
            'sources' => ['google' => $request->boolean('google') && MapSearch::googleReady(), 'osm' => $request->boolean('osm') && \App\Pilot\Settings::get('map_osm', '0') === '1',
                'web' => $request->boolean('web') && MapSearch::aiReady(), 'dir' => $request->boolean('dir') && MapSearch::aiReady(), 'gov' => $request->boolean('gov') && MapSearch::aiReady(),
                'count' => (int) ($data['count'] ?? 20), 'gcount' => (int) ($data['gcount'] ?? 60)],
            'steps' => ['read' => ['done', $q['what']], 'place' => ['done', $place['short']]], 'items' => [], 'status' => 'running', 'created_by' => $request->user()->id,
        ]);
        $this->status('Looking for '.$q['what'].' in '.$place['short'].' on the lead map');

        return response()->json($s->out());
    }

    /** Does the search, saving each step as it goes. Keeps going if the page is closed. */
    public function work(Request $request, \App\Models\LeadMapSearch $search)
    {
        ignore_user_abort(true);
        @set_time_limit(420);
        if ($search->status !== 'running' || ($search->steps['google'] ?? null)) {
            return response()->json(['ok' => true]); // already being done
        }
        $src = (array) $search->sources;
        $place = (array) $search->place;
        $q = (array) $search->query;
        $items = [];
        $step = function (string $k, string $state, string $note = '') use ($search) {
            $st = (array) $search->steps;
            $st[$k] = [$state, mb_substr($note, 0, 200)];
            $search->steps = $st;
            $search->save();
        };
        $dupe = function (array $it) use (&$items) {
            $ph = substr(preg_replace('/\D+/', '', (string) ($it['phone'] ?? '')), -10);
            foreach ($items as $x) {
                if (($ph !== '' && $ph === substr(preg_replace('/\D+/', '', (string) ($x['phone'] ?? '')), -10)) || (! empty($x['company']) && mb_strtolower($x['company']) === mb_strtolower((string) ($it['company'] ?? '')))) {
                    return true;
                }
            }

            return false;
        };
        $push = function (array $list) use (&$items, $dupe, $search) {
            $n = 0;
            foreach ($list as $it) {
                if (! $dupe($it)) {
                    $items[] = $it;
                    $n++;
                }
            }
            $search->items = $items;
            $search->save();

            return $n;
        };
        try {
            // Google Maps
            if (! empty($src['google'])) {
                $step('google', 'run');
                try {
                    $want = (int) ($src['gcount'] ?? 60);
                    $taken = 0;
                    $n = 0;
                    // Pins appear area by area while a big search runs.
                    $found = MapSearch::googlePlacesMany($search->what, $search->where_name, $place['box'], $want, function ($sofar, $done, $all) use ($step, &$taken, &$n, $push) {
                        $n += $push(MapSearch::known(array_slice($sofar, $taken)));
                        $taken = count($sofar);
                        $step('google', 'run', $n.' found · area '.$done.' of '.$all);
                    });
                    $n += $push(MapSearch::known(array_slice($found, $taken)));
                    $step('google', 'done', $n.' found'.($want > 60 && $n < $want ? ' (all Google has here)' : ''));
                } catch (\Throwable $e) {
                    $step('google', 'warn', $e->getMessage());
                }
            } else {
                $step('google', 'skip', MapSearch::googleReady() ? 'off' : 'needs a Google key');
            }
            // OpenStreetMap
            if (! empty($src['osm'])) {
                $step('map', 'run');
                try {
                    $n = $push(MapSearch::known(MapSearch::listings($place['box'], (array) ($q['tags'] ?? []), (array) ($q['words'] ?? []))));
                    $step('map', 'done', $n.' found');
                } catch (\Throwable $e) {
                    $step('map', 'warn', $e->getMessage());
                }
            }
            // Web (AI): the open web, business directories and government / official lists. Then each address goes on the map.
            $kinds = [
                'web' => ['', 'Google, company websites'],
                'dir' => ['Search only business directories and marketplaces: IndiaMART, JustDial, TradeIndia, ExportersIndia, Sulekha, Yellow Pages India, Asklaila and similar. Include the listing URL.', 'IndiaMART, JustDial, TradeIndia'],
                'gov' => ['Search only government and official public sources: data.gov.in datasets, state agriculture / industries department lists of licensed dealers and registered units (often PDF lists on *.gov.in or *.nic.in), district portals, MCA company records, GeM sellers, FSSAI/APEDA/Spices Board/DGFT registered exporters, cooperative and FPO lists (SFAC, NABARD). Copy names, addresses and phone numbers exactly as published in those documents; put the document link in source_url.', 'gov.in, nic.in, data.gov.in'],
            ];
            $aiItems = [];
            $anyAi = false;
            foreach ($kinds as $k => [$hint, $where]) {
                if (empty($src[$k])) {
                    if ($k === 'web') {
                        $step('web', 'skip', MapSearch::aiReady() ? 'off' : 'needs an AI key');
                    }
                    continue;
                }
                $anyAi = true;
                $step($k, 'run', 'reading '.$where.'… up to a minute');
                try {
                    $r = Finder::google($search->what, $search->where_name, (int) ($src['count'] ?? 20), $hint);
                    $got = array_values(array_filter(MapSearch::known(array_map(fn ($it) => $it + ['source' => $k], $r['items'])), function ($it) use ($dupe, &$aiItems) {
                        if ($dupe($it)) {
                            return false;
                        }
                        foreach ($aiItems as $x) {
                            $a = substr(preg_replace('/\D+/', '', (string) ($x['phone'] ?? '')), -10);
                            if (($a !== '' && $a === substr(preg_replace('/\D+/', '', (string) ($it['phone'] ?? '')), -10)) || (! empty($x['company']) && mb_strtolower($x['company']) === mb_strtolower((string) ($it['company'] ?? '')))) {
                                return false;
                            }
                        }

                        return true;
                    }));
                    $aiItems = array_merge($aiItems, $got);
                    $step($k, 'done', count($got).' found · '.count($r['sources'] ?? []).' pages read');
                } catch (\Throwable $e) {
                    $step($k, 'warn', $e->getMessage());
                }
            }
            if ($aiItems) {
                $step('pin', 'run', '0 / '.count($aiItems));
                $on = 0;
                foreach ($aiItems as $i => $it) {
                    $addr = trim(implode(', ', array_filter([$it['address'] ?? '', $it['city'] ?? ''])));
                    $pt = null;
                    if ($addr !== '') {
                        try {
                            $pt = MapSearch::locate($addr, $place['box'], $search->where_name);
                        } catch (\Throwable $e) {
                            $pt = null;
                        }
                    }
                    if ($pt) {
                        $it['lat'] = $pt['lat'];
                        $it['lon'] = $pt['lon'];
                        $it['approx'] = ! $pt['exact'];
                        $on++;
                    }
                    $push([$it]);
                    $step('pin', 'run', ($i + 1).' / '.count($aiItems));
                }
                $step('pin', 'done', $on.' on the map');
            } elseif ($anyAi) {
                $step('pin', 'skip', 'nothing to pin');
            }
            $search->status = 'done';
            $search->save();
        } catch (\Throwable $e) {
            $search->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 290)]);
        }
        $this->status(null);

        return response()->json(['ok' => true]);
    }

    public function show(\App\Models\LeadMapSearch $search)
    {
        return response()->json($search->out());
    }

    /** Past searches, newest first. */
    public function history()
    {
        return response()->json(['searches' => \App\Models\LeadMapSearch::latest('id')->limit(40)->get()->map(fn ($s) => [
            'id' => $s->id, 'what' => $s->what, 'where' => $s->where_name, 'n' => count((array) $s->items), 'phones' => collect((array) $s->items)->filter(fn ($i) => ! empty($i['phone']))->count(),
            'status' => $s->stale() ? 'failed' : $s->status, 'when' => $s->created_at?->diffForHumans(), 'list' => $s->list_id ? route('leadfinder', ['list' => $s->list_id]) : null,
        ])]);
    }

    public function forget(\App\Models\LeadMapSearch $search)
    {
        $search->delete();

        return response()->json(['ok' => true]);
    }

    /**
     * Adds the chosen businesses as leads. Either only into the pipeline, or also starts the WhatsApp conversation:
     * the AI employee you pick sends the first message (AI-written for each business, or your own words) from the number you pick.
     */
    public function launch(Request $request)
    {
        $d = $request->validate(['items' => 'required|array|min:1|max:300', 'search_id' => 'nullable|integer', 'mode' => 'required|in:pipeline,talk',
            'agent_id' => 'nullable|integer|exists:agents,id', 'channel_id' => 'nullable|integer|exists:channels,id', 'message_mode' => 'nullable|in:ai,template',
            'template' => 'nullable|string|max:1000', 'goal' => 'nullable|string|max:400', 'per_day' => 'nullable|integer|min:1|max:100', 'name' => 'nullable|string|max:120']);
        $search = ! empty($d['search_id']) ? \App\Models\LeadMapSearch::find($d['search_id']) : null;
        $title = $d['name'] ?? ($search ? ucfirst($search->what).' in '.$search->where_name : 'Lead map');
        if ($d['mode'] === 'talk' && (empty($d['agent_id']) || empty($d['channel_id']))) {
            return response()->json(['error' => 'Choose who talks to them and from which WhatsApp number.'], 422);
        }
        $list = ProspectList::create(['name' => Str::limit($title, 140, ''), 'source' => 'google', 'query' => $search?->text ?? $title, 'created_by' => $request->user()->id, 'outreach' => 'draft',
            'agent_id' => $d['agent_id'] ?? null, 'channel_id' => $d['channel_id'] ?? null, 'message_mode' => $d['message_mode'] ?? 'ai', 'template' => $d['template'] ?? null,
            'goal' => $d['goal'] ?? null, 'per_day' => $d['per_day'] ?? 30, 'skip_existing' => true]);
        $res = Finder::add($list, $this->rows($d['items']));
        $search?->update(['list_id' => $list->id]);

        if ($d['mode'] === 'pipeline') {
            // Straight into the pipeline as new leads (no message yet), each with where it was found.
            $made = 0;
            foreach ($list->prospects()->whereNotNull('phone')->whereNull('contact_id')->get() as $p) {
                $key = \App\Pilot\WhatsApp\Inbound::phoneKey($p->phone);
                if (\App\Models\Contact::where('phone_key', $key)->exists()) {
                    continue;
                }
                $c = \App\Models\Contact::create(['phone' => $p->phone, 'phone_key' => $key, 'name' => $p->name ?: $p->company, 'city' => $p->city ?: $search?->where_name]);
                $lead = \App\Models\Lead::create(['contact_id' => $c->id, 'source' => 'leadfinder', 'stage' => 'new', 'mode' => 'ai', 'temperature' => 'cold', 'score' => max(10, min(60, (int) ($p->fit ?? 30))),
                    'labels' => ['lead map'], 'assigned_agent_id' => $d['agent_id'] ?? null, 'interest' => $d['goal'] ?? null, 'memory' => [],
                    'notes' => trim(($p->company ? "Business: {$p->company}\n" : '').($p->category ? "Type: {$p->category}\n" : '').($p->address ? "Address: {$p->address}\n" : '').($p->source_url ? "Found at: {$p->source_url}" : ''))]);
                $p->update(['status' => 'existing', 'contact_id' => $c->id, 'lead_id' => $lead->id]);
                $made++;
            }
            Log::add($request->user()->agent, 'leads', "Added {$made} leads from the lead map to the pipeline");

            return response()->json(['ok' => true, 'made' => $made, 'skipped' => $res['no_phone'] ?? 0, 'url' => route('leads'), 'list' => route('leadbank', ['list' => $list->id])]);
        }

        // Start conversations (same engine as Find leads: safe pace, only in working hours, never people already in your chats).
        $n = $list->prospects()->whereNotNull('phone')->whereIn('status', ['new', 'queued', 'failed'])->whereNull('contact_id')->update(['status' => 'queued', 'error' => null]);
        if (! $n) {
            return response()->json(['error' => 'Nothing to send: they have no phone number or are already in your chats.'], 422);
        }
        $list->update(['outreach' => 'sending']);
        Log::add($list->agent, 'outreach', "Started conversations from the lead map: {$n} businesses, up to {$list->per_day} a day");
        $sent = \App\Pilot\Settings::get('ai_replies', '1') === '1' && \App\Pilot\Settings::withinWorkHours() ? \App\Pilot\Leads\Outreach::step($list) : 0;
        if ($sent) {
            \App\Pilot\WhatsApp\Outbox::flush();
        }

        return response()->json(['ok' => true, 'queued' => $n, 'sent_now' => $sent, 'outside_hours' => ! \App\Pilot\Settings::withinWorkHours(), 'hours' => \App\Pilot\Settings::get('work_start').'–'.\App\Pilot\Settings::get('work_end'),
            'agent' => $list->agent?->name, 'waiting' => \App\Pilot\Leads\Outreach::waiting($list->fresh())['text'], 'list' => route('leadfinder', ['list' => $list->id]), 'bank' => route('leadbank', ['list' => $list->id])]);
    }

    /** One preview of the first message, for the launch window. */
    public function preview(Request $request)
    {
        $d = $request->validate(['item' => 'required|array', 'agent_id' => 'nullable|integer|exists:agents,id', 'message_mode' => 'nullable|in:ai,template', 'template' => 'nullable|string|max:1000', 'goal' => 'nullable|string|max:400']);
        $list = new ProspectList(['name' => 'Lead map', 'agent_id' => $d['agent_id'] ?? null, 'message_mode' => $d['message_mode'] ?? 'ai', 'template' => $d['template'] ?? null, 'goal' => $d['goal'] ?? null]);
        $row = $this->rows([$d['item']])[0];
        $p = new \App\Models\Prospect(['name' => $row['name'], 'company' => $row['company'], 'city' => $row['city'], 'category' => $row['category'], 'phone' => $row['phone']]);
        try {
            return response()->json(['text' => \App\Pilot\Leads\Outreach::compose($list, $p)]);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    private function rows(array $items): array
    {
        return array_map(fn ($it) => [
            'company' => (string) ($it['company'] ?? ''), 'name' => (string) ($it['name'] ?? ''), 'phone' => (string) ($it['phone'] ?? ''), 'city' => (string) ($it['city'] ?? ''),
            'address' => (string) ($it['address'] ?? ''), 'website' => (string) ($it['website'] ?? ''), 'category' => (string) ($it['category'] ?? ''), 'source_url' => (string) ($it['source_url'] ?? ''),
            'fit' => $it['fit'] ?? null, 'fit_reason' => (string) ($it['fit_reason'] ?? ''), 'keep_without_phone' => false,
            'extra' => array_filter(['Map' => isset($it['lat']) ? 'https://www.google.com/maps?q='.$it['lat'].','.$it['lon'] : null, 'Rating' => isset($it['rating']) ? $it['rating'].' ('.($it['reviews'] ?? 0).' reviews)' : null,
                'Found on' => match ($it['source'] ?? '') { 'google' => 'Google Maps', 'map' => 'OpenStreetMap', 'dir' => 'Business directory', 'gov' => 'Government / official list', default => 'Web search' }]),
        ], $items);
    }

    /** Step 1: read the request and find the place. */
    public function start(Request $request)
    {
        $data = $request->validate(['text' => 'required|string|max:300', 'where' => 'nullable|string|max:100']);
        $q = MapSearch::parse($data['text']);
        if (! empty($data['where'])) {
            $q['where'] = $data['where'];
        }
        if ($q['where'] === '') {
            return response()->json(['error' => 'Say where to look, e.g. "pesticide dealers in Vadodara".'], 422);
        }
        try {
            $place = MapSearch::place($q['where']);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 502);
        }
        if (! $place) {
            return response()->json(['error' => 'Could not find "'.$q['where'].'" on the map. Try the city name with the state, e.g. "Vadodara, Gujarat".'], 422);
        }
        $this->status('Looking for '.$q['what'].' in '.$place['short'].' on the lead map');

        return response()->json(['q' => $q, 'place' => $place, 'ai' => MapSearch::aiReady()]);
    }

    /** Step 2: businesses mapped on OpenStreetMap in that area (exact locations). */
    public function listings(Request $request)
    {
        $d = $request->validate(['box' => 'required|array|size:4', 'box.*' => 'numeric', 'tags' => 'nullable|array', 'words' => 'nullable|array']);
        try {
            $items = MapSearch::listings(array_map('floatval', $d['box']), array_values(array_filter((array) ($d['tags'] ?? []), fn ($t) => is_array($t) && count($t) === 2)), array_map('strval', (array) ($d['words'] ?? [])));
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage(), 'items' => []], 200);
        }

        return response()->json(['items' => MapSearch::known($items)]);
    }

    /** Step 3: the AI searches the web (Google, IndiaMART, JustDial) for businesses with phone numbers. */
    public function web(Request $request)
    {
        $d = $request->validate(['what' => 'required|string|max:120', 'where' => 'required|string|max:100', 'count' => 'nullable|integer|min:5|max:40', 'hints' => 'nullable|string|max:300']);
        @set_time_limit(240);
        try {
            $r = Finder::google($d['what'], $d['where'], (int) ($d['count'] ?? 20), (string) ($d['hints'] ?? ''));
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage(), 'items' => []], 200);
        }
        $items = array_map(fn ($it) => $it + ['source' => 'web'], $r['items']);

        return response()->json(['items' => MapSearch::known($items), 'sources' => array_slice($r['sources'] ?? [], 0, 10)]);
    }

    /** Google Maps business search (needs a Google Maps key in Settings). */
    public function google(Request $request)
    {
        $d = $request->validate(['what' => 'required|string|max:120', 'where' => 'required|string|max:100', 'box' => 'required|array|size:4', 'box.*' => 'numeric']);
        if (! MapSearch::googleReady()) {
            return response()->json(['error' => 'Add a Google Maps key in Settings → AI → Maps to search Google Maps.', 'items' => []]);
        }
        try {
            $items = MapSearch::googlePlaces($d['what'], $d['where'], array_map('floatval', $d['box']));
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage(), 'items' => []]);
        }

        return response()->json(['items' => MapSearch::known($items)]);
    }

    /** Puts one web result on the map from its address. */
    public function locate(Request $request)
    {
        $d = $request->validate(['address' => 'required|string|max:300', 'box' => 'required|array|size:4', 'box.*' => 'numeric', 'where' => 'required|string|max:100']);
        try {
            $p = MapSearch::locate($d['address'], array_map('floatval', $d['box']), $d['where']);
        } catch (\Throwable $e) {
            $p = null;
        }

        return response()->json(['point' => $p]);
    }

    /** Your own customers by city (for the "My customers" layer) and what you have in one place. */
    public function customers()
    {
        $rows = \App\Models\Contact::whereNotNull('city')->where('city', '!=', '')
            ->selectRaw('city, count(*) as n')->groupBy('city')->orderByDesc('n')->limit(30)->get();
        $won = \App\Models\Lead::where('stage', 'won')->join('contacts', 'contacts.id', '=', 'leads.contact_id')->selectRaw('lower(contacts.city) as c, count(*) as n')->groupBy('c')->pluck('n', 'c');
        $out = $rows->map(fn ($r) => ['city' => $r->city, 'n' => (int) $r->n, 'won' => (int) ($won[mb_strtolower($r->city)] ?? 0)])->values();

        return response()->json(['cities' => $out]);
    }

    public function city(Request $request)
    {
        $d = $request->validate(['city' => 'required|string|max:100']);
        try {
            $p = MapSearch::place($d['city'].', India');
        } catch (\Throwable $e) {
            $p = null;
        }

        return response()->json(['point' => $p ? ['lat' => $p['lat'], 'lon' => $p['lon']] : null]);
    }

    /** How many customers, leads and orders you already have in the searched place. */
    public function here(Request $request)
    {
        $d = $request->validate(['place' => 'required|string|max:100']);
        $like = '%'.trim(explode(',', $d['place'])[0]).'%';
        $contacts = \App\Models\Contact::where('city', 'like', $like)->pluck('id');
        $leads = \App\Models\Lead::whereIn('contact_id', $contacts);

        return response()->json([
            'contacts' => $contacts->count(), 'open' => (clone $leads)->whereNotIn('stage', \App\Pilot\Pipeline::CLOSED)->count(),
            'won' => (clone $leads)->where('stage', 'won')->count(), 'orders' => \App\Models\Order::whereIn('contact_id', $contacts)->count(),
            'agro' => (bool) preg_match('/agro|seed|fertili|pesticide|krishi|farm|crop|hydrogel/i', \App\Pilot\Settings::get('business_about').' '.\App\Pilot\Settings::get('business_name')),
        ]);
    }

    /** Saves the chosen businesses as a lead list (then: check WhatsApp, send an intro, from Find leads). */
    /** Saves the chosen businesses in the Lead Bank: into a new list or one that exists. No message is sent. */
    public function save(Request $request)
    {
        $d = $request->validate(['items' => 'required|array|min:1|max:300', 'name' => 'nullable|string|max:120', 'list_id' => 'nullable|integer|exists:prospect_lists,id',
            'query' => 'nullable|string|max:300', 'search_id' => 'nullable|integer', 'bank_dupes' => 'nullable|boolean']);
        $items = array_map(fn ($r) => ['keep_without_phone' => true] + $r, $this->rows($d['items']));
        $q = trim((string) ($d['query'] ?? '')) ?: 'Lead map';
        $name = trim((string) ($d['name'] ?? ''));
        $list = ! empty($d['list_id']) ? ProspectList::findOrFail($d['list_id'])
            : ProspectList::create(['name' => Str::limit($name !== '' ? $name : Str::ucfirst($q), 140, ''), 'source' => 'google', 'query' => $q, 'created_by' => $request->user()->id, 'outreach' => 'draft']);
        $res = Finder::add($list, $items, ['bank_dupes' => (bool) ($d['bank_dupes'] ?? false)]);
        unset($res['ids']);
        $list->touch();
        if (! empty($d['search_id'])) {
            \App\Models\LeadMapSearch::whereKey($d['search_id'])->update(['list_id' => $list->id]);
        }
        Log::add($request->user()->agent, 'leads', "Saved {$res['added']} leads from the lead map in the Lead Bank (\"{$list->name}\")");
        $this->status(null);

        return response()->json(['ok' => true, 'list_id' => $list->id, 'list' => $list->name, 'url' => route('leadbank', ['list' => $list->id]),
            'talk' => route('leadfinder', ['list' => $list->id, 'start' => 1])] + $res);
    }

    /** Shows the work on the 3D office: the growth / sales AI employee is "out finding leads". */
    private function status(?string $text): void
    {
        $a = Agent::where('type', 'ai')->where('enabled', true)->whereIn('key', ['leadgen', 'growth', 'ads', 'sales'])->orderByRaw("CASE key WHEN 'leadgen' THEN 0 WHEN 'growth' THEN 1 WHEN 'ads' THEN 2 ELSE 3 END")->first();
        $a?->update(['status_text' => $text ? Str::limit($text, 120) : null]);
    }
}
