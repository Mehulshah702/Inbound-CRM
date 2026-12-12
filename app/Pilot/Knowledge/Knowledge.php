<?php

namespace App\Pilot\Knowledge;

use App\Models\KbArticle;
use App\Models\KbChunk;
use App\Models\KbSource;
use Illuminate\Support\Facades\Http;

/**
 * The knowledge base: indexes Q&A answers, notes, files and websites into passages, finds the passages that
 * matter for a customer's message, and gives them to the AI. Websites are read a few pages per engine round.
 */
class Knowledge
{
    public const CATEGORIES = [
        'process' => 'Company process', 'faq' => 'Customer question', 'objection' => 'Objection', 'policy' => 'Policy', 'pricing' => 'Pricing and offers',
        'shipping' => 'Delivery and shipping', 'returns' => 'Returns and refunds', 'product' => 'Product information',
        'script' => 'Sales script', 'tone' => 'Brand voice and tone', 'escalation' => 'When to call a person', 'company' => 'About the company',
        'other' => 'Other',
    ];

    public const MAX_UPLOAD_MB = 25;

    private const CHUNK = 1100;

    private const STOP = ['the', 'and', 'for', 'you', 'your', 'are', 'was', 'what', 'how', 'can', 'does', 'did', 'this', 'that', 'with', 'from', 'have', 'has',
        'will', 'would', 'please', 'tell', 'about', 'any', 'there', 'their', 'them', 'they', 'our', 'out', 'get', 'give', 'want', 'need', 'know', 'all', 'but',
        'not', 'its', 'too', 'very', 'just', 'like', 'also', 'into', 'when', 'where', 'which', 'who', 'why', 'is', 'am', 'be', 'to', 'of', 'in', 'on', 'it', 'me',
        'my', 'we', 'us', 'an', 'or', 'if', 'do', 'so', 'hi', 'hello', 'ok', 'okay', 'sir', 'madam', 'kya', 'hai', 'hain', 'aur', 'ka', 'ki', 'ke', 'ko', 'se',
        'mein', 'main', 'mujhe', 'aap', 'apna', 'kaise', 'kitna', 'nahi', 'bhi', 'hoga', 'ji', 'ha', 'haan', 'na', 'ye', 'yeh', 'wo', 'woh'];

    // ── indexing ────────────────────────────────────────────────────────────

