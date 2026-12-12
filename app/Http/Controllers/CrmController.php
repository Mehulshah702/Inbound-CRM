<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\Order;
use App\Models\Product;
use App\Models\Ticket;
use App\Pilot\Orders;
use App\Pilot\Pipeline;
use Illuminate\Http\Request;

class CrmController extends Controller
{
    /** @deprecated The stages are editable now: use App\Pilot\Pipeline::labels(). */
    public const STAGES = ['new' => 'New', 'engaged' => 'Talking', 'qualified' => 'Interested', 'order_pending' => 'Order pending', 'won' => 'Won', 'lost' => 'Lost'];

    /** The filters the pipeline screen understands, read from the query string. */
    private function leadFilters(Request $request): array
    {
        $arr = fn ($k) => array_values(array_filter((array) $request->query($k, []), fn ($v) => is_string($v) && $v !== ''));

        return [
            'q' => trim((string) $request->query('q', '')),
            'owner' => in_array($request->query('owner'), ['me', 'none'], true) ? $request->query('owner') : (ctype_digit((string) $request->query('owner')) ? (int) $request->query('owner') : null),
            't' => array_values(array_intersect($arr('t') ?: (is_string($request->query('t')) ? [$request->query('t')] : []), ['hot', 'warm', 'cold'])),
            'stages' => $arr('st'),
            'status' => in_array($request->query('status'), ['open', 'won', 'lost'], true) ? $request->query('status') : null,
            'created' => in_array($request->query('created'), ['today', '7', '30', '90'], true) ? $request->query('created') : null,
            'updated' => in_array($request->query('updated'), ['today', '7', '30', '90'], true) ? $request->query('updated') : null,
            'task' => in_array($request->query('task'), ['none', 'overdue', 'today', 'later'], true) ? $request->query('task') : null,
            'source' => array_key_exists((string) $request->query('source'), Lead::SOURCES) ? $request->query('source') : null,
            'ctype' => array_key_exists((string) $request->query('ctype'), \App\Models\Product::TYPES) ? $request->query('ctype') : null,
            'quiet' => $request->boolean('quiet'),
            'vmin' => is_numeric($request->query('vmin')) ? (float) $request->query('vmin') : null,
            'vmax' => is_numeric($request->query('vmax')) ? (float) $request->query('vmax') : null,
            'tags' => array_map(fn ($t) => mb_substr($t, 0, 30), $arr('tag')),
            'tagmode' => $request->query('tagmode') === 'all' ? 'all' : 'any',
        ];
    }

