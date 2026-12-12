<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\Channel;
use App\Models\Message;
use App\Models\Prospect;
use App\Models\ProspectList;
use App\Pilot\GoogleDrive;
use App\Pilot\Leads\Finder;
use App\Pilot\Leads\Outreach;
use App\Pilot\Leads\Sheet;
use App\Pilot\Log;
use App\Pilot\Settings;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** The Lead finder workspace: bring leads in (sheet or Google), clean them, save them, and start sales conversations. */
class LeadFinderController extends Controller
{
    public function index(Request $request)
    {
        $lists = ProspectList::withCount([
            'prospects',
            'prospects as contacted_count' => fn ($q) => $q->where('status', 'contacted'),
            'prospects as queued_count' => fn ($q) => $q->where('status', 'queued'),
        ])->latest('updated_at')->get();
        $current = $request->query('list') ? $lists->firstWhere('id', (int) $request->query('list')) : $lists->first();

        return view('leadfinder.index', [
            'lists' => $lists,
            'current' => $current,
            'channels' => Channel::where('is_active', true)->orderByRaw("status = 'connected' desc")->orderBy('id')->get(['id', 'name', 'driver', 'status', 'phone']),
            'agents' => Agent::where('type', 'ai')->where('enabled', true)->orderBy('name')->get(['id', 'name', 'title']),
            'drive' => ['configured' => GoogleDrive::configured(), 'connected' => GoogleDrive::connected(), 'folder' => (string) Settings::get('drive_folder', '')],
            'aiOn' => Settings::get('ai_replies', '1') === '1',
            'canSearch' => \App\Pilot\Ai\LlmClient::provider() !== 'local' && \App\Pilot\Ai\LlmClient::canSearch(),
            'hasAbout' => trim((string) Settings::get('business_about')) !== '',
            'fields' => Finder::FIELDS,
            'template' => Outreach::DEFAULT_TEMPLATE,
        ]);
    }

    /** JSON: one list with its leads (the table), plus progress numbers. */
    public function show(ProspectList $list)
    {
        $prospects = $list->prospects()->orderByRaw("CASE status WHEN 'queued' THEN 0 WHEN 'new' THEN 1 WHEN 'contacted' THEN 2 ELSE 3 END")->orderByDesc('fit')->orderBy('id')->get();
        $replied = $this->repliedIds($prospects);

        return response()->json([
            'list' => $this->listOut($list),
            'prospects' => $prospects->map(fn ($p) => $this->prospectOut($p, isset($replied[$p->id])))->values(),
            'stats' => $this->stats($list, $prospects, $replied),
        ]);
    }

    // ---------------------------------------------------------------- bring leads in

