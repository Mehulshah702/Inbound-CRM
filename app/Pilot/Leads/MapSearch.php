<?php

namespace App\Pilot\Leads;

use App\Models\Contact;
use App\Pilot\Ai\LlmClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Lead map: finds real businesses in a place and puts them on the map.
 *  - Where: OpenStreetMap's Nominatim turns "Vadodara" into a point, a box and the city boundary.
 *  - Map listings: OpenStreetMap (Overpass) gives businesses that are actually mapped there, with exact locations.
 *  - Web: the AI searches Google, IndiaMART and JustDial for more (with phone numbers); their addresses are put on the map.
 * Everything is cached, and Nominatim is asked at most once a second, as its rules require.
 */
class MapSearch
{
    private const UA = 'PilotBusinessSuite/1.0 (local business CRM; lead map)';

    /** Words people use → OpenStreetMap tags + words to look for in names. */
    private const KINDS = [
        'agro|pesticide|fertili[sz]er|seed|krishi|kheti|farm input|agri' => [[['shop', 'agrarian'], ['shop', 'garden_centre'], ['shop', 'farm']], ['agro', 'krishi', 'kisan', 'seeds', 'fertili', 'pesticide', 'agri', 'beej', 'khad']],
        'hardware|paint|sanitary|plumb' => [[['shop', 'hardware'], ['shop', 'doityourself'], ['shop', 'paint'], ['shop', 'bathroom_furnishing']], ['hardware', 'paint', 'sanitary']],
        'electric|electronics|mobile|phone' => [[['shop', 'electronics'], ['shop', 'electrical'], ['shop', 'mobile_phone']], ['electric', 'electronics', 'mobile']],
        'medical|pharma|chemist|medicine' => [[['amenity', 'pharmacy'], ['shop', 'chemist'], ['healthcare', 'pharmacy']], ['medical', 'pharma', 'chemist']],
        'hospital|clinic|doctor' => [[['amenity', 'hospital'], ['amenity', 'clinic'], ['amenity', 'doctors']], ['hospital', 'clinic']],
        'grocery|kirana|supermarket|provision|general store' => [[['shop', 'supermarket'], ['shop', 'convenience'], ['shop', 'grocery']], ['kirana', 'provision', 'general store', 'mart']],
        'restaurant|hotel|cafe|food|dhaba' => [[['amenity', 'restaurant'], ['amenity', 'cafe'], ['amenity', 'fast_food'], ['tourism', 'hotel']], ['restaurant', 'hotel', 'cafe', 'dhaba']],
        'cloth|garment|textile|fashion|saree' => [[['shop', 'clothes'], ['shop', 'fabric'], ['shop', 'tailor']], ['textile', 'garment', 'saree', 'fashion', 'cloth']],
        'furniture|interior' => [[['shop', 'furniture'], ['shop', 'interior_decoration']], ['furniture', 'interior']],
        'car|auto|motor|garage|tyre|bike' => [[['shop', 'car'], ['shop', 'car_repair'], ['shop', 'car_parts'], ['shop', 'motorcycle'], ['shop', 'tyres']], ['auto', 'motors', 'garage', 'tyre']],
        'school|college|coaching|academy|institute' => [[['amenity', 'school'], ['amenity', 'college'], ['amenity', 'university']], ['school', 'academy', 'institute', 'coaching']],
        'jewel|gold|silver' => [[['shop', 'jewelry']], ['jewel', 'gold', 'ornament']],
        'salon|beauty|spa|parlour' => [[['shop', 'beauty'], ['shop', 'hairdresser']], ['salon', 'beauty', 'parlour']],
        'gym|fitness' => [[['leisure', 'fitness_centre']], ['gym', 'fitness']],
        'bank|finance' => [[['amenity', 'bank']], ['bank', 'finance']],
        'builder|construction|cement|steel|tiles|marble' => [[['shop', 'trade'], ['craft', 'builder'], ['shop', 'tiles']], ['cement', 'steel', 'builders', 'tiles', 'marble', 'construction']],
        'dairy|milk' => [[['shop', 'dairy']], ['dairy', 'milk']],
        'bakery|sweet|mithai' => [[['shop', 'bakery'], ['shop', 'confectionery'], ['shop', 'pastry']], ['bakery', 'sweets', 'mithai']],
        'factory|industr|manufactur|plant' => [[['landuse', 'industrial'], ['man_made', 'works'], ['industrial', '*']], ['industries', 'pvt', 'ltd', 'enterprise', 'manufactur']],
        'office|company|consult|it |software' => [[['office', 'company'], ['office', 'it'], ['office', 'consulting']], ['solutions', 'technologies', 'consult', 'infotech']],
    ];

