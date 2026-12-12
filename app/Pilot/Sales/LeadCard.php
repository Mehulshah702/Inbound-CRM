<?php

namespace App\Pilot\Sales;

use App\Pilot\Settings;

/** How the lead card looks: which fields show, in what order, the owner's own fields, and spacing. */
class LeadCard
{
    public const BUILTIN = [
        'assigned_agent_id' => 'Responsible', 'value' => 'Deal value', 'interest' => 'Wants', 'temperature' => 'Priority',
        'next_followup_at' => 'Follow-up', 'source' => 'Source', 'customer_type' => 'Price list', 'labels' => 'Tags',
        'phone' => 'Phone', 'city' => 'City or area', 'address' => 'Address', 'map' => 'Map and customers nearby', 'lost_reason' => 'Why lost', 'notes' => 'Lead notes',
    ];

    public const TYPES = ['text' => 'Text', 'number' => 'Number', 'money' => 'Amount (Rs)', 'date' => 'Date', 'select' => 'Choose from a list', 'phone' => 'Phone', 'url' => 'Link', 'check' => 'Yes / No'];

    public const DEFAULT_HIDDEN = ['phone', 'city'];

    public static function config(): array
    {
        $c = json_decode((string) Settings::get('lead_card', ''), true) ?: [];
        $custom = array_values(array_filter($c['custom'] ?? [], fn ($f) => isset($f['key'], $f['label']) && isset(self::TYPES[$f['type'] ?? ''])));
        $known = array_merge(array_keys(self::BUILTIN), array_column($custom, 'key'));
        $fields = [];
        foreach ($c['fields'] ?? [] as $f) {
            if (in_array($f['key'] ?? '', $known, true) && ! in_array($f['key'], array_column($fields, 'key'), true)) {
                $fields[] = ['key' => $f['key'], 'show' => (bool) ($f['show'] ?? true)];
            }
        }
        foreach ($known as $k) {   // new fields go to the end, shown
            if (! in_array($k, array_column($fields, 'key'), true)) {
                $fields[] = ['key' => $k, 'show' => ! in_array($k, self::DEFAULT_HIDDEN, true)];
            }
        }

        return ['fields' => $fields, 'custom' => $custom, 'density' => ($c['density'] ?? 'compact') === 'comfy' ? 'comfy' : 'compact',
            'ai_tab' => (bool) ($c['ai_tab'] ?? true), 'next_step' => (bool) ($c['next_step'] ?? true), 'money' => (bool) ($c['money'] ?? true)];
    }

    public static function save(array $in): array
    {
        $custom = [];
        foreach (array_slice($in['custom'] ?? [], 0, 30) as $f) {
            $label = trim(mb_substr((string) ($f['label'] ?? ''), 0, 40));
            $type = (string) ($f['type'] ?? 'text');
            if ($label === '' || ! isset(self::TYPES[$type])) {
                continue;
            }
            $key = preg_match('/^cf_[a-z0-9_]{1,24}$/', (string) ($f['key'] ?? '')) ? $f['key'] : 'cf_'.substr(md5($label.microtime()), 0, 8);
            $opts = $type === 'select' ? array_values(array_filter(array_map(fn ($o) => trim(mb_substr($o, 0, 40)), is_array($f['options'] ?? null) ? $f['options'] : explode(',', (string) ($f['options'] ?? ''))))) : [];
            $custom[] = ['key' => $key, 'label' => $label, 'type' => $type, 'options' => array_slice($opts, 0, 30)];
        }
        $fields = array_map(fn ($f) => ['key' => (string) ($f['key'] ?? ''), 'show' => (bool) ($f['show'] ?? true)], $in['fields'] ?? []);
        Settings::set('lead_card', json_encode(['fields' => $fields, 'custom' => $custom, 'density' => $in['density'] ?? 'compact',
            'ai_tab' => (bool) ($in['ai_tab'] ?? true), 'next_step' => (bool) ($in['next_step'] ?? true), 'money' => (bool) ($in['money'] ?? true)]));

        return self::config();
    }

    public static function label(string $key, array $cfg): string
    {
        foreach ($cfg['custom'] as $f) {
            if ($f['key'] === $key) {
                return $f['label'];
            }
        }

        return self::BUILTIN[$key] ?? $key;
    }
}