    /** Step 1 of a sheet import: read the file, return its columns and a guess of which column is what. */
    public function upload(Request $request)
    {
        $request->validate(['file' => 'required|file|max:20480']);
        $file = $request->file('file');
        try {
            $data = Sheet::read($file->getRealPath(), $file->getClientOriginalName());
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
        $sheets = array_filter($data['sheets'], fn ($rows) => count($rows) > 0);
        if (! $sheets) {
            return response()->json(['error' => 'That file has no rows.'], 422);
        }
        $token = Str::random(24);
        @mkdir(Tenant::files('leadfinder/tmp'), 0775, true);
        file_put_contents(Tenant::files("leadfinder/tmp/{$token}.json"), json_encode(['name' => $file->getClientOriginalName(), 'sheets' => $sheets], JSON_UNESCAPED_UNICODE));
        $this->sweepTmp();

        $out = [];
        foreach ($sheets as $name => $rows) {
            $header = Finder::hasHeader($rows[0]) ? $rows[0] : array_map(fn ($i) => 'Column '.($i + 1), array_keys($rows[0]));
            $body = Finder::hasHeader($rows[0]) ? array_slice($rows, 1) : $rows;
            $out[] = ['name' => (string) $name, 'header' => array_values(array_map('strval', $header)), 'has_header' => Finder::hasHeader($rows[0]),
                'rows' => count($body), 'sample' => array_slice($body, 0, 5), 'mapping' => (object) Finder::guessMapping($header, array_slice($body, 0, 30))];
        }

        return response()->json(['token' => $token, 'file' => $file->getClientOriginalName(), 'sheets' => $out]);
    }

    /** Step 2: import with the columns the person confirmed. Into a new list or an existing one. */
    public function import(Request $request)
    {
        $data = $request->validate(['token' => 'required|alpha_num|size:24', 'sheet' => 'required|string', 'mapping' => 'required|array',
            'list_id' => 'nullable|integer', 'name' => 'nullable|string|max:120', 'keep_without_phone' => 'nullable|boolean',
            'bank_dupes' => 'nullable|boolean', 'to_pipeline' => 'nullable|boolean', 'agent_id' => 'nullable|integer|exists:agents,id',
            'set_city' => 'nullable|string|max:120', 'set_category' => 'nullable|string|max:150', 'skip_rows' => 'nullable|integer|min:0|max:100000']);
        $path = Tenant::files("leadfinder/tmp/{$data['token']}.json");
        if (! is_file($path)) {
            return response()->json(['error' => 'The upload expired. Please choose the file again.'], 422);
        }
        $file = json_decode((string) file_get_contents($path), true);
        $rows = $file['sheets'][$data['sheet']] ?? null;
        if (! $rows) {
            return response()->json(['error' => 'That sheet is empty.'], 422);
        }
        $map = array_filter(array_map(fn ($v) => $v === null || $v === '' ? null : (int) $v, $data['mapping']), fn ($v) => $v !== null);
        if (! isset($map['phone']) && ! (! empty($data['keep_without_phone']) && (isset($map['name']) || isset($map['company'])))) {
            return response()->json(['error' => 'Choose which column has the phone numbers (or keep rows without a phone and choose the name or business column).'], 422);
        }
        $header = Finder::hasHeader($rows[0]) ? $rows[0] : [];
        if ($header) {
            array_shift($rows);
        }
        if (! empty($data['skip_rows'])) {
            $rows = array_slice($rows, (int) $data['skip_rows']);
        }
        $used = array_flip($map);
        $items = [];
        foreach ($rows as $r) {
            if (! array_filter($r, fn ($v) => trim((string) $v) !== '')) {
                continue;   // empty row
            }
            $it = [];
            foreach ($map as $field => $col) {
                if (isset(Finder::FIELDS[$field])) {
                    $it[$field] = $r[$col] ?? null;
                }
            }
            // Columns nobody mapped are kept, so nothing from the sheet is lost.
            $extra = [];
            foreach ($r as $i => $v) {
                if (! isset($used[$i]) && trim((string) $v) !== '') {
                    $extra[(string) ($header[$i] ?? 'Column '.($i + 1))] = $v;
                }
            }
            $it['extra'] = $extra ?: null;
            $it['keep_without_phone'] = (bool) ($data['keep_without_phone'] ?? false);
            // "Same for every row" values fill in what the sheet leaves empty.
            foreach (['city' => 'set_city', 'category' => 'set_category'] as $f => $opt) {
                if (! empty($data[$opt]) && trim((string) ($it[$f] ?? '')) === '') {
                    $it[$f] = $data[$opt];
                }
            }
            $items[] = $it;
        }

        $list = ! empty($data['list_id']) ? ProspectList::findOrFail($data['list_id'])
            : ProspectList::create(['name' => $data['name'] ?: pathinfo((string) $file['name'], PATHINFO_FILENAME), 'source' => 'sheet', 'query' => $file['name'], 'created_by' => $request->user()->id, 'outreach' => 'draft']);
        $res = Finder::add($list, $items, ['bank_dupes' => (bool) ($data['bank_dupes'] ?? false)]);
        $list->touch();
        @unlink($path);
        $res['pipeline'] = 0;
        if (! empty($data['to_pipeline']) && $res['ids']) {
            foreach (Prospect::whereIn('id', $res['ids'])->get() as $p) {
                $res['pipeline'] += \App\Pilot\Leads\Bank::toPipeline($p, ['agent_id' => $data['agent_id'] ?? null, 'label' => 'imported']) ? 1 : 0;
            }
        }
        unset($res['ids']);
        Log::add(null, 'leads', "Imported {$res['added']} leads from {$file['name']} into \"{$list->name}\"".($res['pipeline'] ? " ({$res['pipeline']} into the pipeline)" : ''));

        return response()->json(['ok' => true, 'list_id' => $list->id, 'list' => $list->name, 'bank' => route('leadbank', ['list' => $list->id])] + $res);
    }

    /** Finds businesses on Google with the AI's web search. */
    public function google(Request $request)
    {
        $data = $request->validate(['what' => 'required|string|max:200', 'where' => 'nullable|string|max:120', 'count' => 'nullable|integer|min:5|max:40',
            'hints' => 'nullable|string|max:400', 'list_id' => 'nullable|integer', 'name' => 'nullable|string|max:120']);
        @set_time_limit(240);
        try {
            $r = Finder::google($data['what'], (string) ($data['where'] ?? ''), (int) ($data['count'] ?? 20), (string) ($data['hints'] ?? ''));
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
        if (! $r['items']) {
            return response()->json(['error' => 'No businesses with a phone number were found. Try a wider area or different words (e.g. "pesticide dealers" instead of "agro input retailers").'], 422);
        }
        $q = trim($data['what'].($data['where'] ? ' in '.$data['where'] : ''));
        $list = ! empty($data['list_id']) ? ProspectList::findOrFail($data['list_id'])
            : ProspectList::create(['name' => $data['name'] ?: Str::ucfirst(Str::limit($q, 60, '')), 'source' => 'google', 'query' => $q, 'created_by' => $request->user()->id, 'outreach' => 'draft']);
        $res = Finder::add($list, $r['items']);
        $list->touch();
        Log::add(null, 'leads', "Found {$res['added']} leads on Google for \"{$q}\"");

        return response()->json(['ok' => true, 'list_id' => $list->id, 'sources' => array_slice($r['sources'], 0, 12), 'web' => $r['web']] + $res);
    }

    /** Adds one lead by hand. */
    public function addOne(Request $request, ProspectList $list)
    {
        $data = $request->validate(['name' => 'nullable|string|max:150', 'company' => 'nullable|string|max:150', 'phone' => 'required|string|max:40', 'city' => 'nullable|string|max:120', 'notes' => 'nullable|string|max:2000']);
        $res = Finder::add($list, [$data]);
        if (! $res['added']) {
            return response()->json(['error' => $res['duplicates'] ? 'That number is already in this list.' : 'That phone number looks incomplete.'], 422);
        }

        return response()->json(['ok' => true]);
    }

    // ---------------------------------------------------------------- clean up

    public function checkWhatsApp(Request $request, ProspectList $list)
    {
        $channel = Channel::where('driver', 'walite')->where('status', 'connected')->where('is_active', true)->find($request->input('channel_id')) ?? Channel::where('driver', 'walite')->where('status', 'connected')->where('is_active', true)->first();
        if (! $channel) {
            return response()->json(['error' => 'Connect a WhatsApp number first (WhatsApp page). Numbers are checked through it.'], 422);
        }
        @set_time_limit(240);
        $q = $this->selected($request, $list)->whereNotNull('phone')->where('wa', 'unknown')->limit(150)->get();
        try {
            $r = Finder::checkWhatsApp($q, $channel);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true] + $r + ['left' => $list->prospects()->whereNotNull('phone')->where('wa', 'unknown')->count()]);
    }

    public function score(Request $request, ProspectList $list)
    {
        @set_time_limit(240);
        $n = 0;
        try {
            foreach ($this->selected($request, $list)->whereIn('status', ['new', 'queued', 'existing'])->limit(200)->get()->chunk(40) as $chunk) {
                $n += Finder::score($chunk);
            }
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'scored' => $n]);
    }

