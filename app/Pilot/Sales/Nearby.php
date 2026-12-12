<?php

namespace App\Pilot\Sales;

use App\Models\Contact;
use App\Models\Lead;
use App\Pilot\Leads\MapSearch;

/** Where a customer is, and which of your other customers are close by (a strong reference when you talk to a new lead). */
class Nearby
{
    /** The text to look up: the address, or the address written in the lead's notes, else the city. */
    public static function placeText(Contact $c, ?Lead $l = null): string
    {
        $addr = trim((string) $c->address);
        if ($addr === '' && $l && preg_match('/^Address:\s*(.+)$/mi', (string) $l->notes, $m)) {
            $addr = trim($m[1]);
        }
        $city = trim((string) $c->city);
        if ($addr !== '' && $city !== '' && stripos($addr, $city) === false) {
            $addr .= ', '.$city;
        }

        return mb_substr($addr !== '' ? $addr : $city, 0, 300);
    }

    /** Finds (once) and stores where a contact is. */
    public static function locate(Contact $c, ?Lead $l = null): ?array
    {
        $text = self::placeText($c, $l);
        if ($text === '') {
            return null;
        }
        if ($c->lat !== null && $c->geo_from === $text) {
            return ['lat' => (float) $c->lat, 'lon' => (float) $c->lon, 'exact' => (bool) $c->geo_exact, 'text' => $text];
        }
        $pt = null;
        try {
            // a box around India; the city alone is found by the place search
            $isCity = trim((string) $c->address) === '' && ! ($l && preg_match('/^Address:/mi', (string) $l->notes));
            if ($isCity) {
                $p = MapSearch::place($text.', India');
                $pt = $p ? ['lat' => $p['lat'], 'lon' => $p['lon'], 'exact' => false] : null;
            } else {
                $pt = MapSearch::locate($text, [6.0, 37.5, 68.0, 97.5], '');
            }
        } catch (\Throwable $e) {
            return null;
        }
        if (! $pt) {
            return null;
        }
        $c->forceFill(['lat' => $pt['lat'], 'lon' => $pt['lon'], 'geo_from' => $text, 'geo_exact' => (bool) $pt['exact']])->saveQuietly();

        return $pt + ['text' => $text];
    }

    public static function km(float $a1, float $o1, float $a2, float $o2): float
    {
        $r = 6371;
        $dA = deg2rad($a2 - $a1);
        $dO = deg2rad($o2 - $o1);
        $h = sin($dA / 2) ** 2 + cos(deg2rad($a1)) * cos(deg2rad($a2)) * sin($dO / 2) ** 2;

        return 2 * $r * asin(min(1, sqrt($h)));
    }

    /**
     * Customers near this one: by distance when both are on the map, else the same city.
     * [{id, lead, name, km|null, stage, won, orders}]
     */
    public static function around(Contact $c, ?array $pt, float $radius = 25): array
    {
        $out = [];
        $city = mb_strtolower(trim((string) $c->city));
        $others = Contact::where('id', '!=', $c->id)->where(function ($q) use ($city) {
            $q->whereNotNull('lat');
            if ($city !== '') {
                $q->orWhereRaw('lower(city) = ?', [$city]);
            }
        })->limit(2000)->get(['id', 'name', 'phone', 'city', 'lat', 'lon']);
        if ($others->isEmpty()) {
            return [];
        }
        $leads = Lead::whereIn('contact_id', $others->pluck('id'))->withCount('orders')->get()->groupBy('contact_id');
        foreach ($others as $o) {
            $km = ($pt && $o->lat !== null) ? self::km($pt['lat'], $pt['lon'], (float) $o->lat, (float) $o->lon) : null;
            if ($km !== null && $km > $radius) {
                continue;
            }
            if ($km === null && ($city === '' || mb_strtolower((string) $o->city) !== $city)) {
                continue;
            }
            $ls = $leads[$o->id] ?? collect();
            $best = $ls->sortByDesc(fn ($x) => [$x->stage === 'won', $x->orders_count])->first();
            $orders = $ls->sum('orders_count');
            $out[] = ['id' => $o->id, 'lead' => $best?->id, 'name' => $o->name ?: '+'.$o->phone, 'km' => $km !== null ? round($km, 1) : null, 'lat' => $o->lat !== null ? (float) $o->lat : null, 'lon' => $o->lon !== null ? (float) $o->lon : null,
                'stage' => $best ? \App\Pilot\Pipeline::label($best->stage, $best->pipeline) : null, 'won' => $ls->contains('stage', 'won') || $orders > 0, 'orders' => $orders];
        }
        usort($out, fn ($a, $b) => [! $a['won'], $a['km'] ?? 999] <=> [! $b['won'], $b['km'] ?? 999]);

        return array_slice($out, 0, 12);
    }
}