    private function leadQuery(array $f, string $pipe, Request $request)
    {
        $since = fn ($v) => $v === 'today' ? now()->startOfDay() : now()->subDays((int) $v);

        return Lead::with('contact', 'campaign', 'conversation', 'assignee')->withCount('orders')
            ->where(fn ($w) => $pipe === Pipeline::MAIN ? $w->whereNull('pipeline')->orWhere('pipeline', '')->orWhere('pipeline', Pipeline::MAIN) : $w->where('pipeline', $pipe))
            ->when($f['q'] !== '', fn ($x) => $x->where(fn ($w) => $w->where('interest', 'like', "%{$f['q']}%")->orWhere('summary', 'like', "%{$f['q']}%")->orWhere('notes', 'like', "%{$f['q']}%")->orWhere('labels', 'like', "%{$f['q']}%")
                ->orWhereHas('contact', fn ($c) => $c->where('name', 'like', "%{$f['q']}%")->orWhere('city', 'like', "%{$f['q']}%")
                    ->when(preg_replace('/\D/', '', $f['q']) !== '', fn ($c) => $c->orWhere('phone', 'like', '%'.preg_replace('/\D/', '', $f['q']).'%')))))
            ->when($f['owner'] === 'me', fn ($x) => $x->where('assigned_agent_id', $request->user()->agent?->id ?? 0))
            ->when($f['owner'] === 'none', fn ($x) => $x->whereNull('assigned_agent_id'))
            ->when(is_int($f['owner']), fn ($x) => $x->where('assigned_agent_id', $f['owner']))
            ->when($f['t'], fn ($x) => $x->whereIn('temperature', $f['t']))
            ->when($f['stages'], fn ($x) => $x->whereIn('stage', $f['stages']))
            ->when($f['status'] === 'open', fn ($x) => $x->whereNotIn('stage', Pipeline::CLOSED))
            ->when(in_array($f['status'], ['won', 'lost'], true), fn ($x) => $x->where('stage', $f['status']))
            ->when($f['created'], fn ($x) => $x->where('created_at', '>=', $since($f['created'])))
            ->when($f['updated'], fn ($x) => $x->where('updated_at', '>=', $since($f['updated'])))
            ->when($f['task'] === 'none', fn ($x) => $x->whereNull('next_followup_at')->whereNotIn('stage', Pipeline::CLOSED))
            ->when($f['task'] === 'overdue', fn ($x) => $x->where('next_followup_at', '<', now()))
            ->when($f['task'] === 'today', fn ($x) => $x->whereBetween('next_followup_at', [now()->startOfDay(), now()->endOfDay()]))
            ->when($f['task'] === 'later', fn ($x) => $x->where('next_followup_at', '>', now()->endOfDay()))
            ->when($f['source'], fn ($x) => $x->where('source', $f['source']))
            ->when($f['ctype'], fn ($x) => $x->whereHas('contact', fn ($c) => $c->where('customer_type', $f['ctype'])))
            ->when($f['quiet'], fn ($x) => $x->whereNotIn('stage', Pipeline::CLOSED)->where(fn ($w) => $w->whereNull('last_inbound_at')->orWhere('last_inbound_at', '<', now()->subDays(3))))
            ->when($f['vmin'] !== null, fn ($x) => $x->where('value', '>=', $f['vmin']))
            ->when($f['vmax'] !== null, fn ($x) => $x->where('value', '<=', $f['vmax']))
            ->when($f['tags'], function ($x) use ($f) {
                $x->where(function ($w) use ($f) {
                    foreach ($f['tags'] as $t) {
                        $f['tagmode'] === 'all' ? $w->where('labels', 'like', '%'.json_encode($t, JSON_UNESCAPED_UNICODE).'%') : $w->orWhere('labels', 'like', '%'.json_encode($t, JSON_UNESCAPED_UNICODE).'%');
                    }
                });
            });
    }

    public function leads(Request $request)
    {
        $pipe = Pipeline::has($request->query('p')) ? ($request->query('p') ?: Pipeline::MAIN) : Pipeline::MAIN;
        $f = $this->leadFilters($request);
        $stages = Pipeline::stages($pipe);
        $list = $this->leadQuery($f, $pipe, $request)->latest('updated_at')->limit(1000)->get();
        if ($request->query('sort') === 'chance') { // most likely to buy at the top of every stage
            $list = $list->sortByDesc(fn ($l) => \App\Pilot\Sales\WinChance::for($l)[0])->values();
        }
        $leads = $list->groupBy('stage');
        // Leads left in a stage that was removed show up in the stage before it, until they are moved.
        foreach ($leads->keys() as $key) {
            if (! Pipeline::exists($key, $pipe)) {
                $to = Pipeline::fallbackFor($key, $stages);
                $leads[$to] = ($leads[$to] ?? collect())->merge($leads[$key]);
                unset($leads[$key]);
            }
        }
        // Tags in this pipeline, with how many leads carry each.
        $tags = [];
        foreach (Lead::where(fn ($w) => $pipe === Pipeline::MAIN ? $w->whereNull('pipeline')->orWhere('pipeline', '')->orWhere('pipeline', Pipeline::MAIN) : $w->where('pipeline', $pipe))->whereNotNull('labels')->pluck('labels') as $ls) {
            foreach ((array) $ls as $t) {
                $tags[$t] = ($tags[$t] ?? 0) + 1;
            }
        }
        arsort($tags);
        $active = count(array_filter([$f['q'], $f['owner'], $f['t'], $f['stages'], $f['status'], $f['created'], $f['updated'], $f['task'], $f['source'], $f['ctype'], $f['quiet'], $f['vmin'], $f['vmax'], $f['tags']], fn ($v) => $v !== null && $v !== '' && $v !== [] && $v !== false));

        return view('crm.leads', [
            'stages' => $stages, 'leads' => $leads, 'list' => $list, 'f' => $f, 'active' => $active, 'tags' => $tags,
            'pipe' => $pipe, 'pipelines' => Pipeline::all(), 'view' => $request->query('view') === 'list' ? 'list' : 'board',
            'q' => $f['q'], 'owner' => $f['owner'], 'temp' => $f['t'][0] ?? null,
            'people' => \App\Models\Agent::where('enabled', true)->orderByRaw("type = 'ai'")->orderBy('name')->get(['id', 'name', 'type']),
            'currency' => 'Rs',
            'rules' => \App\Models\StageRule::where(fn ($w) => $pipe === Pipeline::MAIN ? $w->whereNull('pipeline') : $w->where('pipeline', $pipe))->orderBy('stage')->orderBy('id')->get(),
            'files' => \App\Models\KbSource::where('type', 'file')->orderBy('title')->get(['id', 'title', 'file_name']),
        ]);
    }

