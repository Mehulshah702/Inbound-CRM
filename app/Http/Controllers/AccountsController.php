<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\Lead;
use App\Models\Order;
use App\Models\Product;
use App\Pilot\Accounts\Books;
use App\Pilot\Actions\Actions;
use App\Pilot\Log;
use App\Pilot\Settings;
use App\Pilot\WhatsApp\Inbound;
use App\Pilot\WhatsApp\Outbox;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Accounts: the Ledger Books app (PI, invoices, purchases, receipts, ledger, GST) running inside Pilot.
 * The app is the owner's own single-page program; Pilot serves it, keeps its data on this computer's server
 * (one copy per company, shared by every browser and the Mac app) and connects it to leads, orders and WhatsApp.
 */
class AccountsController extends Controller
{
    /** Accounts inside Pilot: the Pilot menu and top bar, with the accounting app filling the rest. */
    public function page(Request $request)
    {
        return view('accounts.page', ['src' => route('accounts.app', array_merge($request->query(), ['embed' => 1]))]);
    }

    public function show(Request $request)
    {
        $html = file_get_contents(resource_path('accounts/ledger-books.html'));
        // Load jsPDF from Pilot itself, so PDFs work without internet.
        $html = str_replace('https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js', asset('assets/vendor/jspdf/jspdf.umd.min.js'), $html);

        $raw = Books::raw();
        $db = $raw ? json_decode($raw) : null;
        if (! $db || empty($db->companies)) {
            $db = json_decode(json_encode($this->starter(), JSON_UNESCAPED_UNICODE));
        }
        $boot = [
            'db' => $db, 'version' => Books::version(), 'tenant' => Tenant::current(),
            'csrf' => csrf_token(),
            'urls' => ['save' => route('accounts.save'), 'data' => route('accounts.data'), 'send' => route('accounts.send'), 'home' => url('/'), 'self' => route('accounts.app', $request->boolean('embed') ? ['embed' => 1] : []), 'page' => route('accounts')],
            'me' => $request->user()->name,
            'prefill' => $this->prefill($request),
            'embedded' => $request->boolean('embed'),
            'look' => \App\Support\Ui::current(),
        ];
        $json = json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
        $before = '<script>window.PILOT='.$json.';try{localStorage.setItem("ledgerbooks_db_v2",JSON.stringify(window.PILOT.db));}catch(e){}</script>';
        $after = '<script src="'.asset('assets/accounts-bridge.js').'?v=3"></script>';
        // The bridge goes right before the app's script (so the app starts from the server copy) and right after it.
        $pos = strpos($html, '<script>');
        $html = substr($html, 0, $pos).$before.substr($html, $pos);
        $html = str_replace('</body>', $after.'</body>', $html);
        $html = str_replace('</head>', '<link rel="stylesheet" href="'.asset('assets/accounts-glass.css').'?v=1"></head>', $html);   // Pilot's glass look
        $html = str_replace('<title>Pilot360 — Accounting Suite</title>', '<title>Accounts · Pilot</title>', $html);

        return response($html)->header('Content-Type', 'text/html; charset=UTF-8')->header('Cache-Control', 'no-store');
    }

    public function data()
    {
        return response('{"db":'.(Books::raw() ?: 'null').',"version":'.Books::version().'}')->header('Content-Type', 'application/json');
    }

    public function save(Request $request)
    {
        // Read the body as objects, not PHP arrays, so empty {} stay {} when saved again.
        $in = json_decode($request->getContent());
        if (! is_object($in) || ! isset($in->db, $in->base, $in->tenant)) {
            return response()->json(['error' => 'Nothing to save.'], 422);
        }
        if ((string) $in->tenant !== Tenant::current()) {
            return response()->json(['error' => 'This window belongs to another company. Reload it.', 'tenant' => true], 409);
        }
        if (! is_object($in->db) || ! isset($in->db->companies) || ! is_array($in->db->companies) || (isset($in->db->data) && ! is_object($in->db->data))) {
            return response()->json(['error' => 'That does not look like Ledger Books data.'], 422);
        }
        $v = Books::save(json_encode($in->db, JSON_UNESCAPED_UNICODE), (int) $in->base, $request->user()->name);
        if ($v === null) {
            return response('{"error":"Changed in another window.","db":'.(Books::raw() ?: 'null').',"version":'.Books::version().'}', 409)->header('Content-Type', 'application/json');
        }

        return response()->json(['ok' => true, 'version' => $v]);
    }