    public function updateProspect(Request $request, Prospect $prospect)
    {
        $data = $request->validate(['name' => 'nullable|string|max:150', 'company' => 'nullable|string|max:150', 'phone' => 'nullable|string|max:40', 'city' => 'nullable|string|max:120',
            'email' => 'nullable|string|max:150', 'notes' => 'nullable|string|max:2000', 'message' => 'nullable|string|max:1000', 'status' => 'nullable|in:new,skipped']);
        if (array_key_exists('phone', $data)) {
            $phone = Finder::phone($data['phone']);
            if ($data['phone'] && ! $phone) {
                return response()->json(['error' => 'That phone number looks incomplete.'], 422);
            }
            $data['phone'] = $phone;
            $data['phone_key'] = $phone ? \App\Pilot\WhatsApp\Inbound::phoneKey($phone) : null;
            $data['wa'] = 'unknown';
        }
        if (in_array($prospect->status, ['contacted'], true)) {
            unset($data['status'], $data['message']);
        }
        $prospect->update($data);

        return response()->json(['ok' => true]);
    }

    public function bulk(Request $request, ProspectList $list)
    {
        $data = $request->validate(['action' => 'required|in:delete,skip,restore,move', 'ids' => 'required|array|min:1', 'ids.*' => 'integer', 'to' => 'nullable|integer']);
        $q = $list->prospects()->whereIn('id', $data['ids']);
        $n = match ($data['action']) {
            'delete' => $q->where('status', '!=', 'contacted')->delete(),
            'skip' => $q->whereIn('status', ['new', 'queued', 'failed', 'existing'])->update(['status' => 'skipped']),
            'restore' => $q->whereIn('status', ['skipped', 'failed', 'queued'])->update(['status' => 'new', 'error' => null]),
            'move' => $q->update(['prospect_list_id' => ProspectList::findOrFail($data['to'])->id]),
        };

        return response()->json(['ok' => true, 'count' => $n]);
    }

