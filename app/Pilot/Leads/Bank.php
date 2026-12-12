<?php

namespace App\Pilot\Leads;

use App\Models\Contact;
use App\Models\Lead;
use App\Models\Prospect;
use App\Pilot\Pipeline;
use App\Pilot\WhatsApp\Inbound;
use Illuminate\Database\Eloquent\Builder;

/**
 * The Lead Bank: every lead the company has saved, from every list (Find leads, the lead map, Excel imports,
 * added by hand), with where each one stands now in the sales pipeline.
 */
class Bank
{
    /** The pipeline lead for a saved lead: the one it became, else the newest lead of the same contact or number. */
    public const LEAD = "COALESCE(prospects.lead_id,
        (SELECT l1.id FROM leads l1 WHERE prospects.contact_id IS NOT NULL AND l1.contact_id = prospects.contact_id ORDER BY l1.id DESC LIMIT 1),
        (SELECT l2.id FROM leads l2 JOIN contacts c2 ON c2.id = l2.contact_id WHERE prospects.phone_key IS NOT NULL AND c2.phone_key = prospects.phone_key ORDER BY l2.id DESC LIMIT 1))";

    public const STATUSES = [
        'new' => 'Not contacted', 'queued' => 'Waiting to be messaged', 'contacted' => 'Message sent', 'pipeline' => 'In the pipeline',
        'won' => 'Customer (won)', 'lost' => 'Lost', 'skipped' => 'Skipped', 'nophone' => 'No phone number',
    ];

    public const SOURCES = ['google' => 'Google Maps / web', 'sheet' => 'Excel or CSV', 'manual' => 'Added by hand', 'map' => 'OpenStreetMap'];

    private static function stageSql(): string
    {
        return '(SELECT ls.stage FROM leads ls WHERE ls.id = '.self::LEAD.')';
    }

    /** All saved leads, filtered. $f keys: q, list, status, stage, city, category, source, phone, wa, added, fit, sort. */
    public static function query(array $f): Builder
    {
        $q = Prospect::query()->select('prospects.*')->selectRaw(self::LEAD.' AS bank_lead_id')
            ->join('prospect_lists', 'prospect_lists.id', '=', 'prospects.prospect_list_id');

        if (($s = trim((string) ($f['q'] ?? ''))) !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $s).'%';
            $digits = preg_replace('/\D/', '', $s);
            $q->where(function ($w) use ($like, $digits) {
                foreach (['prospects.name', 'prospects.company', 'prospects.city', 'prospects.address', 'prospects.category', 'prospects.email', 'prospects.notes', 'prospects.website'] as $col) {
                    $w->orWhere($col, 'like', $like);
                }
                if (strlen($digits) >= 4) {
                    $w->orWhere('prospects.phone', 'like', '%'.$digits.'%');
                }
            });
        }
        $list = $f['list'] ?? '';
        if ($list === 'recent') {
            $q->where('prospects.created_at', '>=', now()->subDays(7));
        } elseif ($list !== '' && $list !== 'all' && ctype_digit((string) $list)) {
            $q->where('prospects.prospect_list_id', (int) $list);
        }
        $stage = self::stageSql();
        switch ($f['status'] ?? '') {
            case 'new': $q->whereIn('prospects.status', ['new', 'existing'])->whereNotNull('prospects.phone')->whereRaw(self::LEAD.' IS NULL'); break;
            case 'queued': $q->where('prospects.status', 'queued'); break;
            case 'contacted': $q->where('prospects.status', 'contacted'); break;
            case 'pipeline': $q->whereRaw("{$stage} IS NOT NULL AND {$stage} NOT IN ('won','lost')"); break;
            case 'won': $q->whereRaw("{$stage} = 'won'"); break;
            case 'lost': $q->whereRaw("{$stage} = 'lost'"); break;
            case 'skipped': $q->whereIn('prospects.status', ['skipped', 'failed']); break;
            case 'nophone': $q->whereNull('prospects.phone'); break;
        }
        if (! empty($f['stage'])) {
            $q->whereRaw("{$stage} = ?", [(string) $f['stage']]);
        }
        foreach (['city', 'category'] as $col) {
            if (($v = trim((string) ($f[$col] ?? ''))) !== '') {
                $q->where('prospects.'.$col, 'like', $v);
            }
        }
        if (! empty($f['source'])) {
            $src = (string) $f['source'];
            $src === 'map' ? $q->where('prospects.extra', 'like', '%OpenStreetMap%') : $q->where('prospect_lists.source', $src);
        }
        if (($f['phone'] ?? '') === 'yes') {
            $q->whereNotNull('prospects.phone');
        } elseif (($f['phone'] ?? '') === 'no') {
            $q->whereNull('prospects.phone');
        }
        if (in_array($f['wa'] ?? '', ['yes', 'no', 'unknown'], true)) {
            $q->where('prospects.wa', $f['wa']);
        }
        $days = ['today' => 0, '7d' => 7, '30d' => 30, '90d' => 90][$f['added'] ?? ''] ?? null;
        if ($days !== null) {
            $q->where('prospects.created_at', '>=', $days ? now()->subDays($days) : today());
        }
        if (! empty($f['fit'])) {
            $q->where('prospects.fit', '>=', (int) $f['fit']);
        }

        match ($f['sort'] ?? 'new') {
            'old' => $q->orderBy('prospects.id'),
            'name' => $q->orderByRaw("LOWER(COALESCE(NULLIF(prospects.company,''), prospects.name, '')) ASC"),
            'fit' => $q->orderByRaw('prospects.fit IS NULL')->orderByDesc('prospects.fit'),
            'city' => $q->orderByRaw("prospects.city IS NULL OR prospects.city = ''")->orderBy('prospects.city'),
            default => $q->orderByDesc('prospects.id'),
        };

        return $q;
    }

    /** Where a saved lead stands now: [key, label, tone]. */
    public static function status(Prospect $p, ?Lead $lead): array
    {
        if ($lead) {
            $stages = collect(Pipeline::stages($lead->pipeline ?? null))->keyBy('key');
            $label = $stages[$lead->stage]['label'] ?? ucfirst(str_replace('_', ' ', (string) $lead->stage));

            return [$lead->stage === 'won' ? 'won' : ($lead->stage === 'lost' ? 'lost' : 'pipeline'), $label, $stages[$lead->stage]['color'] ?? 'sky'];
        }
        if (! $p->phone) {
            return ['nophone', 'No phone', 'grey'];
        }

        return match ($p->status) {
            'queued' => ['queued', 'Waiting to message', 'amber'],
            'contacted' => ['contacted', 'Message sent', 'indigo'],
            'skipped', 'failed' => ['skipped', $p->error ?: 'Skipped', 'grey'],
            default => ['new', 'Not contacted', 'teal'],
        };
    }

    /** Makes a pipeline lead from a saved lead (no message is sent). Returns null when it has no phone. */
    public static function toPipeline(Prospect $p, array $opt = []): ?Lead
    {
        if (! $p->phone) {
            return null;
        }
        $key = $p->phone_key ?: Inbound::phoneKey($p->phone);
        $contact = Contact::where('phone_key', $key)->first()
            ?? Contact::create(['phone' => $p->phone, 'phone_key' => $key, 'name' => $p->name ?: $p->company, 'city' => $p->city]);
        $contact->update(array_filter(['name' => $contact->name ?: ($p->name ?: $p->company), 'city' => $contact->city ?: $p->city,
            'address' => \Illuminate\Support\Facades\Schema::hasColumn('contacts', 'address') ? ($contact->address ?: $p->address) : null]));
        $lead = Lead::where('contact_id', $contact->id)->latest('id')->first();
        if (! $lead) {
            $lead = Lead::create(['contact_id' => $contact->id, 'source' => 'leadfinder', 'stage' => 'new', 'mode' => 'ai', 'temperature' => 'cold',
                'score' => max(10, min(60, (int) ($p->fit ?? 30))), 'labels' => array_values(array_filter([$opt['label'] ?? 'lead bank'])),
                'assigned_agent_id' => $opt['agent_id'] ?? null, 'interest' => $opt['interest'] ?? null, 'memory' => [],
                'notes' => trim(($p->company ? "Business: {$p->company}\n" : '').($p->category ? "Type: {$p->category}\n" : '').($p->address ? "Address: {$p->address}\n" : '')
                    .($p->website ? "Website: {$p->website}\n" : '').($p->source_url ? "Found at: {$p->source_url}\n" : '').($p->notes ? $p->notes : ''))]);
        }
        $p->update(['contact_id' => $contact->id, 'lead_id' => $lead->id, 'status' => $p->status === 'contacted' ? 'contacted' : 'existing']);

        return $lead;
    }
}
