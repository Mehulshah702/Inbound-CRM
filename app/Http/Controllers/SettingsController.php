<?php

namespace App\Http\Controllers;

use App\Pilot\Ai\LlmClient;
use App\Pilot\Settings;
use Illuminate\Http\Request;

class SettingsController extends Controller
{
    public function show()
    {
        if (auth()->user()->allows('settings') && ! Settings::get('api_token')) {
            Settings::set('api_token', bin2hex(random_bytes(20)));
        }

        return view('settings.index', ['s' => Settings::all(), 'models' => LlmClient::DEFAULT_MODELS, 'webhook' => route('webhook'),
            'aiTest' => json_decode((string) Settings::get('ai_last_test', ''), true), 'aiModel' => \Illuminate\Support\Facades\Cache::get('pilot-ai-model-'.Settings::get('ai_provider')),
            'aiError' => LlmClient::lastError(), 'zones' => Settings::zones(), 'googleOn' => \App\Pilot\GoogleDrive::connected(), 'googleRedirect' => route('google.callback'), 'canSearch' => LlmClient::canSearch(), 'liveUrl' => route('api.office', ['token' => Settings::get('api_token')])]);
    }

    /** The "AI replies" switch in the top bar: on = the AI team answers chats and follows up by itself. */
    public function aiReplies(Request $request)
    {
        $me = $request->user();
        abort_unless($me->is_director || $me->can_do('settings'), 403, 'Only the Director or people with Settings access can switch AI replies.');
        $on = $request->has('on') ? $request->boolean('on') : Settings::get('ai_replies', '1') !== '1';
        Settings::set('ai_replies', $on ? '1' : '0');
        $cancelled = 0;
        if (! $on) {
            // Stop at once: AI messages still waiting in the send queue are not sent (your own messages and notes to you still go).
            $owner = array_map(fn ($p) => \App\Pilot\WhatsApp\Inbound::phoneKey(strlen($p) === 10 ? Settings::get('wa_country_code', '91').$p : $p), \App\Pilot\Presence::ownerPhones());
            $cancelled = \App\Models\Message::where('direction', 'out')->where('status', 'pending')->where('sender', 'ai')
                ->whereHas('conversation.contact', fn ($q) => $q->whereNotIn('phone_key', $owner ?: ['-']))
                ->update(['status' => 'failed', 'error' => 'Not sent: AI replies were switched off']);
        }
        \App\Pilot\Log::add($me->agent, 'settings', $on ? 'Switched AI replies on' : 'Switched AI replies off: the AI team stops replying by itself'.($cancelled ? " ({$cancelled} queued AI message(s) not sent)" : ''));

        return response()->json(['ok' => true, 'on' => $on, 'cancelled' => $cancelled]);
    }