    /** "find pesticide dealers in Vadodara" → what, where, kinds. Works offline; the AI is only a better reader when present. */
    public static function parse(string $text): array
    {
        $t = trim(preg_replace('/\s+/', ' ', $text));
        $what = $t;
        $where = '';
        if (preg_match('/^(?:find|search|show|get|look for|list)?\s*(?:me\s+)?(?:leads?\s+(?:for|of)\s+)?(.+?)\s+(?:in|from|near|around|at)\s+([^,]+(?:,\s*[^,]+)?)$/iu', $t, $m)) {
            [$what, $where] = [$m[1], $m[2]];
        } elseif (preg_match('/^(?:find\s+)?(?:leads?\s+)?(?:from|in)\s+([^,]+?)\s+(?:for|of)?\s*(.+)$/iu', $t, $m)) {
            [$where, $what] = [$m[1], $m[2]];
        } elseif (preg_match('/^(.+?)\s+(?:me|mein|ma|maa|se|thi)\s+(.+?)(?:\s+(?:dhundho|dhoondo|shodho|batao|find karo|lao))?$/iu', $t, $m)) {
            [$where, $what] = [$m[1], $m[2]];
        }
        $what = trim(preg_replace('/^(?:(?:find|search|show|get|list of|list|of|leads? (?:for|of)|all|the|some|new)\s+)+/iu', '', $what));
        $what = trim(preg_replace('/\s+leads?$/iu', '', $what));
        $where = trim($where, " .");
        // "Find leads from Vadodara": no kind of business named, so look for the people who buy what we sell.
        $generic = $what === '' || preg_match('/^(?:leads?|customers?|buyers?|clients?|businesses|companies|prospects?|parties|grahak|log)$/iu', $what);
        if ($generic) {
            $what = self::idealBuyer();
        }

        return ['what' => mb_substr($what, 0, 120), 'where' => mb_substr($where, 0, 100), 'guessed' => (bool) $generic] + self::kinds($what);
    }

    /** Who usually buys from this business, in a few words ("pesticide and fertiliser dealers"). */
    public static function idealBuyer(): string
    {
        $about = trim(\App\Pilot\Settings::get('business_name').'. '.\App\Pilot\Settings::get('business_about').'. '
            .\App\Models\Product::where('is_active', true)->limit(12)->pluck('name')->implode(', '));

        return Cache::remember('leadmap:buyer:'.md5($about), now()->addDays(7), function () use ($about) {
            if (LlmClient::provider() !== 'local' && strlen($about) > 5) {
                try {
                    $t = trim(app(LlmClient::class)->complete('You name the type of business that buys from the company described. Reply with 2 to 6 words only, plural, the way it is written on Google Maps (e.g. "pesticide and fertiliser dealers", "hardware shops", "textile wholesalers"). No other text.',
                        [['role' => 'user', 'content' => $about]], 30), " \t\n\r.\"'");
                    if ($t !== '' && mb_strlen($t) < 60) {
                        return $t;
                    }
                } catch (\Throwable $e) {
                    // fall back to the words below
                }
            }
            foreach (self::KINDS as $re => [$t, $w]) {
                if (preg_match('/'.$re.'/iu', $about)) {
                    return match (true) {
                        str_contains($re, 'agro') => 'agro, seed and fertiliser dealers',
                        default => explode('|', $re)[0].' dealers',
                    };
                }
            }

            return 'dealers and shops';
        });
    }