    /** The leads on screen (same pipeline and filters) as a CSV file. */
    public function leadsExport(Request $request)
    {
        $pipe = Pipeline::has($request->query('p')) ? ($request->query('p') ?: Pipeline::MAIN) : Pipeline::MAIN;
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) $request->query('ids', '')))));
        // Only the selected leads (bulk "Export selected"), or everything the filters show.
        $rows = $ids ? Lead::with('contact', 'assignee')->whereIn('id', $ids)->latest('updated_at')->get()
            : $this->leadQuery($this->leadFilters($request), $pipe, $request)->latest('updated_at')->limit(20000)->get();
        $name = 'leads-'.\Illuminate\Support\Str::slug(Pipeline::name($pipe)).'-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($rows, $pipe) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Name', 'Phone', 'City', 'Pipeline', 'Stage', 'Priority', 'Wants', 'Value', 'Tags', 'Owner', 'Next follow-up', 'Last message from them', 'Created', 'Notes']);
            foreach ($rows as $l) {
                fputcsv($out, [$l->contact?->name, $l->contact?->phone ? '+'.$l->contact->phone : '', $l->contact?->city, Pipeline::name($pipe), Pipeline::label($l->stage, $pipe), ucfirst((string) $l->temperature),
                    $l->interest, $l->value, implode(', ', (array) $l->labels), $l->assignee?->name, $l->next_followup_at?->format('Y-m-d H:i'), $l->last_inbound_at?->format('Y-m-d H:i'), $l->created_at?->format('Y-m-d H:i'), $l->notes]);
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function leadStage(Request $request, Lead $lead)
    {
        $stage = $request->validate(['stage' => ['required', \Illuminate\Validation\Rule::in(Pipeline::keys($lead->pipeline))]])['stage'];
        $lead->update(['stage' => $stage] + ($stage === 'won' && $lead->stage !== 'won' ? ['won_at' => now()] : []) + (in_array($stage, Pipeline::CLOSED, true) ? ['next_followup_at' => null] : []));
        \App\Pilot\Log::add($request->user()->agent, 'lead', 'Moved '.($lead->contact?->name ?: 'a lead').' to '.Pipeline::label($stage, $lead->pipeline), $lead->id);

        return $request->wantsJson() ? response()->json(['ok' => true]) : back();
    }

    /** Save one pipeline (name + stages) from the "Edit pipeline" dialog, or create a new one. Leads in a removed stage move to the stage before it. */
    public function pipelineSave(Request $request)
    {
        abort_unless($request->user()->is_director || $request->user()->can_do('settings'), 403, 'Only the Director or people with Settings access can change pipelines.');
        $data = $request->validate(['pipe' => 'nullable|string|max:24', 'name' => 'nullable|string|max:40', 'stages' => 'required|array|min:6|max:24', 'stages.*.key' => 'nullable|string|max:20',
            'stages.*.label' => 'required|string|max:40', 'stages.*.color' => 'nullable|string|max:12', 'stages.*.meaning' => 'nullable|string|max:200']);
        $pipe = $data['pipe'] ?? Pipeline::MAIN;
        if ($pipe !== 'new' && ! Pipeline::has($pipe)) {
            return response()->json(['error' => 'That pipeline no longer exists. Reload the page.'], 422);
        }
        $before = $pipe === 'new' ? [] : Pipeline::stages($pipe);
        $list = [];
        foreach ($data['stages'] as $s) {
            $key = (string) ($s['key'] ?? '');
            if ($key === '' || ! (in_array($key, Pipeline::SYSTEM, true) || preg_match('/^c_[a-z0-9_]{1,16}$/', $key))) {
                $base = 'c_'.(substr(preg_replace('/[^a-z0-9]+/', '_', strtolower(\Illuminate\Support\Str::ascii($s['label']))), 0, 12) ?: 'stage');
                $key = $base;
                for ($n = 2; in_array($key, array_column($list, 'key'), true) || in_array($key, array_column($before, 'key'), true) && ! in_array($key, array_column($data['stages'], 'key'), true); $n++) {
                    $key = substr($base, 0, 15).$n;
                }
            }
            $list[] = ['key' => $key, 'label' => $s['label'], 'color' => $s['color'] ?? 'gray', 'meaning' => $s['meaning'] ?? ''];
        }
        $name = trim((string) ($data['name'] ?? '')) ?: ($pipe === 'new' ? 'New pipeline' : Pipeline::name($pipe));
        $pipe = Pipeline::savePipeline($pipe, $name, $list);
        $kept = Pipeline::keys($pipe);
        $moved = 0;
        $inPipe = fn ($q) => $pipe === Pipeline::MAIN ? $q->where(fn ($w) => $w->whereNull('pipeline')->orWhere('pipeline', '')->orWhere('pipeline', Pipeline::MAIN)) : $q->where('pipeline', $pipe);
        foreach (array_diff(array_column($before, 'key'), $kept) as $gone) {
            $moved += $inPipe(Lead::where('stage', $gone))->update(['stage' => Pipeline::fallbackFor($gone, $before)]);
        }

        return response()->json(['ok' => true, 'pipe' => $pipe, 'stages' => Pipeline::stages($pipe), 'moved' => $moved]);
    }

    /** Remove an extra pipeline. Its leads go back to the main pipeline, in the same stage when it exists there. */
    public function pipelineDelete(Request $request)
    {
        abort_unless($request->user()->is_director || $request->user()->can_do('settings'), 403, 'Only the Director or people with Settings access can change pipelines.');
        $pipe = (string) $request->input('pipe');
        abort_if($pipe === Pipeline::MAIN || ! Pipeline::has($pipe), 422, 'The main pipeline cannot be removed.');
        $main = Pipeline::keys();
        $n = 0;
        foreach (Lead::where('pipeline', $pipe)->get() as $l) {
            $l->update(['pipeline' => null, 'stage' => in_array($l->stage, $main, true) ? $l->stage : 'engaged']);
            $n++;
        }
        Pipeline::deletePipeline($pipe);

        return response()->json(['ok' => true, 'moved' => $n]);
    }

    /** Add a lead by hand (a phone call, a walk-in, a visiting card). */
    public function leadCreate(Request $request)
    {
        $data = $request->validate(['name' => 'nullable|max:120', 'phone' => 'required|max:30', 'city' => 'nullable|max:120', 'interest' => 'nullable|max:200',
            'value' => 'nullable|numeric|min:0|max:9999999999', 'stage' => 'nullable|string|max:20', 'notes' => 'nullable|max:5000',
            'pipe' => 'nullable|string|max:24', 'labels' => 'nullable|array|max:12', 'labels.*' => 'string|max:30', 'temperature' => 'nullable|in:hot,warm,cold',
            'source' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(Lead::SOURCES))], 'customer_type' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(\App\Models\Product::TYPES))]]);
        $pipe = Pipeline::has($data['pipe'] ?? null) ? ($data['pipe'] ?: Pipeline::MAIN) : Pipeline::MAIN;
        if (! empty($data['stage']) && ! Pipeline::exists($data['stage'], $pipe)) {
            return response()->json(['error' => 'Pick a stage from this pipeline.'], 422);
        }
        $phone = \App\Pilot\Actions\Actions::normalisePhone($data['phone']);
        if (strlen($phone) < 10) {
            return response()->json(['error' => 'That phone number looks incomplete.'], 422);
        }
        $key = \App\Pilot\WhatsApp\Inbound::phoneKey($phone);
        $contact = \App\Models\Contact::firstOrCreate(['phone_key' => $key], ['phone' => $phone, 'name' => $data['name'] ?? null, 'city' => $data['city'] ?? null]);
        $contact->update(array_filter(['name' => $contact->name ?: ($data['name'] ?? null), 'city' => $contact->city ?: ($data['city'] ?? null)]));
        if ($open = Lead::where('contact_id', $contact->id)->whereNotIn('stage', Pipeline::CLOSED)->latest('id')->first()) {
            return response()->json(['error' => ($contact->name ?: $phone).' already has an open lead ('.Pipeline::name($open->pipeline).' · '.Pipeline::label($open->stage, $open->pipeline).').', 'lead' => $open->id], 422);
        }
        if (! empty($data['customer_type'])) {
            $contact->update(['customer_type' => $data['customer_type']]);
        }
        $lead = Lead::create(['contact_id' => $contact->id, 'source' => $data['source'] ?? 'manual', 'stage' => $data['stage'] ?? 'new', 'mode' => 'ai', 'temperature' => $data['temperature'] ?? 'warm',
            'pipeline' => $pipe === Pipeline::MAIN ? null : $pipe, 'labels' => array_values(array_unique(array_filter(array_map('trim', $data['labels'] ?? [])))) ?: null, 'score' => 30, 'followup_step' => 0, 'memory' => [],
            'interest' => $data['interest'] ?? null, 'value' => $data['value'] ?? null, 'notes' => $data['notes'] ?? null, 'assigned_agent_id' => $request->user()->agent?->id]);
        \App\Pilot\Log::add($request->user()->agent, 'lead', 'Added lead '.($contact->name ?: $phone).' by hand', $lead->id);

        return response()->json(['ok' => true, 'lead' => $lead->id]);
    }

    /** Edit a lead from the board: details, value, owner, next follow-up, notes. */
    public function leadUpdate(Request $request, Lead $lead)
    {
        $data = $request->validate(['name' => 'nullable|max:120', 'city' => 'nullable|max:120', 'address' => 'nullable|max:300', 'interest' => 'nullable|max:200', 'value' => 'nullable|numeric|min:0|max:9999999999',
            'stage' => 'nullable|string|max:20', 'temperature' => 'nullable|in:hot,warm,cold', 'notes' => 'nullable|max:5000',
            'assigned_agent_id' => 'nullable|integer', 'next_followup_at' => 'nullable|date', 'lost_reason' => 'nullable|max:190',
            'pipe' => 'nullable|string|max:24', 'labels' => 'nullable|array|max:12', 'labels.*' => 'string|max:30',
            'source' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(Lead::SOURCES))], 'customer_type' => ['nullable', \Illuminate\Validation\Rule::in(array_merge([''], array_keys(\App\Models\Product::TYPES)))]]);
        $pipe = $lead->pipeline ?: Pipeline::MAIN;
        if (! empty($data['pipe']) && Pipeline::has($data['pipe'])) {
            $pipe = $data['pipe'];
        }
        if (! empty($data['stage']) && ! Pipeline::exists($data['stage'], $pipe)) {
            return response()->json(['error' => 'Pick a stage from the '.Pipeline::name($pipe).' pipeline.'], 422);
        }
        $changes = array_intersect_key($data, array_flip(['interest', 'value', 'stage', 'temperature', 'notes', 'lost_reason']));
        $changes['pipeline'] = $pipe === Pipeline::MAIN ? null : $pipe;
        if (empty($data['stage']) && ! Pipeline::exists($lead->stage, $pipe)) {
            $changes['stage'] = 'new';
        }
        if (! empty($data['source'])) {
            $changes['source'] = $data['source'];
        }
        if ($request->has('customer_type')) {
            $lead->contact?->update(['customer_type' => ($data['customer_type'] ?? '') ?: null]);
        }
        if ($request->has('labels')) {
            $changes['labels'] = array_values(array_unique(array_filter(array_map(fn ($t) => mb_substr(trim($t), 0, 30), $data['labels'] ?? [])))) ?: null;
        }
        if ($request->has('value') && $data['value'] === null) {
            $changes['value'] = null;
        }
        if ($request->has('next_followup_at')) {
            $changes['next_followup_at'] = $data['next_followup_at'] ? \Carbon\Carbon::parse($data['next_followup_at']) : null;
        }
        if ($request->has('assigned_agent_id')) {
            $to = $data['assigned_agent_id'] ? \App\Models\Agent::find($data['assigned_agent_id']) : null;
            $changes['assigned_agent_id'] = $to?->id;
            $changes['mode'] = $to && $to->isHuman() ? 'human' : 'ai';
        }
        if (($changes['stage'] ?? null) === 'won' && $lead->stage !== 'won') {
            $changes['won_at'] = now();
        }
        if (in_array($changes['stage'] ?? '', Pipeline::CLOSED, true)) {
            $changes['next_followup_at'] = null;
        }
        $lead->update($changes);
        if (array_key_exists('address', $data)) {
            $lead->contact?->update(['address' => $data['address']]);
        }
        $lead->contact?->update(array_filter(['name' => $data['name'] ?? null, 'city' => $data['city'] ?? null], fn ($v) => $v !== null && $v !== '')
            + (! empty($data['name']) && $data['name'] !== $lead->contact?->name ? ['name_source' => 'user'] : []));

        return response()->json(['ok' => true]);
    }

    public function orders(Request $request)
    {
        $status = $request->query('s', 'open');
        $orders = Order::with('contact', 'items', 'campaign')
            ->when($status === 'open', fn ($q) => $q->whereIn('status', ['awaiting_payment', 'confirmed', 'packed', 'shipped']))
            ->when(! in_array($status, ['open', 'all']), fn ($q) => $q->where('status', $status))
            ->latest('id')->limit(200)->get();

        return view('crm.orders', ['orders' => $orders, 'status' => $status, 'counts' => Order::selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')]);
    }

    public function orderAction(Request $request, Order $order)
    {
        switch ($request->input('action')) {
            case 'paid': Orders::markPaid($order); break;
            case 'packed': $order->update(['status' => 'packed']); break;
            case 'ship':
                $data = $request->validate(['courier' => 'required|max:60', 'tracking_no' => 'required|max:60']);
                Orders::ship($order, $data['courier'], $data['tracking_no']);
                break;
            case 'delivered': Orders::deliver($order); break;
            case 'cancel': Orders::cancel($order); break;
            case 'refund': Orders::cancel($order, true); break;
        }
        \App\Pilot\WhatsApp\Outbox::flush();

        return back()->with('ok', 'Order '.$order->number.' updated and the customer has been informed on WhatsApp.');
    }

    public function tickets()
    {
        return view('crm.tickets', ['tickets' => Ticket::with('contact')->orderByRaw("status = 'open' desc")->latest('id')->limit(200)->get()]);
    }

    public function ticketUpdate(Request $request, Ticket $ticket)
    {
        $ticket->update($request->validate(['status' => 'required|in:open,resolved', 'resolution' => 'nullable|max:2000']));

        return back()->with('ok', 'Ticket updated.');
    }

    public function catalog()
    {
        return view('crm.catalog', ['products' => Product::orderBy('name')->get()]);
    }

    public function productSave(Request $request)
    {
        $id = $request->input('id');
        $data = $request->validate([
            'name' => 'required|max:150', 'sku' => 'required|max:40|unique:products,sku'.($id ? ','.$id : ''), 'price' => 'required|numeric|min:0',
            'mrp' => 'nullable|numeric|min:0', 'stock' => 'required|integer', 'description' => 'nullable|max:3000', 'benefits' => 'nullable|max:3000',
            'unit' => 'nullable|max:12', 'hsn' => 'nullable|max:12', 'gst_rate' => 'nullable|numeric|min:0|max:28', 'reorder_days' => 'nullable|integer|min:0|max:365',
            'season_months' => ['nullable', 'max:40', 'regex:/^[0-9 ,]*$/'],
            'price_retailer' => 'nullable|numeric|min:0', 'price_dealer' => 'nullable|numeric|min:0', 'price_distributor' => 'nullable|numeric|min:0',
        ]);
        $prices = [];
        foreach (['retailer', 'dealer', 'distributor'] as $k) {
            if (($data['price_'.$k] ?? null) !== null && $data['price_'.$k] !== '') {
                $prices[$k] = (float) $data['price_'.$k];
            }
            unset($data['price_'.$k]);
        }
        $data['season_months'] = implode(',', array_filter(array_map(fn ($m) => (int) trim($m) >= 1 && (int) trim($m) <= 12 ? (int) trim($m) : null, explode(',', (string) ($data['season_months'] ?? ''))))) ?: null;
        $data['reorder_days'] = ($data['reorder_days'] ?? null) ?: null;
        Product::updateOrCreate(['id' => $id], $data + ['prices' => $prices ?: null, 'is_active' => $request->boolean('is_active')]);

        return back()->with('ok', 'Product saved. The AI team uses the new details from the next message.');
    }

    public function productDelete(Product $product)
    {
        $product->delete();

        return back()->with('ok', 'Product removed.');
    }
}
