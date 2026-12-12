<?php

namespace App\Pilot;

use App\Models\Setting;

/** Key/value settings stored in the database, edited from the Settings screen. */
class Settings
{
    private static ?array $cache = null;

    /** The WhatsApp gateway is shared by all companies, so its address and keys always live in main's settings. */
    public const SHARED = ['gateway_url', 'gateway_key', 'webhook_secret'];

    public static function flush(): void
    {
        self::$cache = null;
    }

    public const DEFAULTS = [
        'business_name' => '',
        'business_about' => '',
        'business_phone' => '',
        'business_website' => '',
        'assistant_name' => 'Pilot Assistant',
        'languages' => '',
        'approved_claims' => '',
        'banned_claims' => '',
        'upi_id' => '',
        'upi_name' => '',
        'cod_enabled' => '1',
        'shipping_fee' => '0',
        'free_shipping_above' => '0',
        'max_discount_percent' => '5',
        'work_start' => '09:00',
        'work_end' => '21:00',
        'reply_delay_seconds' => '6',
        'typing_seconds' => '3',
        'daily_followup_cap' => '150',
        'broadcast_per_minute' => '8',
        'broadcast_per_day' => '300',
        'review_after_days' => '3',
        'reorder_after_days' => '30',
        // After-sale reminders (Follow-ups page). Off until the owner switches them on.
        'pay_remind_on' => '0',
        'pay_remind_days' => '0,7,15',
        'pay_remind_msg' => "Namaste {name} ji, a gentle reminder from {business}: {amount} is pending (bill {bill}, {date}). Please arrange the payment when convenient. Thank you!",
        'reorder_remind_on' => '0',
        'reorder_remind_msg' => "Namaste {name} ji! It has been about {days} days since you took {product}. Is it time to reorder? Reply YES and we will send it.",
        'season_remind_on' => '0',
        'season_remind_msg' => "Namaste {name} ji, the season for {product} is starting. Shall we keep your stock ready? Reply with the quantity you need.",
        // The owner's evening summary on WhatsApp.
        'digest_on' => '0',
        'digest_hour' => '20',
        'report_hour' => '9',
        'ai_provider' => 'local',          // local | anthropic | openai | gemini
        'ai_api_key' => '',
        'ai_model' => '',
        // Lead map: the map you see, and an optional Google Maps key (real Google map + Google Maps business search).
        'map_style' => 'osm',           // osm | light | satellite | google
        'google_maps_key' => '',
        'map_google_places' => '1',
        'map_osm' => '0',               // OpenStreetMap business listings on the lead map (off: few Indian shops, often slow)
        'gateway_url' => 'http://127.0.0.1:3101',
        'gateway_key' => '',
        'webhook_secret' => '',
        'wa_country_code' => '91',
        'office_columns' => '3',           // offices per row on the 3D floor
        'office_zones' => 'pantry,lounge,meeting,play,reception,dataroom',   // shared areas shown on the floor
        'api_token' => '',
        'office_call' => '',
        'act_new_contacts' => 'owner',     // who may let employees message numbers that never wrote to us: owner (tasks you give) | ask (always ask) 
        'act_send_cap' => '25',
        'ai_replies' => '1',          // the top-bar switch: '0' stops automatic AI replies and follow-ups
        'autopilot_keep_after_owner' => '0',   // '1' = AI keeps handling a chat even after the owner replies from their phone
        'sales_rules' => '',          // the owner's own selling rules, read in every chat
        'skills_off' => '',           // sales playbooks switched off (comma list)
        'pipeline' => '',             // the sales stages (JSON), see App\Pilot\Pipeline
        'ai_web_fallback' => '1',    // look up answers on the internet when Knowledge has nothing
        'datacenter_code' => '',     // hashed; empty = the default passcode 95748
        'wa_read_receipts' => '1',   // blue ticks when a chat is opened or answered
        'wa_typing' => '1',          // show "typing…" to the customer before AI replies
        'presence' => '',            // who is out of the office (JSON), set by "I'm leaving" / "I'm back"
        'owner_phones' => '',        // the Director's own WhatsApp number(s): messages from them are commands, not leads
        'away_forward_urgent' => '1', // while away, forward urgent customer messages to the Director's own WhatsApp
        'office_floors' => '3',      // floors of the 3D building (1 to 6); offices go on them (Team → office → Floor)
        'office_layout' => '',   // {"room:1":[dx,dz],"zone:pantry":[dx,dz],"desk:1:0":[dx,dz]} moved by hand in the 3D office
        'quick_replies' => '',            // one per line; shown in the chat box (type / )            // most messages one task may send before it has to ask you
        'drive_folder' => '',
        'google_client_id' => '',
        'google_client_secret' => '',
        'google_refresh_token' => '',
        'google_folder_id' => '',
        'ai_last_test' => '',
    ];

    public static function all(): array
    {
        if (self::$cache === null) {
            try {
                self::$cache = Setting::pluck('value', 'key')->all();
                if (! \App\Support\Tenant::isMain()) {
                    self::$cache = array_merge(self::$cache, \App\Support\Tenant::mainSettings(self::SHARED));
                }
            } catch (\Throwable $e) {
                self::$cache = [];
            }
        }

        return self::$cache + self::DEFAULTS;
    }

    public static function get(string $key, $default = null)
    {
        $all = self::all();
        $value = $all[$key] ?? null;

        return ($value === null || $value === '') ? ($default ?? (self::DEFAULTS[$key] ?? null)) : $value;
    }

    public static function set(string $key, $value): void
    {
        if (in_array($key, self::SHARED, true) && ! \App\Support\Tenant::isMain()) {
            \App\Support\Tenant::setMainSetting($key, $value);
            self::$cache = null;

            return;
        }
        Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        self::$cache = null;
    }

    /** Shared areas switched on for the office floor. */
    public static function zones(): array
    {
        return array_values(array_filter(explode(',', (string) self::get('office_zones')), fn ($z) => $z !== '' && $z !== 'none'));
    }

    public static function int(string $key): int
    {
        return (int) self::get($key, 0);
    }

    /** True when the current time is inside the hours we allow ourselves to start conversations. */
    public static function withinWorkHours(?\Carbon\Carbon $at = null): bool
    {
        $t = ($at ?? now())->format('H:i');

        return $t >= self::get('work_start') && $t < self::get('work_end');
    }

    public static function nextWorkStart(): \Carbon\Carbon
    {
        [$h, $m] = array_map('intval', explode(':', self::get('work_start')));
        $start = now()->setTime($h, $m);

        return $start->isPast() && ! self::withinWorkHours() ? $start->addDay() : $start;
    }
}