    public function save(Request $request)
    {
        if (! $request->user()->allows('settings')) { // team members may change only their own login
            $own = $request->validate(['owner_email' => ['nullable', 'email', 'max:150', \Illuminate\Validation\Rule::unique('users', 'email')->ignore($request->user()->id)], 'new_password' => 'nullable|min:8|max:100']);
            $u = $request->user();
            $u->fill(array_filter(['email' => $own['owner_email'] ?? null]));
            if (! empty($own['new_password'])) {
                $u->password = \Illuminate\Support\Facades\Hash::make($own['new_password']);
            }
            $u->save();

            return back()->with('ok', 'Your login details are saved.');
        }
        $data = $request->validate([
            'business_name' => ($request->user()->allows('settings') ? 'required' : 'nullable').'|max:120', 'business_about' => 'nullable|max:2000', 'business_phone' => 'nullable|max:30', 'business_website' => 'nullable|max:150',
            'assistant_name' => 'required|max:60', 'languages' => 'nullable|max:200', 'approved_claims' => 'nullable|max:3000', 'banned_claims' => 'nullable|max:3000',
            'upi_id' => 'nullable|max:100', 'upi_name' => 'nullable|max:100', 'shipping_fee' => 'nullable|numeric|min:0', 'free_shipping_above' => 'nullable|numeric|min:0',
            'max_discount_percent' => 'required|integer|min:0|max:90', 'work_start' => 'required|date_format:H:i', 'work_end' => 'required|date_format:H:i',
            'reply_delay_seconds' => 'required|integer|min:0|max:120', 'typing_seconds' => 'required|integer|min:0|max:20',
            'daily_followup_cap' => 'required|integer|min:0|max:2000', 'broadcast_per_minute' => 'required|integer|min:1|max:30', 'broadcast_per_day' => 'required|integer|min:1|max:1000',
            'review_after_days' => 'required|integer|min:0|max:60', 'reorder_after_days' => 'required|integer|min:1|max:365', 'report_hour' => 'required|integer|min:0|max:23',
            'ai_provider' => 'required|in:local,anthropic,openai,gemini', 'ai_api_key' => 'nullable|max:300', 'ai_model' => 'nullable|max:100', 'autopilot_keep_after_owner' => 'nullable|in:0,1',
            'owner_email' => 'nullable|email|max:150', 'new_password' => 'nullable|min:8|max:100',
            'gateway_url' => 'nullable|max:200', 'gateway_key' => 'nullable|max:200', 'webhook_secret' => 'nullable|max:200',
            'drive_folder' => 'nullable|max:400', 'quick_replies' => 'nullable|max:5000', 'act_new_contacts' => 'nullable|in:owner,ask', 'act_send_cap' => 'nullable|integer|min:1|max:500', 'google_client_id' => 'nullable|max:300', 'google_client_secret' => 'nullable|max:300',
            'map_style' => 'nullable|in:osm,light,satellite,google', 'google_maps_key' => 'nullable|max:200',
            'owner_phones' => ['nullable', 'max:200', 'regex:/^[0-9+\s,()-]*$/'],
            'sales_rules' => 'nullable|max:3000', 'skills' => 'nullable|array', 'skills.*' => 'string|max:20',
        ]);
        $user = $request->user();
        $mayBusiness = $user->allows('settings');
        $user->fill(array_filter(['email' => $data['owner_email'] ?? null]));
        if (! empty($data['new_password'])) {
            $user->password = \Illuminate\Support\Facades\Hash::make($data['new_password']);
        }
        $user->save();
        unset($data['owner_email'], $data['new_password']);
        if (! $mayBusiness) {
            return back()->with('ok', 'Your login details are saved.');
        }
        Settings::set('office_columns', (string) max(2, min(5, (int) $request->input('office_columns', 3))));
        $data['cod_enabled'] = $request->boolean('cod_enabled') ? '1' : '0';
        if ($request->has('ai_provider')) {   // the AI form was sent
            $data['ai_web_fallback'] = $request->boolean('ai_web_fallback') ? '1' : '0';
        }
        if ($request->has('owner_phones_sent') && $user->is_director) {   // the security form was sent
            $data['owner_phones'] = trim((string) ($data['owner_phones'] ?? ''));
            $data['away_forward_urgent'] = $request->boolean('away_forward_urgent') ? '1' : '0';
        } else {
            unset($data['owner_phones']);
        }
        if ($request->has('skills_sent')) {   // the sales skills card was sent
            $all = array_keys(\App\Pilot\Ai\Skills::PLAYBOOKS);
            $data['skills_off'] = implode(',', array_values(array_diff($all, (array) ($data['skills'] ?? []), ['mirror'])));
            $data['sales_rules'] = trim((string) ($data['sales_rules'] ?? ''));
        }
        unset($data['skills']);
        if ($request->has('act_send_cap')) {   // the working-rules form was sent
            $data['wa_read_receipts'] = $request->boolean('wa_read_receipts') ? '1' : '0';
            $data['wa_typing'] = $request->boolean('wa_typing') ? '1' : '0';
        }
        // Secret fields are shown masked: an empty box means "keep what is saved".
        foreach (['ai_api_key', 'gateway_key', 'webhook_secret', 'google_client_secret', 'google_maps_key'] as $secret) {
            if (($data[$secret] ?? '') === '') {
                unset($data[$secret]);
            }
        }
        // The folder must be one Pilot can write to; say so now rather than when a result is lost.
        $folder = rtrim(trim((string) ($data['drive_folder'] ?? '')), '/');
        if ($folder !== '') {
            $folder = str_starts_with($folder, '~') ? (getenv('HOME') ?: getenv('USERPROFILE') ?: '').substr($folder, 1) : $folder;
            if ((! is_dir($folder) && ! @mkdir($folder, 0775, true)) || ! is_writable($folder)) {
                return back()->withInput()->with('err', 'Pilot cannot write to that folder. Check the path: '.$folder);
            }
        }
        $data['drive_folder'] = $folder;
        if (isset($data['ai_api_key'])) {
            $data['ai_api_key'] = self::cleanKey($data['ai_api_key']);
        }
        if (isset($data['google_maps_key'])) {
            $data['google_maps_key'] = self::cleanKey($data['google_maps_key']);
            \Illuminate\Support\Facades\Cache::forget('leadmap:gtiles');
        }
        if ($request->has('map_sent')) {   // the maps card was sent
            $data['map_google_places'] = $request->boolean('map_google_places') ? '1' : '0';
            $data['map_osm'] = $request->boolean('map_osm') ? '1' : '0';
            if ($request->boolean('google_maps_key_remove')) {
                $data['google_maps_key'] = '';
                \Illuminate\Support\Facades\Cache::forget('leadmap:gtiles');
            }
        } else {
            unset($data['map_style']);
        }
        $zones = array_values(array_intersect((array) $request->input('office_zones', []), ['pantry', 'lounge', 'meeting', 'play', 'reception', 'dataroom']));
        Settings::set('office_zones', implode(',', $zones) ?: 'none');
        foreach ($data as $key => $value) {
            Settings::set($key, (string) ($value ?? ''));
        }

        return back()->with('ok', 'Settings saved.');
    }

