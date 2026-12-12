<?php

namespace App\Http\Controllers;

use App\Models\Campaign;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Pilot\Settings;
use App\Pilot\WhatsApp\GatewayClient;
use App\Pilot\WhatsApp\GatewayManager;
use App\Pilot\WhatsApp\Inbound;
use App\Pilot\WhatsApp\Ingestor;
use Illuminate\Http\Request;

class ChannelController extends Controller
{
    public function index(GatewayClient $gateway)
    {
        return view('channels.index', [
            'channels' => Channel::orderBy('id')->get(),
            'gatewayUp' => $gateway->health(),
            'gw' => tap(GatewayManager::status(), function (&$g) {
                // Opening this page is enough to bring the gateway up when everything it needs is there.
                if (in_array($g['step'], ['stopped', 'not_installed'])) {
                    $g['step'] = GatewayManager::ensure();
                    $g['running'] = $g['step'] === 'running';
                }
            }),
            'hasKeys' => Settings::get('gateway_key') && Settings::get('webhook_secret'),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => 'required|max:80']);
        $channel = Channel::create(['name' => $data['name'], 'driver' => 'walite', 'status' => 'idle']);
        // "pilot-" keeps Pilot's sessions separate from SetuCRM's "acc-" sessions if both share one gateway.
        $channel->update(['session_key' => \App\Support\Tenant::sessionPrefix().$channel->id]);

        return back()->with('ok', 'Number added. Press "Show QR" and scan it from WhatsApp > Linked devices.');
    }

    /** Puts the built-in test phone back (it can be removed once real numbers are linked). */
    public function testPhone()
    {
        Channel::updateOrCreate(['driver' => 'simulator'], ['name' => 'Test phone (simulator)', 'status' => 'connected', 'is_active' => true, 'connected_at' => now()]);

        return back()->with('ok', 'Test phone added.');
    }

    /** Install and start the gateway from the WhatsApp page, and report where it stands. */
    public function gateway(Request $request)
    {
        $step = $request->isMethod('post') ? GatewayManager::ensure() : GatewayManager::status()['step'];

        return response()->json(['step' => $step, 'text' => GatewayManager::explain($step), 'log' => GatewayManager::logTail()]);
    }

