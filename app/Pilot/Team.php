<?php

namespace App\Pilot;

use App\Models\Agent;

/** The roster of AI employees. */
class Team
{
    private static array $cache = [];

    public static function get(string $key): ?Agent
    {
        return self::$cache[$key] ??= Agent::where('key', $key)->first();
    }

    public static function forIntent(string $intent): ?Agent
    {
        $key = match ($intent) {
            'order', 'payment', 'tracking' => 'orders',
            'complaint', 'human' => 'support',
            default => 'sales',
        };
        foreach (array_unique([$key, 'sales', 'support', 'orders', 'reception']) as $k) {
            if (($agent = self::get($k)) && $agent->enabled) {
                return $agent;
            }
        }

        return null;
    }

    public static function flush(): void
    {
        self::$cache = [];
    }

    /** Areas a role can be allowed to open. */
    public const AREAS = [
        'office' => 'Office and overview', 'inbox' => 'Inbox (chat with customers)', 'sales' => 'Leads, orders and support',
        'growth' => 'Ads, follow-ups, broadcasts, content', 'catalog' => 'Catalogue and knowledge', 'tasks' => 'Tasks, approvals and reports',
        'accounts' => 'Accounts (PI, invoices, payments, ledger)', 'whatsapp' => 'WhatsApp numbers', 'team' => 'Team, offices and roles', 'settings' => 'Business settings',
    ];

    /**
     * Automatic jobs an AI employee can be given. An employee with a job is picked by the engine for that work
     * (answering leads, follow-ups, orders…). Without a job they only do the tasks you assign.
     */
    public const JOBS = [
        'sales' => 'Answers new leads and sells (replies to WhatsApp chats)',
        'reception' => 'Receptionist: welcomes every new lead',
        'followup' => 'Follows up silent leads and runs broadcasts',
        'orders' => 'Orders, payments and delivery updates',
        'support' => 'Customer support and complaints',
        'ads' => 'Ads analyst',
        'content' => 'Content writer (ad copy, posts, scripts)',
        'manager' => 'Office manager (daily report, takes general instructions)',
    ];

    /**
     * Makes sure the bare minimum exists: the Director role (full access) and the first login set up as the
     * Director with a seat in the office. Nothing else is created: offices, roles and employees are yours to add.
     */
    public static function bootstrapOffice(): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('roles')) {
            return;
        }
        if (! \App\Models\Role::where('is_system', true)->exists()) {
            \App\Models\Role::create(['name' => 'Director', 'permissions' => array_keys(self::AREAS), 'is_system' => true]);
        }

        $director = \App\Models\User::where('is_director', true)->first() ?? \App\Models\User::orderBy('id')->first();
        if ($director) {
            $director->forceFill(['is_director' => true, 'role_id' => \App\Models\Role::where('is_system', true)->value('id')])->save();
            if (! Agent::where('user_id', $director->id)->exists()) {
                Agent::create([
                    'key' => 'person-'.$director->id, 'type' => 'human', 'user_id' => $director->id, 'name' => $director->name ?: 'Director', 'title' => 'Director',
                    'color' => '#FFD27A', 'look' => 2, 'status_text' => 'Running the business',
                    'department_id' => \App\Models\Department::where('kind', 'director')->value('id') ?? \App\Models\Department::orderBy('sort')->value('id'),
                    'persona' => 'Owner of the business.',
                ]);
            }
        }
        self::flush();
    }

    /** The person who should take a chat the AI hands over: someone in the matching office, else any staff, else the Director. */
    public static function humanFor(string $intent): ?Agent
    {
        $people = Agent::where('type', 'human')->where('enabled', true)->with('user', 'department')->get();
        if ($people->isEmpty()) {
            return null;
        }
        $want = in_array($intent, ['complaint', 'human', 'tracking', 'payment']) ? 'support' : 'sales';
        $load = fn (Agent $a) => \App\Models\Lead::where('assigned_agent_id', $a->id)->where('mode', 'human')->whereNotIn('stage', ['won', 'lost'])->count();
        $staff = $people->filter(fn ($a) => ! $a->user?->is_director);
        $match = $staff->filter(fn ($a) => str_contains(strtolower((string) $a->department?->name), $want));

        return ($match->isNotEmpty() ? $match : ($staff->isNotEmpty() ? $staff : $people))->sortBy($load)->first();
    }

    /** Picks the AI employee best suited to an instruction written in plain words. */
    public static function route(string $text): ?Agent
    {
        $t = mb_strtolower($text);
        $rules = [
            'ads' => '/\b(ads?|campaigns?|budget|cpl|cost per|roas|facebook|instagram ad|meta)\b/u',
            'content' => '/\b(write|post|caption|reel|script|creative|poster|copy|content|blog|broadcast text)\b/u',
            'orders' => '/\b(orders?|ship|dispatch|courier|tracking|deliver|payment|paid|invoice|cod)\b/u',
            'support' => '/\b(complain|complaint|refund|return|replace|damaged|broken|support|issue|problem)\b/u',
            'followup' => '/\b(follow ?up|chase|remind|no reply|did not reply|didn\'t reply|re-?engage)\b/u',
            'manager' => '/\b(report|summary|numbers|how (are|is) we|performance|plan|meeting notes)\b/u',
            'sales' => '/\b(leads?|contacts?|customers?|message|whatsapp|send|call|price|quote|collect|find|shops?|stores?|dealers?|retailers?)\b/u',
        ];
        foreach ($rules as $key => $re) {
            if (preg_match($re, $t) && ($a = self::get($key)) && $a->enabled) {
                return $a;
            }
        }

        return (($a = self::get('manager')) && $a->enabled ? $a : null) ?? Agent::where('type', 'ai')->where('enabled', true)->orderBy('id')->first();
    }
}
