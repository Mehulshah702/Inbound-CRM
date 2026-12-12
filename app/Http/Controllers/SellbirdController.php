<?php

namespace App\Http\Controllers;

use App\Models\Prospect;
use App\Models\ProspectList;
use App\Pilot\Leads\Finder;
use App\Pilot\Log;
use App\Pilot\Sellbird\Sellbird;
use App\Pilot\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Sellbird inside Pilot: status, emails waiting for your OK, replies, people found, and moving leads both ways. */
class SellbirdController extends Controller
{
    /**
     * What the Pilot page may ask Sellbird for: method => path patterns. Everything else is refused,
     * so this page can never reach Sellbird's settings, keys or agent switches.
     */
    private const ALLOW = [
        'GET' => [
            '#^setup-status$#', '#^today$#', '#^stats$#', '#^outbox$#', '#^prospects$#', '#^leads$#', '#^conversations$#',
            '#^companies$#', '#^sellbird/status$#', '#^sellbird/logs$#', '#^campaigns$#', '#^sending-mode$#', '#^discover/providers$#',
        ],
        'POST' => [
            '#^outbox/[A-Za-z0-9_-]{1,80}/(approve|reject|edit)$#', '#^outbox/approve-all$#', '#^sellbird/(start|stop)$#',
            '#^sending/(pause|resume)$#', '#^leads$#', '#^leads/[A-Za-z0-9_-]{1,80}/dismiss$#', '#^conversations/[A-Za-z0-9_-]{1,80}/status$#',
        ],
    ];

    public function index()
    {
        $running = Sellbird::running();

        return view('sellbird.index', [
            'installed' => Sellbird::installed(),
            'running' => $running,
            'home' => Sellbird::home(),
            'port' => Sellbird::port(),
            'lists' => ProspectList::latest('updated_at')->limit(80)->withCount('prospects')->get(['id', 'name']),
        ]);
    }

    /** Pilot's status line for the page: is Sellbird installed, running, and has it made its key. */
    public function status()
    {
        $running = Sellbird::running();
        $engine = $running ? Sellbird::call('GET', 'api/sellbird/status', null, 5) : null;

        return response()->json([
            'installed' => Sellbird::installed(), 'running' => $running, 'key' => (bool) Sellbird::token(), 'home' => Sellbird::home(),
            'engine' => $engine['data'] ?? null,
        ]);
    }

    /** Passes one allowed request through to Sellbird. */
    public function api(Request $request, string $path)
    {
        $method = $request->method() === 'GET' ? 'GET' : 'POST';
        $ok = collect(self::ALLOW[$method])->contains(fn ($re) => preg_match($re, $path));
        if (! $ok) {
            return response()->json(['error' => 'Pilot does not pass that request to Sellbird. Open Sellbird for it.'], 403);
        }
        $res = Sellbird::call($method, 'api/'.$path, $method === 'POST' ? $request->json()->all() : null, str_starts_with($path, 'outbox') ? 30 : 15);
        if (! $res['ok']) {
            return response()->json(['error' => $res['error']] + (is_array($res['data']) ? $res['data'] : []), $res['status'] >= 400 ? $res['status'] : 502);
        }
        if ($method === 'POST' && preg_match('#^(outbox|sending|sellbird)/#', $path)) {
            Log::add($request->user()->agent ?? null, 'leads', 'Sellbird: '.str_replace(['/', '-'], [' ', ' '], preg_replace('#/[A-Za-z0-9_-]{20,}/#', ' ', $path)));
        }

        return response()->json($res['data']);
    }

    /** Starts Sellbird's dashboard in the background. */
    public function start()
    {
        $r = Sellbird::start();

        return response()->json($r, $r['ok'] ? 200 : 500);
    }

    /** Opens Sellbird's own app, signed in. Starts it first when needed. */
    public function open(Request $request)
    {
        if (! Sellbird::running()) {
            $r = Sellbird::start();
            if (! $r['ok']) {
                return redirect()->route('sellbird')->with('error', $r['message']);
            }
        }
        $back = preg_replace('#^https?://localhost#', 'http://127.0.0.1', route('sellbird'));
        $link = Sellbird::dashboardLink(preg_replace('/[^a-z0-9_\/-]/i', '', (string) $request->query('page', '')), $back);

        return $link ? redirect()->away($link) : redirect()->route('sellbird')->with('error', 'Sellbird has not made its key yet.');
    }