    public static function kinds(string $what): array
    {
        $tags = [];
        $words = [];
        foreach (self::KINDS as $re => [$t, $w]) {
            if (preg_match('/'.$re.'/iu', $what)) {
                $tags = array_merge($tags, $t);
                $words = array_merge($words, $w);
            }
        }
        if (! $words) { // nothing known: look for the person's own words in business names
            $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($what)), fn ($w) => mb_strlen($w) >= 4 && ! in_array($w, ['dealers', 'dealer', 'shops', 'shop', 'stores', 'store', 'traders', 'trader', 'wholesale', 'retail', 'retailers', 'distributors', 'businesses', 'companies', 'near', 'with', 'that', 'sell', 'sells', 'buyers', 'customers', 'leads', 'clients', 'people'], true)));
        }

        return ['tags' => array_slice($tags, 0, 8), 'words' => array_slice(array_values(array_unique($words)), 0, 10)];
    }

    /** Waits so Nominatim is asked at most once a second (shared by every request). */
    private static function nominatim(array $q): array
    {
        $lock = Cache::lock('pilot-nominatim', 10);
        $lock->block(8);
        try {
            $last = (float) Cache::get('pilot-nominatim-at', 0);
            $wait = 1.05 - (microtime(true) - $last);
            if ($wait > 0) {
                usleep((int) ($wait * 1e6));
            }
            $res = Http::withHeaders(['User-Agent' => self::UA, 'Accept-Language' => 'en'])->timeout(15)
                ->get('https://nominatim.openstreetmap.org/search', $q + ['format' => 'jsonv2']);
            Cache::put('pilot-nominatim-at', microtime(true), 60);
        } finally {
            $lock->release();
        }
        if (! $res->ok()) {
            throw new \RuntimeException('The map service did not answer (HTTP '.$res->status().'). Check the internet connection and try again.');
        }

        return (array) $res->json();
    }

    /** A place → centre, box and outline. */
    public static function place(string $where): ?array
    {
        $key = 'leadmap:place:'.md5(mb_strtolower($where));

        return Cache::remember($key, now()->addDays(60), function () use ($where) {
            $rows = self::nominatim(['q' => $where, 'countrycodes' => 'in', 'limit' => 1, 'polygon_geojson' => 1, 'polygon_threshold' => 0.002, 'addressdetails' => 1]);
            if (! $rows) {
                $rows = self::nominatim(['q' => $where, 'limit' => 1, 'polygon_geojson' => 1, 'polygon_threshold' => 0.002]);
            }
            $r = $rows[0] ?? null;
            if (! $r) {
                return null;
            }
            $bb = array_map('floatval', $r['boundingbox'] ?? []); // [south, north, west, east]
            // A huge area (a whole state) would make the business search slow: keep it to about 60 km around the centre.
            $lat = (float) $r['lat'];
            $lon = (float) $r['lon'];
            if (count($bb) === 4 && (($bb[1] - $bb[0]) > 0.6 || ($bb[3] - $bb[2]) > 0.6)) {
                $bb = [$lat - 0.3, $lat + 0.3, $lon - 0.3, $lon + 0.3];
            }
            $shape = $r['geojson'] ?? null;
            if ($shape && ! in_array($shape['type'] ?? '', ['Polygon', 'MultiPolygon'], true)) {
                $shape = null;
            }

            return ['name' => $r['display_name'] ?? $where, 'short' => $r['name'] ?? $where, 'lat' => $lat, 'lon' => $lon, 'box' => $bb, 'shape' => $shape, 'type' => $r['type'] ?? ''];
        });
    }

    /** Businesses mapped on OpenStreetMap inside the box that match the kinds or the name words. */
    public static function listings(array $box, array $tags, array $words, int $max = 120): array
    {
        [$s, $n, $w, $e] = $box;
        $bb = sprintf('%.5f,%.5f,%.5f,%.5f', $s, $w, $n, $e);
        $key = 'leadmap:osm:'.md5($bb.json_encode($tags).json_encode($words));

        return Cache::remember($key, now()->addHours(12), function () use ($bb, $tags, $words, $max) {
            $parts = [];
            foreach ($tags as [$k, $v]) {
                $parts[] = $v === '*' ? "nwr[\"{$k}\"][\"name\"]({$bb});" : "nwr[\"{$k}\"=\"{$v}\"]({$bb});";
            }
            $words = array_values(array_filter(array_map(fn ($x) => preg_replace('/[^\p{L}\p{N} ]+/u', '', $x), $words)));
            if ($words) {
                $re = implode('|', $words);
                foreach (['shop', 'office', 'craft', 'amenity', 'industrial'] as $k) {
                    $parts[] = "nwr[\"{$k}\"][\"name\"~\"{$re}\",i]({$bb});";
                }
            }
            if (! $parts) {
                return [];
            }
            $ql = '[out:json][timeout:25];('.implode('', $parts).');out center tags '.$max.';';
            $res = null;
            foreach (['https://overpass-api.de/api/interpreter', 'https://overpass.kumi.systems/api/interpreter'] as $url) {
                try {
                    $res = Http::withHeaders(['User-Agent' => self::UA])->asForm()->timeout(35)->post($url, ['data' => $ql]);
                    if ($res->ok()) {
                        break;
                    }
                } catch (\Throwable $ex) {
                    $res = null;
                }
            }
            if (! $res || ! $res->ok()) {
                throw new \RuntimeException('The map listings service is busy. Try again in a minute; the web search still works.');
            }
            $out = [];
            foreach ((array) ($res->json('elements') ?? []) as $el) {
                $tg = $el['tags'] ?? [];
                $lat = $el['lat'] ?? $el['center']['lat'] ?? null;
                $lon = $el['lon'] ?? $el['center']['lon'] ?? null;
                if (! $lat || empty($tg['name'])) {
                    continue;
                }
                $addr = trim(implode(', ', array_filter([trim(($tg['addr:housenumber'] ?? '').' '.($tg['addr:street'] ?? '')), $tg['addr:suburb'] ?? null, $tg['addr:city'] ?? null, $tg['addr:postcode'] ?? null])));
                $out[] = ['company' => $tg['name'], 'phone' => $tg['phone'] ?? $tg['contact:phone'] ?? $tg['mobile'] ?? $tg['contact:mobile'] ?? '', 'address' => $addr,
                    'website' => $tg['website'] ?? $tg['contact:website'] ?? '', 'category' => self::label($tg), 'lat' => (float) $lat, 'lon' => (float) $lon, 'source' => 'map',
                    'source_url' => 'https://www.openstreetmap.org/'.($el['type'] ?? 'node').'/'.($el['id'] ?? ''), 'exact' => true];
            }

            return array_slice($out, 0, $max);
        });
    }

    private static function label(array $tg): string
    {
        foreach (['shop', 'amenity', 'office', 'craft', 'industrial', 'healthcare', 'leisure', 'tourism'] as $k) {
            if (! empty($tg[$k])) {
                return ucfirst(str_replace('_', ' ', $tg[$k] === 'yes' ? $k : $tg[$k]));
            }
        }

        return 'Business';
    }

    /** An address from the web → a point on the map (inside the searched area when possible). */
    public static function locate(string $address, array $box, string $where): ?array
    {
        $address = trim($address);
        if ($address === '') {
            return null;
        }
        $key = 'leadmap:addr:'.md5(mb_strtolower($address.'|'.$where));
        $hit = Cache::get($key);
        if ($hit !== null) {
            return $hit ?: null;
        }
        if (self::googleKey() !== '') {
            try {
                $g = self::googleGeocode($address.(stripos($address, $where) === false && $where !== '' ? ', '.$where : ''), $box);
                if ($g) {
                    Cache::put($key, $g, now()->addDays(90));

                    return $g;
                }
            } catch (\Throwable $e) {
                // fall back to OpenStreetMap below
            }
        }
        [$s, $n, $w, $e] = $box;
        $q = ['q' => $address.(stripos($address, $where) === false && $where !== '' ? ', '.$where : ''), 'limit' => 1, 'countrycodes' => 'in',
            'viewbox' => "{$w},{$n},{$e},{$s}", 'bounded' => 1];
        $rows = self::nominatim($q);
        if (! $rows) { // the street is not on the map: try the locality (the part before the city)
            $bits = array_values(array_filter(array_map('trim', explode(',', $address))));
            $loc = count($bits) > 2 ? $bits[count($bits) - 3].', '.$where : '';
            $rows = $loc !== '' ? self::nominatim(['q' => $loc, 'limit' => 1, 'countrycodes' => 'in', 'viewbox' => "{$w},{$n},{$e},{$s}", 'bounded' => 1]) : [];
            $exact = false;
        } else {
            $exact = in_array($rows[0]['type'] ?? '', ['house', 'building', 'shop', 'commercial', 'retail', 'office', 'yes'], true) || ($rows[0]['category'] ?? '') === 'shop';
        }
        $r = $rows[0] ?? null;
        $out = $r ? ['lat' => (float) $r['lat'], 'lon' => (float) $r['lon'], 'exact' => $exact] : false;
        Cache::put($key, $out, now()->addDays(90));

        return $out ?: null;
    }

    /** Marks businesses we already know (same phone) so they show as customers, not new leads. */
    public static function known(array $items): array
    {
        $keys = [];
        foreach ($items as $i => $it) {
            $p = Finder::phone($it['phone'] ?? null);
            if ($p) {
                $keys[\App\Pilot\WhatsApp\Inbound::phoneKey($p)][] = $i;
            }
        }
        if ($keys) {
            foreach (Contact::whereIn('phone_key', array_keys($keys))->get(['phone_key', 'name']) as $c) {
                foreach ($keys[$c->phone_key] ?? [] as $i) {
                    $items[$i]['known'] = $c->name ?: 'In your contacts';
                }
            }
            // Already saved in the Lead Bank (any list): shown with a tag, and can be hidden from the results.
            $banked = \App\Models\Prospect::whereIn('phone_key', array_keys($keys))->join('prospect_lists', 'prospect_lists.id', '=', 'prospects.prospect_list_id')
                ->get(['prospects.phone_key', 'prospect_lists.name']);
            foreach ($banked as $b) {
                foreach ($keys[$b->phone_key] ?? [] as $i) {
                    $items[$i]['bank'] = $b->name;
                }
            }
        }

        return $items;
    }

    // ------------------------------------------------------------------ map looks and Google

    public static function googleKey(): string
    {
        return trim((string) \App\Pilot\Settings::get('google_maps_key', ''));
    }

    /** Every map look this computer can show: free ones always, Google when a key is saved. */
    public static function styles(): array
    {
        $osmAttr = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors';
        $out = [
            'osm' => ['name' => 'Map', 'url' => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', 'attr' => $osmAttr, 'max' => 19],
            'light' => ['name' => 'Light', 'url' => 'https://{s}.basemaps.cartocdn.com/rastertiles/voyager/{z}/{x}/{y}{r}.png', 'sub' => 'abcd', 'attr' => $osmAttr.' &copy; <a href="https://carto.com/attributions">CARTO</a>', 'max' => 19],
            'satellite' => ['name' => 'Satellite', 'url' => 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', 'attr' => 'Imagery &copy; Esri, Maxar, Earthstar Geographics', 'max' => 18],
        ];
        if (($g = self::googleTiles()) !== null) {
            $out['google'] = $g;
        }

        return $out;
    }

    /** A Google Map Tiles session (valid about two weeks; made again when it runs out). */
    public static function googleTiles(): ?array
    {
        $key = self::googleKey();
        if ($key === '') {
            return null;
        }
        $s = Cache::get('leadmap:gtiles');
        if (! $s || ($s['until'] ?? 0) < time() + 3600) {
            try {
                $r = Http::timeout(10)->post('https://tile.googleapis.com/v1/createSession?key='.urlencode($key), ['mapType' => 'roadmap', 'language' => 'en-IN', 'region' => 'IN']);
                if (! $r->ok() || ! $r->json('session')) {
                    Cache::put('leadmap:gtiles-error', self::googleError($r), 600);

                    return null;
                }
                $s = ['session' => $r->json('session'), 'until' => (int) ($r->json('expiry') ?: time() + 86400 * 10)];
                Cache::put('leadmap:gtiles', $s, now()->addDays(12));
                Cache::forget('leadmap:gtiles-error');
            } catch (\Throwable $e) {
                Cache::put('leadmap:gtiles-error', 'Could not reach Google: '.$e->getMessage(), 600);

                return null;
            }
        }

        return ['name' => 'Google', 'url' => 'https://tile.googleapis.com/v1/2dtiles/{z}/{x}/{y}?session='.urlencode($s['session']).'&key='.urlencode($key), 'attr' => 'Map data &copy; Google', 'max' => 21, 'google' => true];
    }

    public static function googleError($res): string
    {
        $msg = (string) ($res->json('error.message') ?? '');
        if (stripos($msg, 'not been used') !== false || stripos($msg, 'disabled') !== false || stripos($msg, 'not enabled') !== false) {
            return 'Google says this API is not switched on for your key. In Google Cloud → APIs & Services → Library, enable Map Tiles API, Places API (New) and Geocoding API.';
        }
        if (stripos($msg, 'billing') !== false) {
            return 'Google needs a billing account on this project before maps work (Google Cloud → Billing).';
        }
        if ($res->status() === 400 || $res->status() === 403) {
            return 'Google did not accept the key'.($msg ? ': '.$msg : '.').' Check the key in Settings → AI → Maps.';
        }

        return 'Google maps answered with an error ('.$res->status().').';
    }

    public static function googleReady(): bool
    {
        return self::googleKey() !== '' && \App\Pilot\Settings::get('map_google_places', '1') === '1';
    }

    /**
     * Google Maps gives at most 60 results per search. For more, the area is cut into smaller squares and each is searched,
     * until $max businesses are found (duplicates removed).
     */
    public static function googlePlacesMany(string $what, string $where, array $box, int $max, ?callable $progress = null): array
    {
        $max = max(20, min(300, $max));
        if ($max <= 60) {
            return self::googlePlaces($what, $where, $box, $max);
        }
        [$s, $n, $w, $e] = $box;
        $cells = $max <= 120 ? 2 : ($max <= 240 ? 3 : 4);
        $out = [];
        $seen = [];
        // centre squares first: that is where most shops are
        $order = [];
        for ($i = 0; $i < $cells; $i++) {
            for ($j = 0; $j < $cells; $j++) {
                $order[] = [$i, $j, abs($i - ($cells - 1) / 2) + abs($j - ($cells - 1) / 2)];
            }
        }
        usort($order, fn ($a, $b) => $a[2] <=> $b[2]);
        foreach ($order as $k => [$i, $j]) {
            $dLat = ($n - $s) / $cells;
            $dLon = ($e - $w) / $cells;
            $cell = [$s + $i * $dLat, $s + ($i + 1) * $dLat, $w + $j * $dLon, $w + ($j + 1) * $dLon];
            try {
                foreach (self::googlePlaces($what, $where, $cell, 60) as $pl) {
                    $id = $pl['source_url'] ?: ($pl['company'].$pl['lat']);
                    if (! isset($seen[$id])) {
                        $seen[$id] = true;
                        $out[] = $pl;
                    }
                }
            } catch (\Throwable $ex) {
                if (! $out) {
                    throw $ex;
                }
            }
            if ($progress) {
                $progress($out, $k + 1, count($order));
            }
            if (count($out) >= $max) {
                break;
            }
        }

        return array_slice($out, 0, $max);
    }

    /** Businesses on Google Maps inside the box: name, phone, address, rating and the exact pin. Up to 60. */
    public static function googlePlaces(string $what, string $where, array $box, int $max = 60): array
    {
        $key = self::googleKey();
        [$s, $n, $w, $e] = $box;
        $cache = 'leadmap:gplaces:'.md5(mb_strtolower($what.'|'.$where).json_encode($box));

        return Cache::remember($cache, now()->addHours(12), function () use ($key, $what, $where, $s, $n, $w, $e, $max) {
            $fields = 'places.id,places.displayName,places.formattedAddress,places.location,places.nationalPhoneNumber,places.internationalPhoneNumber,places.websiteUri,places.primaryTypeDisplayName,places.rating,places.userRatingCount,places.googleMapsUri,places.businessStatus,nextPageToken';
            $body = ['textQuery' => trim($what.($where !== '' ? ' in '.$where : '')), 'languageCode' => 'en', 'regionCode' => 'IN', 'pageSize' => 20,
                'locationRestriction' => ['rectangle' => ['low' => ['latitude' => $s, 'longitude' => $w], 'high' => ['latitude' => $n, 'longitude' => $e]]]];
            $out = [];
            $token = null;
            for ($page = 0; $page < 3 && count($out) < $max; $page++) {
                $res = Http::withHeaders(['X-Goog-Api-Key' => $key, 'X-Goog-FieldMask' => $fields])->timeout(20)
                    ->post('https://places.googleapis.com/v1/places:searchText', $token ? $body + ['pageToken' => $token] : $body);
                if (! $res->ok()) {
                    if (! $out) {
                        throw new \RuntimeException(self::googleError($res));
                    }
                    break;
                }
                foreach ((array) $res->json('places') as $pl) {
                    if (($pl['businessStatus'] ?? 'OPERATIONAL') === 'CLOSED_PERMANENTLY' || empty($pl['location'])) {
                        continue;
                    }
                    $out[] = ['company' => $pl['displayName']['text'] ?? 'Business', 'phone' => $pl['internationalPhoneNumber'] ?? $pl['nationalPhoneNumber'] ?? '',
                        'address' => $pl['formattedAddress'] ?? '', 'website' => $pl['websiteUri'] ?? '', 'category' => $pl['primaryTypeDisplayName']['text'] ?? '',
                        'lat' => (float) $pl['location']['latitude'], 'lon' => (float) $pl['location']['longitude'], 'rating' => $pl['rating'] ?? null, 'reviews' => $pl['userRatingCount'] ?? null,
                        'source' => 'google', 'source_url' => $pl['googleMapsUri'] ?? '', 'exact' => true];
                }
                $token = $res->json('nextPageToken');
                if (! $token) {
                    break;
                }
                usleep(1500000); // Google needs a moment before the next page is ready
            }

            return array_slice($out, 0, $max);
        });
    }

    /** With a Google key, addresses are placed with Google's geocoder (more exact in Indian cities). */
    private static function googleGeocode(string $address, array $box): ?array
    {
        [$s, $n, $w, $e] = $box;
        $r = Http::timeout(10)->get('https://maps.googleapis.com/maps/api/geocode/json', ['address' => $address, 'bounds' => "{$s},{$w}|{$n},{$e}", 'region' => 'in', 'key' => self::googleKey()]);
        $hit = $r->ok() ? ($r->json('results')[0] ?? null) : null;
        if (! $hit) {
            return null;
        }
        $loc = $hit['geometry']['location'];

        return ['lat' => (float) $loc['lat'], 'lon' => (float) $loc['lng'], 'exact' => in_array($hit['geometry']['location_type'] ?? '', ['ROOFTOP', 'RANGE_INTERPOLATED'], true)];
    }

    public static function aiReady(): bool
    {
        return LlmClient::provider() !== 'local' && LlmClient::canSearch();
    }
}