    // ---------------------------------------------------------------- save

    public function export(Request $request, ProspectList $list)
    {
        [$header, $rows] = $this->table($list, $this->selected($request, $list)->orderByDesc('fit')->orderBy('id')->get());
        $name = Str::slug($list->name) ?: 'leads';
        if ($request->query('format') === 'csv') {
            return response(Sheet::toCsv($header, $rows), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"{$name}.csv\""]);
        }

        return response(Sheet::toXlsx($header, $rows, Str::limit($list->name, 28, '')), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Content-Disposition' => "attachment; filename=\"{$name}.xlsx\"",
        ]);
    }

    public function drive(Request $request, ProspectList $list)
    {
        // Without Google Drive, the list goes to the folder chosen in the Data room (an Excel file).
        if (! GoogleDrive::connected() && trim((string) Settings::get('drive_folder', '')) !== '') {
            [$header, $rows] = $this->table($list, $list->prospects()->orderByDesc('fit')->orderBy('id')->get());
            try {
                $path = \App\Pilot\DataRoom::saveFile('Lead lists', $list->name.' – leads '.now()->format('Y-m-d').'.xlsx', Sheet::toXlsx($header, $rows, Str::limit($list->name, 28, '')));
            } catch (\Throwable $e) {
                return response()->json(['error' => $e->getMessage()], 422);
            }
            Log::add(null, 'leads', "Saved \"{$list->name}\" to {$path}");

            return response()->json(['ok' => true, 'path' => $path]);
        }
        if (! GoogleDrive::connected()) {
            return response()->json(['error' => GoogleDrive::configured() ? 'Connect Google Drive first in Settings → Google Drive.' : 'Google Drive is not set up yet. Choose a folder on this computer in the Data room (it can be your Google Drive folder), or add the Google client ID and secret in Settings → Google Drive.', 'settings' => route('settings').'#google'], 422);
        }
        [$header, $rows] = $this->table($list, $list->prospects()->orderByDesc('fit')->orderBy('id')->get());
        try {
            $url = GoogleDrive::uploadSheet($list->name.' – leads '.now()->format('d M Y'), Sheet::toCsv($header, $rows));
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Google Drive did not accept the sheet: '.Str::limit($e->getMessage(), 160)], 422);
        }
        $list->update(['drive_url' => $url]);
        Log::add(null, 'leads', "Saved \"{$list->name}\" to Google Drive");

        return response()->json(['ok' => true, 'url' => $url]);
    }

    // ---------------------------------------------------------------- start conversations

    /** Three sample first messages, so the person sees exactly what will go out. */
    public function preview(Request $request, ProspectList $list)
    {
        $this->applySettings($request, $list, false);
        $sample = $this->selected($request, $list)->whereIn('status', ['new', 'queued'])->whereNotNull('phone')->orderByDesc('fit')->limit(3)->get();
        if ($sample->isEmpty()) {
            return response()->json(['error' => 'No leads with a phone number to message here.'], 422);
        }
        @set_time_limit(120);

        return response()->json(['samples' => $sample->map(fn ($p) => ['id' => $p->id, 'to' => $p->label(), 'phone' => $p->phone, 'text' => Outreach::compose($list, $p)])->values()]);
    }

    public function start(Request $request, ProspectList $list)
    {
        $this->applySettings($request, $list, true);
        if (! $list->channel_id || ! $list->agent_id) {
            return response()->json(['error' => 'Choose the WhatsApp number and the AI employee who will talk to these leads.'], 422);
        }
        $q = $this->selected($request, $list)->whereNotNull('phone')->whereIn('status', ['new', 'queued', 'failed']);
        if ($list->skip_existing) {
            $q->whereNull('contact_id');
        }
        // Saved previews are kept as the message for that lead.
        foreach ((array) $request->input('messages', []) as $id => $text) {
            $list->prospects()->where('id', (int) $id)->whereIn('status', ['new', 'queued'])->update(['message' => mb_substr(trim((string) $text), 0, 1000) ?: null]);
        }
        $n = $q->update(['status' => 'queued', 'error' => null]);
        if (! $n && ! $list->prospects()->where('status', 'queued')->exists()) {
            return response()->json(['error' => 'Nothing to send: every selected lead is already contacted, skipped, without a phone number, or already in your chats.'], 422);
        }
        $list->update(['outreach' => 'sending']);
        Log::add($list->agent, 'outreach', "Started conversations with \"{$list->name}\": {$n} leads, up to {$list->per_day} a day");
        $sentNow = Settings::get('ai_replies', '1') === '1' && Settings::withinWorkHours() ? Outreach::step($list) : 0;
        if ($sentNow) {
            \App\Pilot\WhatsApp\Outbox::flush();
        }

        return response()->json(['ok' => true, 'queued' => $n, 'sent_now' => $sentNow, 'ai_off' => Settings::get('ai_replies', '1') !== '1', 'outside_hours' => ! Settings::withinWorkHours(),
            'hours' => Settings::get('work_start').'–'.Settings::get('work_end'), 'gap_minutes' => (int) round(Outreach::gapSeconds($list) / 60)]);
    }

    public function pause(ProspectList $list)
    {
        $list->update(['outreach' => 'paused']);

        return response()->json(['ok' => true]);
    }

    public function resume(ProspectList $list)
    {
        $list->update(['outreach' => $list->prospects()->where('status', 'queued')->exists() ? 'sending' : 'done']);

        return response()->json(['ok' => true, 'outreach' => $list->outreach]);
    }

    /** Stops for good: queued leads go back to "new". */
    public function stop(ProspectList $list)
    {
        $list->prospects()->where('status', 'queued')->update(['status' => 'new']);
        $list->update(['outreach' => 'draft']);

        return response()->json(['ok' => true]);
    }

    public function rename(Request $request, ProspectList $list)
    {
        $list->update($request->validate(['name' => 'required|string|max:120']));

        return response()->json(['ok' => true]);
    }

    public function destroy(ProspectList $list)
    {
        $list->prospects()->delete();
        $list->delete();

        return response()->json(['ok' => true]);
    }

    // ---------------------------------------------------------------- helpers

    private function applySettings(Request $request, ProspectList $list, bool $save): void
    {
        $data = $request->validate([
            'channel_id' => 'nullable|integer|exists:channels,id', 'agent_id' => 'nullable|integer|exists:agents,id', 'message_mode' => 'nullable|in:ai,template',
            'template' => 'nullable|string|max:1000', 'goal' => 'nullable|string|max:400', 'per_day' => 'nullable|integer|min:1|max:100', 'skip_existing' => 'nullable|boolean',
        ]);
        $list->fill(array_filter($data, fn ($v) => $v !== null));
        if ($save) {
            $list->save();
        }
    }

    private function selected(Request $request, ProspectList $list)
    {
        $ids = array_filter(array_map('intval', (array) $request->input('ids', $request->query('ids') ? explode(',', (string) $request->query('ids')) : [])));

        return $list->prospects()->when($ids, fn ($q) => $q->whereIn('id', $ids));
    }

    /** Leads who wrote back after our first message. */
    private function repliedIds($prospects): array
    {
        $out = [];
        foreach ($prospects->where('status', 'contacted')->filter(fn ($p) => $p->contact_id && $p->sent_at) as $p) {
            if (Message::where('direction', 'in')->where('created_at', '>', $p->sent_at)->whereHas('conversation', fn ($c) => $c->where('contact_id', $p->contact_id))->exists()) {
                $out[$p->id] = true;
            }
        }

        return $out;
    }

    private function stats(ProspectList $list, $prospects, array $replied): array
    {
        $by = $prospects->countBy('status');

        return [
            'total' => $prospects->count(), 'new' => $by['new'] ?? 0, 'queued' => $by['queued'] ?? 0, 'contacted' => $by['contacted'] ?? 0,
            'replied' => count($replied), 'existing' => $by['existing'] ?? 0, 'skipped' => ($by['skipped'] ?? 0) + ($by['failed'] ?? 0),
            'today' => $prospects->filter(fn ($p) => $p->sent_at && $p->sent_at->isToday())->count(),
            'no_phone' => $prospects->whereNull('phone')->count(), 'wa_yes' => $prospects->where('wa', 'yes')->count(), 'wa_no' => $prospects->where('wa', 'no')->count(),
        ];
    }

    private function listOut(ProspectList $l): array
    {
        return ['id' => $l->id, 'name' => $l->name, 'source' => $l->source, 'query' => $l->query, 'outreach' => $l->outreach, 'channel_id' => $l->channel_id, 'agent_id' => $l->agent_id,
            'message_mode' => $l->message_mode ?: 'ai', 'template' => $l->template, 'goal' => $l->goal, 'per_day' => $l->per_day ?: 30, 'skip_existing' => (bool) $l->skip_existing,
            'drive_url' => $l->drive_url, 'created' => $l->created_at?->format('d M Y')];
    }

    private function prospectOut(Prospect $p, bool $replied): array
    {
        return ['id' => $p->id, 'name' => $p->name, 'company' => $p->company, 'phone' => $p->phone, 'email' => $p->email, 'city' => $p->city, 'address' => $p->address,
            'website' => $p->website, 'category' => $p->category, 'notes' => $p->notes, 'source_url' => $p->source_url, 'fit' => $p->fit, 'fit_reason' => $p->fit_reason,
            'wa' => $p->wa, 'status' => $p->status, 'replied' => $replied, 'error' => $p->error, 'message' => $p->message, 'sent' => $p->sent_at?->format('d M, H:i'),
            'chat' => $p->contact_id && ($cid = \App\Models\Conversation::where('contact_id', $p->contact_id)->latest('last_message_at')->value('id')) ? route('inbox').'?c='.$cid : null, 'contact_id' => $p->contact_id, 'extra' => $p->extra];
    }

    private function table(ProspectList $list, $prospects): array
    {
        $extraKeys = $prospects->pluck('extra')->filter()->flatMap(fn ($e) => array_keys($e))->unique()->take(15)->values()->all();
        $header = array_merge(['Name', 'Business', 'Phone', 'City', 'Address', 'Email', 'Website', 'Type', 'Fit (0-100)', 'Why a fit', 'On WhatsApp', 'Status', 'First message', 'Sent', 'Found at', 'Notes'], $extraKeys);
        $label = ['new' => 'New', 'queued' => 'Waiting to send', 'contacted' => 'Contacted', 'existing' => 'Already in Pilot', 'skipped' => 'Skipped', 'failed' => 'Failed'];
        $rows = $prospects->map(fn ($p) => array_merge([
            $p->name, $p->company, $p->phone ? '+'.$p->phone : '', $p->city, $p->address, $p->email, $p->website, $p->category, $p->fit, $p->fit_reason,
            ['yes' => 'Yes', 'no' => 'No'][$p->wa] ?? '', $label[$p->status] ?? $p->status, $p->message, $p->sent_at?->format('Y-m-d H:i'), $p->source_url, $p->notes,
        ], array_map(fn ($k) => $p->extra[$k] ?? '', $extraKeys)))->all();

        return [$header, $rows];
    }

    private function sweepTmp(): void
    {
        foreach (glob(Tenant::files('leadfinder/tmp').'/*.json') ?: [] as $f) {
            if (filemtime($f) < time() - 86400) {
                @unlink($f);
            }
        }
    }
}