    /** Send a PI, invoice or note as a PDF on WhatsApp to the party's number. */
    public function send(Request $request)
    {
        $data = $request->validate(['pdf' => 'required|file|max:15360', 'phone' => 'required|string|max:30', 'name' => 'nullable|string|max:120',
            'caption' => 'nullable|string|max:1000', 'number' => 'nullable|string|max:40', 'kind' => 'nullable|string|max:20',
            'total' => 'nullable|numeric', 'lead_id' => 'nullable|integer']);
        $phone = Actions::normalisePhone($data['phone']);
        if (strlen($phone) < 10) {
            return response()->json(['error' => 'The party has no full mobile number. Add it in the party details first.'], 422);
        }
        $contact = Contact::firstOrCreate(['phone_key' => Inbound::phoneKey($phone)], ['phone' => $phone, 'name' => $data['name'] ?? null]);
        if ($contact->opted_out) {
            return response()->json(['error' => ($contact->name ?: '+'.$phone).' asked not to receive messages.'], 422);
        }
        $lead = (! empty($data['lead_id']) ? Lead::find($data['lead_id']) : null)
            ?? Lead::where('contact_id', $contact->id)->whereNotIn('stage', ['won', 'lost'])->latest('id')->first()
            ?? Lead::create(['contact_id' => $contact->id, 'stage' => 'engaged', 'mode' => 'human', 'temperature' => 'warm', 'score' => 30, 'followup_step' => 0, 'memory' => [], 'source' => 'accounts',
                'notes' => 'Added when a document was sent from Accounts']);
        $channel = Actions::sendingChannel($contact);
        if (! $channel) {
            return response()->json(['error' => 'No WhatsApp number is linked yet. Link one on the WhatsApp page.'], 422);
        }
        $conv = Actions::conversationFor($lead->load('contact'), $channel);
        $file = $request->file('pdf');
        $name = Str::limit(preg_replace('/[^\pL\pN ._()\-]+/u', '_', ($data['number'] ?? 'document').'.pdf'), 120, '');
        $path = $file->storeAs('whatsapp/'.$conv->id.'/out', Str::random(8).'_'.$name, 'local');
        $caption = trim((string) ($data['caption'] ?? ''));
        $me = $request->user()->agent;
        $msg = Outbox::queueMedia($conv, $path, $name, 'application/pdf', $caption, 'human', $me);
        $conv->update(['last_message_at' => now(), 'last_preview' => mb_substr($msg->label().($caption !== '' ? ' · '.$caption : ''), 0, 250), 'archived_at' => null]);
        Outbox::flush();
        // A PI sent moves an early lead to "Price shared" when that stage exists; the deal value follows the document.
        $kind = $data['kind'] ?? '';
        $upd = ['last_outbound_at' => now()];
        if (! empty($data['total']) && in_array($kind, ['pi', 'invoice'], true)) {
            $upd['value'] = (float) $data['total'];
        }
        if ($kind === 'pi' && in_array($lead->stage, ['new', 'engaged', 'qualified'], true) && \App\Pilot\Pipeline::exists('c_quoted', $lead->pipeline)) {
            $upd['stage'] = 'c_quoted';
        }
        $lead->update($upd);
        Log::add($me, 'message', 'Sent '.($data['number'] ?? 'a document').' to '.($contact->name ?: '+'.$phone).' on WhatsApp', $lead->id);

        return response()->json(['ok' => true, 'chat' => route('inbox', ['c' => $conv->id])]);
    }

    /** A first company for a brand-new set of books, from Pilot's business details. */
    private function starter(): array
    {
        $id = 'co_'.Str::lower(Str::random(8));

        return ['companies' => [['id' => $id, 'name' => Settings::get('business_name') ?: 'My company', 'phone' => Settings::get('business_phone') ?: '', 'gstin' => '', 'state' => '', 'email' => '', 'address' => '',
            'fy' => (now()->month >= 4 ? now()->year : now()->year - 1).'–'.substr((string) ((now()->month >= 4 ? now()->year : now()->year - 1) + 1), 2), 'prefixes' => ['pi' => 'PI-', 'invoice' => 'INV-', 'purchase' => 'PUR-']]],
            'active' => $id, 'data' => new \stdClass];
    }

    /** ?make=pi|invoice&lead=ID|order=ID|contact=ID → the party and lines the PI or invoice starts with. */
    private function prefill(Request $request): ?array
    {
        $make = $request->query('make');
        if (! in_array($make, ['pi', 'invoice'], true)) {
            return null;
        }
        $order = $request->query('order') ? Order::with('items', 'contact', 'lead')->find($request->query('order')) : null;
        $lead = $order?->lead ?? ($request->query('lead') ? Lead::with('contact')->find($request->query('lead')) : null);
        $contact = $order?->contact ?? $lead?->contact ?? ($request->query('contact') ? Contact::find($request->query('contact')) : null);
        if (! $contact) {
            return null;
        }
        $type = $contact->customer_type;
        $items = [];
        if ($order) {
            foreach ($order->items as $it) {
                $p = $it->product_id ? Product::find($it->product_id) : null;
                $items[] = $this->line($it->name, (float) $it->qty, (float) $it->price, $p);
            }
        } elseif ($lead) {
            $open = Order::with('items')->where('lead_id', $lead->id)->whereNotIn('status', ['cancelled'])->latest('id')->first();
            if ($open) {
                foreach ($open->items as $it) {
                    $items[] = $this->line($it->name, (float) $it->qty, (float) $it->price, $it->product_id ? Product::find($it->product_id) : null);
                }
            } elseif ($lead->interest) {
                $p = Product::where('is_active', true)->where('name', 'like', '%'.Str::limit($lead->interest, 40, '').'%')->first()
                    ?? Product::where('is_active', true)->get()->first(fn ($p) => stripos($lead->interest, $p->name) !== false);
                if ($p) {
                    $items[] = $this->line($p->name, 1, $p->priceFor($type), $p);
                }
            }
        }
        $c = $contact;

        return ['kind' => $make, 'party' => ['name' => $c->name ?: ('+'.$c->phone), 'phone' => $c->phone ? '+'.$c->phone : '', 'address' => trim(implode(', ', array_filter([$c->address, $c->city, $c->pincode]))), 'city' => $c->city],
            'items' => $items, 'link' => ['lead_id' => $lead?->id, 'order_id' => $order?->id, 'contact_id' => $c->id], 'notes' => $order ? 'Order '.$order->number : ($items || ! $lead?->interest ? '' : 'Wants: '.Str::limit($lead->interest, 80))];
    }

    private function line(string $name, float $qty, float $rate, ?Product $p): array
    {
        return ['name' => $p?->name ?? $name, 'qty' => $qty ?: 1, 'rate' => round($rate, 2), 'taxRate' => $p?->gst_rate !== null ? (float) $p->gst_rate : null, 'hsn' => $p?->hsn, 'unit' => $p?->unit];
    }
}