    public function start(Channel $channel, GatewayClient $gateway)
    {
        @set_time_limit(90);
        if (! $gateway->health()) {
            $step = GatewayManager::ensure();
            if ($step !== 'running') {
                return response()->json(['error' => GatewayManager::explain($step), 'fatal' => true], 502);
            }
        }
        try {
            $info = $gateway->start($channel->session_key);
            $channel->update(['status' => $info['status'] ?? 'connecting']);

            return response()->json($info);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'The gateway is running but refused the request: '.mb_substr($e->getMessage(), 0, 160), 'fatal' => true], 502);
        }
    }

    public function status(Channel $channel, GatewayClient $gateway)
    {
        try {
            $info = $gateway->status($channel->session_key);
            $status = $info['status'] ?? 'idle';
            $channel->update([
                'status' => $status,
                'status_note' => $status === 'connected' ? null : (\App\Pilot\WhatsApp\Ingestor::note((array) ($info['last_disconnect'] ?? [])) ?? $channel->status_note),
                'phone' => $info['phone'] ?? $channel->phone,
                'wa_name' => $info['name'] ?? $channel->wa_name,
                'connected_at' => $status === 'connected' ? ($channel->connected_at ?? now()) : $channel->connected_at,
            ]);

            return response()->json($info);
        } catch (\Throwable $e) {
            return response()->json(['error' => GatewayManager::explain(GatewayManager::status()['step']), 'fatal' => true], 502);
        }
    }

    public function logoutNumber(Channel $channel, GatewayClient $gateway)
    {
        try {
            $gateway->logout($channel->session_key);
        } catch (\Throwable $e) {
            // The gateway may be down; still mark the number as logged out here.
        }
        $channel->update(['status' => 'logged_out']);

        return back()->with('ok', 'Number logged out.');
    }

    /** Asks the phone for the names saved in its contacts again; they arrive by webhook and replace WhatsApp names in Chats. */
    public function syncNames(Channel $channel, GatewayClient $gateway)
    {
        try {
            $r = $gateway->refreshContacts($channel->session_key);
        } catch (\Throwable $e) {
            return back()->with('error', 'The phone could not be reached. Check that the number is connected and the phone is online.');
        }

        return back()->with('ok', 'Reading the names saved on your phone ('.(int) ($r['contacts'] ?? 0).' known so far). Chats show them within a minute.');
    }

    public function toggle(Channel $channel)
    {
        $channel->update(['ai_enabled' => ! $channel->ai_enabled]);

        return back()->with('ok', $channel->ai_enabled ? 'AI replies are on for this number.' : 'AI replies are off for this number. Messages still arrive in the inbox.');
    }

    public function destroy(Channel $channel)
    {
        if ($channel->driver === 'simulator') {
            $channel->update(['is_active' => false]);

            return back()->with('ok', 'Test phone removed. Its sample chats are kept. You can add it back from this page.');
        }
        // Unlink it in the gateway too, or it keeps reconnecting a number Pilot no longer shows.
        if ($channel->session_key) {
            try {
                app(GatewayClient::class)->logout($channel->session_key);
            } catch (\Throwable $e) {
                // The gateway may be down; the number is still removed here.
            }
        }
        $channel->update(['is_active' => false, 'session_key' => null, 'status' => 'logged_out', 'status_note' => null, 'name' => $channel->name.' (removed)']);

        return back()->with('ok', 'Number removed. Its chat history is kept.');
    }

    /** Signed events from wa-gateway: X-WaLite-Signature = hex HMAC-SHA256(raw body, webhook secret). */
    public function webhook(Request $request, Ingestor $ingestor)
    {
        $secret = (string) Settings::get('webhook_secret', '');
        abort_if($secret === '', 503, 'Webhook secret is not set in Pilot settings.');

        $raw = $request->getContent();
        $signature = (string) $request->header('X-WaLite-Signature');
        abort_if($signature === '' || ! hash_equals(hash_hmac('sha256', $raw, $secret), $signature), 401, 'Bad signature');

        $payload = json_decode($raw, true);
        abort_if(! is_array($payload) || empty($payload['event']) || empty($payload['session']), 422, 'Bad payload');

        $channel = Channel::where('session_key', $payload['session'])->where('is_active', true)->first();
        if (! $channel) {
            return response()->json(['ok' => true, 'ignored' => 'unknown session']);
        }

        try {
            $ingestor->handle($channel, (string) $payload['event'], (array) ($payload['data'] ?? []));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('[Pilot] webhook failed: '.$e->getMessage());

            return response()->json(['ok' => false], 500);
        }

        return response()->json(['ok' => true]);
    }

    // ---- Test phone: play the customer without a real WhatsApp number ----

    public function simulator(Request $request)
    {
        if (! Channel::where('driver', 'simulator')->where('is_active', true)->exists()) {
            return redirect()->route('channels')->with('err', 'The test phone is removed. Add it back here if you need it.');
        }
        $phone = preg_replace('/\D+/', '', (string) $request->query('phone', ''));

        return view('channels.simulator', [
            'phone' => $phone,
            'contact' => $phone ? Contact::where('phone_key', Inbound::phoneKey($phone))->first() : null,
            'people' => Contact::whereHas('conversations', fn ($q) => $q->whereHas('channel', fn ($c) => $c->where('driver', 'simulator')))->latest('id')->limit(12)->get(),
            'campaigns' => Campaign::orderBy('name')->get(),
        ]);
    }

    public function simThread(Request $request)
    {
        $conversation = $this->simConversation((string) $request->query('phone'));

        return view('channels._simthread', ['messages' => $conversation ? $conversation->messages()->whereIn('direction', ['in', 'out'])->where(fn ($q) => $q->where('direction', 'in')->orWhereIn('status', ['sent', 'delivered', 'read']))->orderBy('id')->get() : collect()]);
    }

    public function simSend(Request $request)
    {
        $data = $request->validate(['phone' => 'required|min:10|max:15', 'name' => 'nullable|max:80', 'text' => 'required|max:2000']);
        $channel = Channel::where('driver', 'simulator')->where('is_active', true)->firstOrFail();
        Inbound::receive($channel, $data['phone'], $data['name'] ?: null, $data['text'], ['wa_id' => 'sim-in-'.uniqid()]);

        return response()->json(['ok' => true]);
    }

    private function simConversation(string $phone): ?Conversation
    {
        $channel = Channel::where('driver', 'simulator')->first();
        $contact = Contact::where('phone_key', Inbound::phoneKey($phone))->first();

        return ($channel && $contact) ? Conversation::where('channel_id', $channel->id)->where('contact_id', $contact->id)->first() : null;
    }
}