    /** Saves one person's appearance and workspace choices (theme, accent, size, menu, tabs, office options). */
    public function prefs(Request $request)
    {
        $data = $request->validate([
            'theme' => 'in:dark,light,system', 'accent' => 'in:blue,violet,emerald,amber,rose', 'scale' => 'integer|in:80,90,100,110,125',
            'density' => 'in:comfortable,compact', 'side' => 'in:full,mini', 'menu' => 'in:rail,panel', 'tab_bar' => 'boolean',
            'rail' => 'nullable|array|max:100', 'rail.*' => ['string', 'max:30', 'regex:/^[a-z]+$/'],
            'office_bubbles' => 'boolean', 'office_names' => 'boolean', 'office_motion' => 'boolean',
            'ui' => 'in:auto,studio,classic', 'style' => 'in:auto,'.implode(',', array_keys(\App\Support\Ui::STYLES)), 'motion' => 'in:full,calm,off',
        ]);
        $user = $request->user();
        $user->prefs = array_merge($user->prefs(), $data);
        $user->save();

        return response()->json(['ok' => true, 'prefs' => $user->prefs()]);
    }

    /** The company's default interface and style (also used by the sign-in screen). Director only. */
    public function uiDefault(Request $request)
    {
        abort_unless($request->user()->is_director, 403);
        $d = $request->validate(['ui' => 'required|in:studio,classic', 'style' => 'required|in:'.implode(',', array_keys(\App\Support\Ui::STYLES))]);
        Settings::set('ui_default', $d['ui']);
        Settings::set('ui_style', $d['style']);

        return response()->json(['ok' => true]);
    }

    /** Saves whatever is typed in the AI section, then makes one real call, so "paste key, press Test" just works. */
    public function testAi(Request $request, LlmClient $llm)
    {
        abort_unless($request->user()->allows('settings'), 403);
        $data = $request->validate(['ai_provider' => 'nullable|in:local,anthropic,openai,gemini', 'ai_api_key' => 'nullable|max:300', 'ai_model' => 'nullable|max:100']);
        if (! empty($data['ai_provider'])) {
            Settings::set('ai_provider', $data['ai_provider']);
        }
        if (trim((string) ($data['ai_api_key'] ?? '')) !== '') {
            Settings::set('ai_api_key', self::cleanKey($data['ai_api_key']));
        }
        if ($request->has('ai_model')) {
            Settings::set('ai_model', trim((string) $data['ai_model']));
        }

        $back = redirect()->to(route('settings').'#ai');
        if (Settings::get('ai_provider') === 'local') {
            return $back->with('err', 'Choose Claude, OpenAI or Gemini as the AI service first.');
        }
        if (! Settings::get('ai_api_key')) {
            return $back->with('err', 'Paste the API key first.');
        }
        \Illuminate\Support\Facades\Cache::forget('pilot-ai-model-'.LlmClient::provider()); // start clean: pick the model again
        $check = $llm->diagnose();
        $last = end($check['steps']);
        Settings::set('ai_last_test', json_encode(['ok' => $check['ok'], 'at' => now()->toDateTimeString(), 'text' => $last['detail'], 'steps' => $check['steps']]));

        return $check['ok']
            ? $back->with('ok', 'Connected and saved. '.$last['detail'])
            : $back->with('err', $last['label'].' failed: '.mb_substr($last['detail'], 0, 200));
    }

    /** Keys are often pasted with spaces, quotes or a line break around them. */
    public static function cleanKey(string $key): string
    {
        return trim(preg_replace('/\s+/', '', $key), "\"'`");
    }

    /** Creates a new address token for the live office feed (the old one stops working). */
    public function apiToken(Request $request)
    {
        abort_unless($request->user()->allows('settings'), 403);
        Settings::set('api_token', bin2hex(random_bytes(20)));

        return redirect()->to(route('settings').'#floor')->with('ok', 'New live-feed address created.');
    }
}