    /** Splits text into passages of about CHUNK characters, at paragraph and sentence ends, keeping the current heading. */
    public static function split(string $text): array
    {
        $chunks = [];
        $heading = '';
        $buf = '';
        $flush = function () use (&$chunks, &$buf, &$heading) {
            $b = trim($buf);
            if (mb_strlen($b) >= 2) {
                $chunks[] = ['heading' => $heading, 'text' => $b];
            }
            $buf = '';
        };
        foreach (preg_split("/\n+/u", $text) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '## ')) {
                if (mb_strlen($buf) > 200) {
                    $flush();
                }
                $heading = mb_substr(trim(substr($line, 3)), 0, 200);
                $buf .= ($buf !== '' ? "\n" : '').$line;

                continue;
            }
            if (mb_strlen($line) > self::CHUNK) {
                $flush();
                $sentences = preg_split('/(?<=[.!?।])\s+/u', $line);
                foreach ($sentences as $s) {
                    if (mb_strlen($buf) + mb_strlen($s) > self::CHUNK && $buf !== '') {
                        $flush();
                    }
                    $buf .= ($buf !== '' ? ' ' : '').mb_substr($s, 0, self::CHUNK * 2);
                }

                continue;
            }
            if (mb_strlen($buf) + mb_strlen($line) > self::CHUNK) {
                $flush();
            }
            $buf .= ($buf !== '' ? "\n" : '').$line;
        }
        $flush();

        return $chunks;
    }

    public static function norm(string $t): string
    {
        $t = mb_strtolower($t);
        $t = preg_replace('/[^\p{L}\p{N}₹%]+/u', ' ', $t) ?? '';

        return ' '.trim(preg_replace('/\s+/u', ' ', $t) ?? '').' ';
    }

    /** Stores one source's text as passages (replacing older ones). */
    public static function indexText(KbSource $source, string $text, ?string $url = null, ?string $pageTitle = null, bool $append = false): int
    {
        if (! $append) {
            KbChunk::where('source_id', $source->id)->delete();
        }
        $pos = $append ? (int) KbChunk::where('source_id', $source->id)->max('position') + 1 : 0;
        $rows = [];
        foreach (self::split($text) as $c) {
            $title = trim(($pageTitle ?: $source->title).($c['heading'] && $c['heading'] !== $pageTitle ? ' › '.$c['heading'] : ''));
            $rows[] = [
                'source_id' => $source->id, 'title' => mb_substr($title, 0, 300), 'url' => $url ? mb_substr($url, 0, 1000) : null,
                'content' => $c['text'], 'search' => self::norm($title.' '.$c['text']), 'position' => $pos++, 'chars' => mb_strlen($c['text']),
                'active' => (bool) ($source->is_active ?? true),
            ];
        }
        foreach (array_chunk($rows, 200) as $part) {
            KbChunk::insert($part);
        }

        return count($rows);
    }

    public static function indexArticle(KbArticle $a): void
    {
        KbChunk::where('article_id', $a->id)->delete();
        KbChunk::create([
            'article_id' => $a->id, 'title' => mb_substr($a->question, 0, 300), 'content' => $a->answer,
            'search' => self::norm($a->question.' '.$a->keywords.' '.$a->question.' '.$a->answer), 'position' => 0, 'chars' => mb_strlen($a->answer),
            'active' => (bool) ($a->is_active ?? true),
        ]);
    }

    public static function refreshStats(KbSource $s): void
    {
        $s->update(['chars' => (int) KbChunk::where('source_id', $s->id)->sum('chars')]);
    }

    /** Reads an uploaded file (or re-reads it). */
    public static function readFile(KbSource $s): void
    {
        $path = $s->filePath();
        if (! $path || ! is_file($path)) {
            $s->update(['status' => 'failed', 'error' => 'The file is missing. Upload it again.']);

            return;
        }
        $ext = strtolower(pathinfo((string) $s->file_name, PATHINFO_EXTENSION));
        if (in_array($ext, array_merge(Extractor::IMAGES, Extractor::MEDIA), true)) {
            KbChunk::where('source_id', $s->id)->delete();
            if (trim((string) $s->description) !== '') {   // the description makes a picture findable
                self::indexText($s, $s->description);
            }
            $s->update(['status' => 'ready', 'error' => null, 'synced_at' => now()]);
            self::refreshStats($s);

            return;
        }
        @set_time_limit(180);
        try {
            $r = Extractor::file($path, (string) $s->file_name);
            $text = $r['text'];
            if (trim((string) $s->description) !== '') {
                $text = trim($s->description)."\n\n".$text;
            }
            $n = self::indexText($s, $text);
            $s->update(['status' => $n ? 'ready' : 'failed', 'error' => $n ? null : 'No text found in this file.', 'pages' => $r['pages'], 'synced_at' => now()]);
            self::refreshStats($s);
        } catch (\RuntimeException $e) {
            $s->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 480)]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[Pilot] knowledge file failed: '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine());
            $s->update(['status' => 'failed', 'error' => $e instanceof \Illuminate\Database\QueryException
                ? 'Could not save what was read. Try "Read again".'
                : 'Could not read this file. If it is a PDF, it may be protected or damaged: save it again as PDF and upload it.']);
        }
    }

    public static function readNote(KbSource $s): void
    {
        self::indexText($s, Extractor::clean((string) $s->body));
        $s->update(['status' => 'ready', 'error' => null, 'synced_at' => now()]);
        self::refreshStats($s);
    }

    public static function setActive(KbSource|KbArticle $item, bool $on): void
    {
        $item->update(['is_active' => $on]);
        KbChunk::where($item instanceof KbSource ? 'source_id' : 'article_id', $item->id)->update(['active' => $on]);
    }

    // ── websites ────────────────────────────────────────────────────────────

    public static function startWebsite(KbSource $s): void
    {
        $url = self::cleanUrl((string) $s->url);
        $host = self::host($url);
        $meta = ['queue' => [$url], 'seen' => [$url => 1], 'hashes' => [], 'max' => (int) (($s->meta['max'] ?? 0) ?: 30), 'done' => 0, 'failed' => 0, 'host' => $host];
        KbChunk::where('source_id', $s->id)->delete();
        $s->update(['url' => $url, 'status' => 'queued', 'error' => null, 'pages' => 0, 'chars' => 0, 'meta' => $meta]);
    }

    /** One step of reading websites; called by the engine every round. Returns pages read. */
    public static function work(int $budgetSeconds = 15): int
    {
        $start = microtime(true);
        $read = 0;
        // Files waiting to be read (big uploads), and any whose reading was cut off (Pilot closed meanwhile).
        $file = KbSource::where('type', 'file')->where(fn ($q) => $q->where('status', 'queued')
            ->orWhere(fn ($q) => $q->where('status', 'reading')->where('updated_at', '<', now()->subMinutes(10))))
            ->orderBy('updated_at')->first();
        if ($file) {
            $meta = $file->meta ?? [];
            $meta['attempts'] = ($meta['attempts'] ?? 0) + 1;
            if ($meta['attempts'] > 2) {
                // Tried twice and it never finished (too big for this computer's memory): stop retrying.
                $file->update(['status' => 'failed', 'meta' => $meta, 'error' => 'This file is too big or complex to read on this computer. Split it into smaller PDFs (or print it to a new PDF) and upload again.']);
            } else {
                $file->update(['status' => 'reading', 'meta' => $meta]);
                self::readFile($file);
                $file->refresh();
                if ($file->status !== 'reading') {
                    $file->update(['meta' => array_diff_key($file->meta ?? [], ['attempts' => 1])]);
                }
                $read++;
            }
        }
        foreach (KbSource::where('type', 'website')->whereIn('status', ['queued', 'reading'])->orderBy('updated_at')->limit(3)->get() as $s) {
            while (microtime(true) - $start < $budgetSeconds) {
                $more = self::crawlOne($s);
                $read++;
                if (! $more) {
                    break;
                }
            }
        }

        return $read;
    }

    /** Reads the next page of a website. Returns false when the site is finished. */
    public static function crawlOne(KbSource $s): bool
    {
        $m = $s->meta ?? [];
        if (($m['done'] ?? 0) === 0 && empty($m['sitemap'])) {
            $m['sitemap'] = 1;
            foreach (self::sitemapUrls($s->url, $m['host'] ?? '') as $u) {
                if (! isset($m['seen'][$u]) && count($m['queue']) < 300) {
                    $m['seen'][$u] = 1;
                    $m['queue'][] = $u;
                }
            }
        }
        $url = array_shift($m['queue']);
        if (! $url || ($m['done'] ?? 0) >= ($m['max'] ?? 30)) {
            $ok = ($m['done'] ?? 0) > 0;
            $s->update(['meta' => array_merge($m, ['queue' => []]), 'status' => $ok ? 'ready' : 'failed', 'synced_at' => now(),
                'error' => $ok ? null : ($m['last_error'] ?? 'No readable pages found at this address.')]);
            self::refreshStats($s);

            return false;
        }
        $s->status = 'reading';
        try {
            $res = Http::withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; PilotBusinessSuite/1.0; reading our own website for customer support)', 'Accept' => 'text/html,application/pdf;q=0.9,*/*;q=0.5'])
                ->timeout(20)->connectTimeout(8)->withOptions(['allow_redirects' => ['max' => 5]])->get($url);
            if (! $res->successful()) {
                throw new \RuntimeException("{$url} answered with error {$res->status()}");
            }
            $type = strtolower((string) $res->header('Content-Type'));
            if (str_contains($type, 'pdf')) {
                $tmp = tempnam(sys_get_temp_dir(), 'kbpdf');
                file_put_contents($tmp, $res->body());
                try {
                    $text = Extractor::pdf($tmp)['text'];
                } finally {
                    @unlink($tmp);
                }
                self::indexText($s, $text, $url, basename(parse_url($url, PHP_URL_PATH) ?: 'PDF'), true);
                $m['done']++;
            } elseif (str_contains($type, 'html') || $type === '') {
                $page = Extractor::htmlToText($res->body(), $url);
                // Drop paragraphs already seen on other pages (menus, footers repeated on every page).
                $keep = [];
                foreach (preg_split("/\n/u", $page['text']) as $line) {
                    $h = substr(md5(mb_strtolower(trim($line))), 0, 12);
                    if (mb_strlen(trim($line)) > 25 && isset($m['hashes'][$h])) {
                        continue;
                    }
                    if (mb_strlen(trim($line)) > 25 && count($m['hashes']) < 6000) {
                        $m['hashes'][$h] = 1;
                    }
                    $keep[] = $line;
                }
                $text = Extractor::clean(implode("\n", $keep));
                if (mb_strlen($text) > 40) {
                    self::indexText($s, $text, $url, $page['title'] ?: $url, true);
                }
                $m['done']++;
                foreach ($page['links'] as $href) {
                    $u = self::resolve($href, $url);
                    if ($u && self::host($u) === ($m['host'] ?? '') && ! isset($m['seen'][$u]) && count($m['seen']) < 1500 && self::worthReading($u)) {
                        $m['seen'][$u] = 1;
                        $m['queue'][] = $u;
                    }
                }
            }
        } catch (\Throwable $e) {
            $m['failed'] = ($m['failed'] ?? 0) + 1;
            $m['last_error'] = mb_substr($e->getMessage(), 0, 300);
        }
        $s->update(['meta' => $m, 'status' => 'reading', 'pages' => $m['done'] ?? 0]);

        return true;
    }

    private static function sitemapUrls(string $start, string $host): array
    {
        $p = parse_url($start);
        if (empty($p['host'])) {
            return [];
        }
        try {
            $res = Http::timeout(10)->get(($p['scheme'] ?? 'https').'://'.$p['host'].'/sitemap.xml');
            if (! $res->successful() || ! str_contains($res->body(), '<loc>')) {
                return [];
            }
            preg_match_all('#<loc>\s*([^<\s]+)\s*</loc>#i', $res->body(), $mm);
            $urls = [];
            foreach ($mm[1] as $u) {
                $u = self::cleanUrl(html_entity_decode($u));
                if (self::host($u) === $host && self::worthReading($u) && ! str_ends_with($u, '.xml')) {
                    $urls[] = $u;
                }
            }

            return array_slice(array_values(array_unique($urls)), 0, 200);
        } catch (\Throwable) {
            return [];
        }
    }

    public static function cleanUrl(string $u): string
    {
        $u = trim($u);
        if ($u !== '' && ! preg_match('#^https?://#i', $u)) {
            $u = 'https://'.$u;
        }
        $u = preg_replace('/#.*$/', '', $u);

        return rtrim($u, '?');
    }

    private static function host(string $u): string
    {
        return preg_replace('/^www\./', '', strtolower((string) parse_url($u, PHP_URL_HOST)));
    }

    private static function resolve(string $href, string $base): ?string
    {
        $href = trim(html_entity_decode($href));
        if ($href === '' || preg_match('#^(mailto|tel|javascript|whatsapp|sms|data):#i', $href) || str_starts_with($href, '#')) {
            return null;
        }
        if (preg_match('#^https?://#i', $href)) {
            return self::cleanUrl($href);
        }
        $b = parse_url($base);
        $origin = ($b['scheme'] ?? 'https').'://'.$b['host'].(isset($b['port']) ? ':'.$b['port'] : '');
        if (str_starts_with($href, '//')) {
            return self::cleanUrl(($b['scheme'] ?? 'https').':'.$href);
        }
        if (str_starts_with($href, '/')) {
            return self::cleanUrl($origin.$href);
        }
        $dir = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/');
        $path = $dir.$href;
        $parts = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '..') {
                array_pop($parts);
            } elseif ($seg !== '.') {
                $parts[] = $seg;
            }
        }

        return self::cleanUrl($origin.implode('/', $parts));
    }

    private static function worthReading(string $u): bool
    {
        $path = strtolower((string) parse_url($u, PHP_URL_PATH));
        if (preg_match('/\.(jpe?g|png|gif|webp|svg|ico|css|js|zip|rar|7z|mp4|mp3|avi|mov|woff2?|ttf|eot|exe|dmg|apk|xml|json|rss)$/', $path)) {
            return false;
        }
        if (preg_match('#/(wp-admin|wp-json|cart|checkout|my-account|login|signin|register|account|feed|tag|author)(/|$)#', $path)) {
            return false;
        }

        return substr_count((string) parse_url($u, PHP_URL_QUERY), '&') < 2;
    }

    // ── search ──────────────────────────────────────────────────────────────

    /** Words customers use for the same thing (also Hinglish). Matched at a lower weight. */
    private const SYNONYMS = [
        'office' => ['address', 'located', 'location', 'contact'], 'address' => ['located', 'location', 'office'], 'location' => ['address', 'located'],
        'where' => ['address', 'located'], 'kahan' => ['address', 'located'],
        'price' => ['rate', 'cost', 'mrp', 'rs'], 'rate' => ['price', 'cost', 'rs'], 'cost' => ['price', 'rate', 'rs'], 'kitna' => ['price', 'rate', 'rs'], 'kitne' => ['price', 'rate', 'rs'],
        'paisa' => ['price', 'rs'], 'charge' => ['price', 'fee', 'shipping'], 'discount' => ['offer', 'scheme'], 'offer' => ['discount', 'scheme'],
        'delivery' => ['shipping', 'courier', 'dispatch', 'deliver'], 'deliver' => ['delivery', 'shipping', 'courier'], 'shipping' => ['delivery', 'courier'],
        'kab' => ['delivery', 'days'], 'din' => ['days'], 'courier' => ['delivery', 'shipping', 'tracking'], 'track' => ['tracking', 'courier'],
        'return' => ['refund', 'replace', 'replacement'], 'refund' => ['return', 'money'], 'wapas' => ['return', 'refund'], 'replace' => ['replacement', 'return'],
        'cod' => ['cash', 'delivery'], 'cash' => ['cod'], 'upi' => ['payment', 'pay'], 'payment' => ['pay', 'upi', 'cod'],
        'dealer' => ['distributor', 'dealership', 'wholesale'], 'dealership' => ['dealer', 'distributor'], 'distributor' => ['dealer', 'dealership'], 'wholesale' => ['bulk', 'dealer'], 'bulk' => ['wholesale', 'dealer'],
        'phone' => ['call', 'contact', 'whatsapp', 'number'], 'number' => ['phone', 'contact'], 'contact' => ['phone', 'call', 'email', 'address'], 'call' => ['phone', 'contact'],
        'timing' => ['hours', 'open'], 'time' => ['hours', 'days'], 'open' => ['hours', 'timing'],
        'use' => ['dose', 'apply', 'usage', 'mix'], 'dose' => ['use', 'quantity', 'acre'], 'quantity' => ['dose', 'kg'], 'apply' => ['use', 'dose'],
        'warranty' => ['guarantee'], 'guarantee' => ['warranty'], 'safe' => ['safety', 'toxic'], 'company' => ['about', 'founded'], 'about' => ['company', 'founded'],
    ];

    /** Related words for a question's terms (not already in it). */
    public static function related(array $terms): array
    {
        $extra = [];
        foreach ($terms as $t) {
            foreach (self::SYNONYMS[$t] ?? [] as $s) {
                $s = mb_strlen($s) > 4 && preg_match('/^[a-z]+$/', $s) ? preg_replace('/(ing|ed|es|s)$/', '', $s) : $s;
                if (! in_array($s, $terms, true)) {
                    $extra[$s] = true;
                }
            }
        }

        return array_slice(array_keys($extra), 0, 12);
    }

    public static function terms(string $q): array
    {
        $out = [];
        foreach (explode(' ', trim(self::norm($q))) as $w) {
            if ($w === '' || in_array($w, self::STOP, true) || (mb_strlen($w) < 2) || (mb_strlen($w) < 3 && ! is_numeric($w))) {
                continue;
            }
            if (mb_strlen($w) > 4 && preg_match('/^[a-z]+$/', $w)) {      // simple English stemming
                $w = preg_replace('/(ies)$/', 'i', $w);
                $w = preg_replace('/(ing|ed|es|s)$/', '', $w);
            }
            $out[$w] = true;
        }

        return array_slice(array_keys($out), 0, 14);
    }

    /**
     * Most relevant passages for a question.
     *
     * @return array<int, array{id:int, title:string, content:string, snippet:string, score:float, url:?string, kind:string, source_id:?int, article_id:?int, source:string, category:string}>
     */
    public static function search(string $q, int $limit = 6, ?string $only = null): array
    {
        $direct = self::terms($q);
        if (! $direct) {
            return [];
        }
        $weights = array_fill_keys($direct, 1.0) + array_fill_keys(self::related($direct), 0.45);
        $terms = array_keys($weights);
        $query = KbChunk::where('active', true)->where(function ($w) use ($terms) {
            foreach ($terms as $t) {
                $w->orWhere('search', 'like', '% '.$t.'%');
            }
        });
        if ($only === 'answers') {
            $query->whereNotNull('article_id');
        }
        $cands = $query->limit(800)->get(['id', 'source_id', 'article_id', 'title', 'url', 'content', 'search', 'chars']);
        if ($cands->isEmpty()) {
            return [];
        }
        $total = max(1, KbChunk::where('active', true)->count());
        $avg = max(200, (float) $cands->avg('chars'));
        $df = [];
        foreach ($terms as $t) {
            $df[$t] = max(1, $cands->filter(fn ($c) => str_contains($c->search, ' '.$t))->count());
        }
        $qnorm = trim(self::norm($q));
        $scored = [];
        foreach ($cands as $c) {
            $score = 0.0;
            $hits = 0;
            $titleN = self::norm((string) $c->title);
            foreach ($terms as $t) {
                $tf = substr_count($c->search, ' '.$t);
                if (! $tf) {
                    continue;
                }
                $hits += $weights[$t] >= 1 ? 1 : 0;
                // A word found in nearly every passage (the product name in a one-brochure knowledge base) still
                // counts a little; without this floor such questions found nothing at all.
                $idf = max(0.3, log(1 + ($total - $df[$t] + 0.5) / ($df[$t] + 0.5)));
                $score += $weights[$t] * $idf * ($tf * 2.2) / ($tf + 1.2 * (0.25 + 0.75 * ($c->chars / $avg)));
                if (str_contains($titleN, ' '.$t)) {
                    $score += $weights[$t] * $idf * 0.9;
                }
            }
            $score *= 0.6 + 0.4 * ($hits / count($direct));              // reward matching more of the question
            if (mb_strlen($qnorm) > 8 && str_contains($c->search, ' '.$qnorm.' ')) {
                $score *= 1.5;
            }
            if ($c->article_id) {
                $score *= 1.25;                                           // written answers beat raw documents
            }
            $scored[] = [$score, $c];
        }
        usort($scored, fn ($a, $b) => $b[0] <=> $a[0]);
        $top = array_slice(array_filter($scored, fn ($s) => $s[0] > 0.15), 0, $limit);

        $sources = KbSource::whereIn('id', collect($top)->pluck('1.source_id')->filter()->unique())->get()->keyBy('id');
        $articles = KbArticle::whereIn('id', collect($top)->pluck('1.article_id')->filter()->unique())->get()->keyBy('id');

        return array_map(function ($s) use ($terms, $sources, $articles) {
            [$score, $c] = $s;
            $src = $c->source_id ? $sources[$c->source_id] ?? null : null;
            $art = $c->article_id ? $articles[$c->article_id] ?? null : null;

            return [
                'id' => $c->id, 'title' => (string) $c->title, 'content' => $c->content, 'snippet' => self::snippet($c->content, $terms),
                'score' => round($score, 2), 'url' => $c->url, 'source_id' => $c->source_id, 'article_id' => $c->article_id,
                'kind' => $art ? 'answer' : ($src->type ?? 'file'),
                'source' => $art ? 'Answer' : ($src?->title ?? ''),
                'category' => $art?->category ?? $src?->category ?? 'other',
            ];
        }, $top);
    }

    private static function snippet(string $text, array $terms, int $len = 260): string
    {
        $low = mb_strtolower($text);
        $at = PHP_INT_MAX;
        foreach ($terms as $t) {
            $p = mb_strpos($low, $t);
            if ($p !== false) {
                $at = min($at, $p);
            }
        }
        $from = $at === PHP_INT_MAX ? 0 : max(0, $at - 70);
        $s = mb_substr($text, $from, $len);

        return ($from > 0 ? '…' : '').trim(preg_replace('/\s+/u', ' ', $s)).(mb_strlen($text) > $from + $len ? '…' : '');
    }

    /** The single best written answer (used by the offline brain). */
    public static function bestAnswer(string $q): ?KbArticle
    {
        $hit = self::search($q, 1, 'answers')[0] ?? null;
        if (! $hit || $hit['score'] < 1.0) {
            return null;
        }
        $a = KbArticle::find($hit['article_id']);
        $a?->increment('used_count', 1, ['last_used_at' => now()]);

        return $a;
    }

    // ── for the AI ──────────────────────────────────────────────────────────

    /**
     * Knowledge to give the AI for a conversation: rules that always apply, plus the passages that match.
     * A small knowledge base is given in full.
     */
    public static function forPrompt(string $about, int $budget = 7000): string
    {
        $lines = [];
        $used = 0;
        $add = function (string $line) use (&$lines, &$used, $budget) {
            if ($used + mb_strlen($line) > $budget) {
                return false;
            }
            $lines[] = $line;
            $used += mb_strlen($line);

            return true;
        };

        // Company processes ("how we work"): every AI employee follows them, in chats, tasks and meetings.
        $process = [];
        $pUsed = 0;
        foreach (KbSource::where('is_active', true)->where('category', 'process')->where('status', 'ready')->orderBy('title')->limit(20)->get() as $p) {
            $text = $p->type === 'note' ? Extractor::clean((string) $p->body)
                : KbChunk::where('source_id', $p->id)->where('active', true)->orderBy('position')->pluck('content')->implode("\n");
            $text = mb_substr($text, 0, max(0, min(2500, 4500 - $pUsed)));
            if ($text === '') {
                break;
            }
            $process[] = "### {$p->title}\n{$text}";
            $pUsed += mb_strlen($text);
        }
        if ($process) {
            $add("HOW WE WORK (company processes: follow them in everything you do; tell customers only what helps them, not internal steps):\n".implode("\n\n", $process)."\n\nOTHER KNOWLEDGE:");
        }

        // Always: brand voice, escalation rules and anything marked "always use".
        foreach (KbArticle::where('is_active', true)->where(fn ($q) => $q->where('always_use', true)->orWhereIn('category', ['tone', 'escalation']))->limit(20)->get() as $a) {
            $add("- [{$a->category}] {$a->question}: ".mb_substr($a->answer, 0, 1500));
        }
        foreach (KbSource::where('is_active', true)->where('type', 'note')->where('category', '!=', 'process')->where(fn ($q) => $q->where('always_use', true)->orWhereIn('category', ['tone', 'escalation']))->limit(8)->get() as $n) {
            $add("- [{$n->category}] {$n->title}: ".mb_substr(Extractor::clean((string) $n->body), 0, 2000));
        }

        $totalChars = (int) KbChunk::where('active', true)->sum('chars');
        $hits = [];
        if ($totalChars > 0 && $totalChars <= $budget - $used) {
            // Small knowledge base: give it all.
            foreach (KbChunk::where('active', true)->orderBy('source_id')->orderBy('position')->get() as $c) {
                $hits[] = ['title' => $c->title, 'content' => $c->content, 'url' => $c->url, 'article_id' => $c->article_id, 'source_id' => $c->source_id];
            }
        } elseif (trim($about) !== '') {
            $hits = self::search($about, 8);
        }
        $seen = [];
        foreach ($hits as $h) {
            if (! $add('- '.($h['title'] ? $h['title'].': ' : '').mb_substr($h['content'], 0, 1600).(! empty($h['url']) ? " (from {$h['url']})" : ''))) {
                break;
            }
            if (! empty($h['article_id'])) {
                $seen['a'][$h['article_id']] = true;
            }
            if (! empty($h['source_id'])) {
                $seen['s'][$h['source_id']] = true;
            }
        }
        if (! empty($seen['a']) && trim($about) !== '') {
            KbArticle::whereIn('id', array_keys($seen['a']))->increment('used_count', 1, ['last_used_at' => now()]);
        }
        if (! empty($seen['s']) && trim($about) !== '') {
            KbSource::whereIn('id', array_keys($seen['s']))->increment('used_count', 1, ['last_used_at' => now()]);
        }

        return $lines ? implode("\n", $lines) : '(nothing in the knowledge base yet)';
    }

    /** Files the AI may send to customers. */
    public static function sendableFiles(): array
    {
        return KbSource::where('type', 'file')->where('is_active', true)->where('shareable', true)->orderBy('title')->limit(30)->get()
            ->map(fn ($f) => ['id' => $f->id, 'title' => $f->title, 'file' => $f->file_name, 'what' => mb_substr((string) $f->description, 0, 200)])->all();
    }

    public static function sendableList(): string
    {
        $files = self::sendableFiles();
        if (! $files) {
            return '';
        }

        return implode("\n", array_map(fn ($f) => "- file #{$f['id']}: {$f['title']} ({$f['file']})".($f['what'] ? " — {$f['what']}" : ''), $files));
    }
}