    /** Sellbird's people (and their companies) into a Lead Bank list, so Pilot can call or WhatsApp them. */
    public function import(Request $request)
    {
        $d = $request->validate(['ids' => 'nullable|array|max:500', 'ids.*' => 'string|max:80', 'only_new' => 'nullable|boolean', 'list_name' => 'nullable|string|max:120']);
        $people = Sellbird::call('GET', 'api/prospects');
        if (! $people['ok'] || ! is_array($people['data'])) {
            return response()->json(['error' => $people['error'] ?? 'Could not read Sellbird.'], 502);
        }
        $companies = Sellbird::call('GET', 'api/companies');
        $byCompany = collect(is_array($companies['data'] ?? null) ? $companies['data'] : [])->keyBy('id');
        $done = json_decode((string) Settings::get('sellbird_imported', '[]'), true) ?: [];
        $doneSet = array_flip($done);
        $want = ! empty($d['ids']) ? array_flip($d['ids']) : null;
        $onlyNew = $d['only_new'] ?? true;

        $items = [];
        $ids = [];
        foreach ($people['data'] as $p) {
            $id = (string) ($p['id'] ?? '');
            if ($id === '' || ($want && ! isset($want[$id])) || ($onlyNew && isset($doneSet[$id])) || ($p['status'] ?? '') === 'opted_out') {
                continue;
            }
            $c = $byCompany[$p['company_id'] ?? ''] ?? [];
            $name = trim(($p['first_name'] ?? '').' '.($p['last_name'] ?? ''));
            $notes = collect([
                ($p['title'] ?? '') ? 'Role: '.$p['title'] : null,
                ($p['email'] ?? '') ? 'Email check: '.(($p['email_status'] ?? '') ?: 'not checked') : null,
                'Sellbird stage: '.($p['status'] ?? 'new'),
                ($p['personalization_notes'] ?? '') ? Str::limit($p['personalization_notes'], 600) : null,
                ($c['description'] ?? '') ? Str::limit($c['description'], 400) : null,
            ])->filter()->implode("\n");
            $items[] = [
                'name' => $name ?: null, 'company' => ($p['company'] ?? '') ?: ($c['name'] ?? null), 'phone' => ($p['phone'] ?? '') ?: null,
                'email' => ($p['email'] ?? '') ?: null, 'website' => ($c['website'] ?? '') ?: (($c['domain'] ?? '') ? 'https://'.$c['domain'] : null),
                'city' => ($c['location'] ?? '') ?: null, 'category' => ($p['industry'] ?? '') ?: ($c['industry'] ?? null), 'notes' => $notes,
                'source_url' => ($p['source_url'] ?? '') ?: null, 'fit' => isset($c['fit']) ? (int) $c['fit'] : (isset($p['score']) ? (int) $p['score'] : null),
                'fit_reason' => isset($c['fit_reasons']) ? Str::limit(is_array($c['fit_reasons']) ? implode(', ', $c['fit_reasons']) : (string) $c['fit_reasons'], 290) : null,
                'extra' => ['sellbird_id' => $id, 'sellbird_company_id' => $p['company_id'] ?? null, 'email_status' => $p['email_status'] ?? null],
                'keep_without_phone' => true,
            ];
            $ids[] = $id;
        }
        if (! $items) {
            return response()->json(['ok' => true, 'added' => 0, 'message' => $onlyNew ? 'Everyone Sellbird found is already in the Lead Bank.' : 'Sellbird has found nobody yet.']);
        }
        $list = ProspectList::create(['name' => Str::limit(trim((string) ($d['list_name'] ?? '')) ?: 'Sellbird, '.now()->format('d M H:i'), 140, ''), 'source' => 'sellbird',
            'query' => 'Imported from Sellbird', 'created_by' => $request->user()->id, 'outreach' => 'draft']);
        $res = Finder::add($list, $items, ['bank_dupes' => true]);
        Settings::set('sellbird_imported', json_encode(array_values(array_unique(array_merge($done, $ids)))));
        Log::add($request->user()->agent ?? null, 'leads', "Brought {$res['added']} people from Sellbird into the Lead Bank");

        return response()->json(['ok' => true, 'added' => $res['added'], 'in_bank' => $res['in_bank'], 'duplicates' => $res['duplicates'],
            'url' => route('leadbank', ['list' => $list->id]), 'list' => $list->name]);
    }

    /** A Lead Bank list into Sellbird as leads (people with an email or a phone). Sellbird drafts answers that wait for approval. */
    public function push(Request $request)
    {
        $d = $request->validate(['list_id' => 'required|integer|exists:prospect_lists,id', 'only_email' => 'nullable|boolean']);
        $q = Prospect::where('prospect_list_id', $d['list_id'])->where('status', '!=', 'skipped');
        if ($d['only_email'] ?? true) {
            $q->whereNotNull('email')->where('email', '!=', '');
        }
        $sent = $failed = 0;
        $why = null;
        foreach ($q->limit(300)->get() as $p) {
            if (! $p->email && ! $p->phone) {
                continue;
            }
            $r = Sellbird::call('POST', 'api/leads', [
                'email' => (string) $p->email, 'phone' => $p->phone ? '+'.ltrim($p->phone, '+') : '', 'name' => (string) $p->name, 'company' => (string) $p->company,
                'message' => Str::limit((string) $p->notes, 1500), 'form_name' => 'Pilot Lead Bank', 'source' => 'referral',
                'fields' => array_filter(['city' => $p->city, 'website' => $p->website, 'category' => $p->category, 'pilot_id' => (string) $p->id]),
            ]);
            if ($r['ok']) {
                $sent++;
            } else {
                $failed++;
                $why ??= $r['error'];
                if ($r['status'] === 0) {
                    break;
                }
            }
        }
        Log::add($request->user()->agent ?? null, 'leads', "Sent {$sent} Lead Bank leads to Sellbird");

        return response()->json(['ok' => $sent > 0 || ! $failed, 'sent' => $sent, 'failed' => $failed, 'error' => $why]);
    }
}
