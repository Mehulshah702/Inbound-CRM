<?php

namespace App\Pilot;

/**
 * The sales pipeline: the stages a lead moves through, edited on the Leads screen.
 *
 * Six stages are built in, because parts of Pilot rely on them (new chats start in "new", an order puts the lead
 * in "order_pending", payment makes it "won"). They can be renamed, recoloured and reordered, but not removed.
 * Companies add their own stages in between (keys "c_…"). Each stage has a "meaning" the AI reads, so it can
 * move leads into custom stages too. Won and Lost always stay at the end.
 */
class Pipeline
{
    public const SYSTEM = ['new', 'engaged', 'qualified', 'order_pending', 'won', 'lost'];
    public const CLOSED = ['won', 'lost'];
    public const COLORS = ['sky', 'indigo', 'violet', 'amber', 'orange', 'teal', 'mint', 'rose', 'gray'];

    public const DEFAULT = [
        ['key' => 'new', 'label' => 'New enquiry', 'color' => 'sky', 'meaning' => 'Wrote in for the first time; nothing is known yet.'],
        ['key' => 'engaged', 'label' => 'Talking', 'color' => 'indigo', 'meaning' => 'In conversation; we are finding out what they need.'],
        ['key' => 'qualified', 'label' => 'Interested', 'color' => 'violet', 'meaning' => 'Clear need for a product we sell, and asking about it seriously.'],
        ['key' => 'c_quoted', 'label' => 'Price shared', 'color' => 'amber', 'meaning' => 'We have shared prices or a quotation and are waiting for their decision.'],
        ['key' => 'order_pending', 'label' => 'Order pending', 'color' => 'orange', 'meaning' => 'Has agreed to buy; order or payment is being completed.'],
        ['key' => 'won', 'label' => 'Won', 'color' => 'mint', 'meaning' => 'Paid or confirmed the order.'],
        ['key' => 'lost', 'label' => 'Lost', 'color' => 'rose', 'meaning' => 'Not buying: said no, chose someone else, or stopped replying for good.'],
    ];

    private static ?array $cache = null;
    private static ?array $extra = null;

    public const MAIN = 'main';

    /**
     * The stages in board order, for one pipeline (the main sales pipeline when $pipe is empty).
     *
     * A company can run more than one pipeline (say "Dealers" next to "Farmers"). Every pipeline carries the six
     * built-in stages, so orders, payments and the AI work the same in each; only the custom stages differ.
     */
    public static function stages(?string $pipe = null): array
    {
        if ($pipe && $pipe !== self::MAIN) {
            foreach (self::extra() as $p) {
                if ($p['key'] === $pipe) {
                    return $p['stages'];
                }
            }
        }
        if (self::$cache !== null) {
            return self::$cache;
        }
        $saved = json_decode((string) Settings::get('pipeline', ''), true);

        return self::$cache = self::normalise(is_array($saved) && $saved ? $saved : self::DEFAULT);
    }

    /** The extra pipelines: [{key, name, stages}]. */
    public static function extra(): array
    {
        if (self::$extra !== null) {
            return self::$extra;
        }
        $out = [];
        foreach ((array) json_decode((string) Settings::get('pipelines', ''), true) as $p) {
            $key = (string) ($p['key'] ?? '');
            if (preg_match('/^p_[a-z0-9_]{1,20}$/', $key) && ! isset($out[$key])) {
                $out[$key] = ['key' => $key, 'name' => mb_substr(trim((string) ($p['name'] ?? '')) ?: 'Pipeline', 0, 40),
                    'stages' => self::normalise(is_array($p['stages'] ?? null) && $p['stages'] ? $p['stages'] : self::DEFAULT)];
            }
        }

        return self::$extra = array_values($out);
    }

    /** Every pipeline, main first: [{key, name, stages}]. */
    public static function all(): array
    {
        return array_merge([['key' => self::MAIN, 'name' => self::mainName(), 'stages' => self::stages()]], self::extra());
    }

    public static function mainName(): string
    {
        return (string) (Settings::get('pipeline_name', '') ?: 'Sales pipeline');
    }

    public static function has(?string $pipe): bool
    {
        return in_array($pipe ?: self::MAIN, array_column(self::all(), 'key'), true);
    }

    public static function name(?string $pipe): string
    {
        foreach (self::all() as $p) {
            if ($p['key'] === ($pipe ?: self::MAIN)) {
                return $p['name'];
            }
        }

        return self::mainName();
    }

    /** Save one pipeline: its name and stages. A new extra pipeline gets a key from its name. Returns the key. */
    public static function savePipeline(?string $pipe, string $name, array $stages): string
    {
        $name = mb_substr(trim($name), 0, 40);
        if (! $pipe || $pipe === self::MAIN) {
            self::save($stages);
            Settings::set('pipeline_name', $name ?: 'Sales pipeline');
            self::flush();

            return self::MAIN;
        }
        $list = array_map(fn ($p) => ['key' => $p['key'], 'name' => $p['name'], 'stages' => array_map(fn ($s) => array_diff_key($s, ['system' => 1]), $p['stages'])], self::extra());
        $keys = array_column($list, 'key');
        if ($pipe === 'new') {
            $base = 'p_'.(substr(preg_replace('/[^a-z0-9]+/', '_', strtolower(\Illuminate\Support\Str::ascii($name))), 0, 14) ?: 'list');
            $pipe = $base;
            for ($n = 2; in_array($pipe, $keys, true); $n++) {
                $pipe = $base.$n;
            }
            $list[] = ['key' => $pipe, 'name' => $name ?: 'Pipeline', 'stages' => []];
        }
        foreach ($list as &$p) {
            if ($p['key'] === $pipe) {
                $p['name'] = $name ?: $p['name'];
                $p['stages'] = array_map(fn ($s) => array_diff_key($s, ['system' => 1]), self::normalise($stages));
            }
        }
        unset($p);
        Settings::set('pipelines', json_encode(array_values($list), JSON_UNESCAPED_UNICODE));
        self::flush();

        return $pipe;
    }

    public static function deletePipeline(string $pipe): void
    {
        $list = array_values(array_filter(self::extra(), fn ($p) => $p['key'] !== $pipe));
        Settings::set('pipelines', json_encode(array_map(fn ($p) => ['key' => $p['key'], 'name' => $p['name'], 'stages' => array_map(fn ($s) => array_diff_key($s, ['system' => 1]), $p['stages'])], $list), JSON_UNESCAPED_UNICODE));
        self::flush();
    }

    /** Cleans a list from the editor (or settings): system stages always present, won/lost last, unique keys. */
    public static function normalise(array $list): array
    {
        $out = [];
        $defaults = array_column(self::DEFAULT, null, 'key');
        foreach ($list as $s) {
            $key = (string) ($s['key'] ?? '');
            if ($key === '' || isset($out[$key])) {
                continue;
            }
            if (! in_array($key, self::SYSTEM, true) && ! preg_match('/^c_[a-z0-9_]{1,16}$/', $key)) {
                continue;
            }
            $out[$key] = [
                'key' => $key,
                'label' => mb_substr(trim((string) ($s['label'] ?? '')) ?: ($defaults[$key]['label'] ?? ucfirst(str_replace(['c_', '_'], ['', ' '], $key))), 0, 40),
                'color' => in_array($s['color'] ?? '', self::COLORS, true) ? $s['color'] : ($defaults[$key]['color'] ?? 'gray'),
                'meaning' => mb_substr(trim((string) ($s['meaning'] ?? '')), 0, 200),
                'system' => in_array($key, self::SYSTEM, true),
            ];
        }
        foreach (self::SYSTEM as $key) {
            if (! isset($out[$key])) {
                $out[$key] = $defaults[$key] + ['system' => true];
            }
        }
        // Won and Lost close the pipeline, always last.
        $closed = [$out['won'], $out['lost']];
        unset($out['won'], $out['lost']);

        return array_values(array_merge(array_values($out), $closed));
    }

    public static function save(array $list): array
    {
        $clean = self::normalise($list);
        Settings::set('pipeline', json_encode(array_map(fn ($s) => array_diff_key($s, ['system' => 1]), $clean), JSON_UNESCAPED_UNICODE));
        self::$cache = null;

        return $clean;
    }

    public static function flush(): void
    {
        self::$cache = null;
        self::$extra = null;
    }

    /** key => label, in order. */
    public static function labels(?string $pipe = null): array
    {
        return array_column(self::stages($pipe), 'label', 'key');
    }

    /** Stage keys of one pipeline. */
    public static function keys(?string $pipe = null): array
    {
        return array_column(self::stages($pipe), 'key');
    }

    /** Stage keys of every pipeline (for AI tools and filters that don't know the pipeline). */
    public static function allKeys(): array
    {
        $keys = [];
        foreach (self::all() as $p) {
            $keys = array_merge($keys, array_column($p['stages'], 'key'));
        }

        return array_values(array_unique($keys));
    }

    public static function exists(?string $key, ?string $pipe = null): bool
    {
        return $key !== null && in_array($key, self::keys($pipe), true);
    }

    public static function label(?string $key, ?string $pipe = null): string
    {
        $l = self::labels($pipe)[$key] ?? null;
        if ($l === null) {
            foreach (self::extra() as $p) {
                $l ??= array_column($p['stages'], 'label', 'key')[$key] ?? null;
            }
        }

        return $l ?? ucfirst(str_replace('_', ' ', (string) $key));
    }

    public static function color(?string $key, ?string $pipe = null): string
    {
        foreach (self::stages($pipe) as $s) {
            if ($s['key'] === $key) {
                return $s['color'];
            }
        }

        return 'gray';
    }

    /** Stages the AI may move a lead to by itself (not "new", and never "won": that needs a real order or payment). */
    public static function aiKeys(?string $pipe = null): array
    {
        return array_values(array_diff(self::keys($pipe), ['new', 'won']));
    }

    /** One line per stage for AI prompts: "key = Label: meaning". */
    public static function forPrompt(?string $pipe = null): string
    {
        $lines = [];
        foreach (self::stages($pipe) as $s) {
            if (in_array($s['key'], self::aiKeys($pipe), true)) {
                $lines[] = $s['key'].' = '.$s['label'].($s['meaning'] ? ': '.$s['meaning'] : '');
            }
        }

        return implode("\n", $lines);
    }

    /** Where a lead goes when its stage is removed: the stage before it on the board. */
    public static function fallbackFor(string $removed, array $before): string
    {
        $keys = array_column($before, 'key');
        $i = array_search($removed, $keys, true);
        for ($j = ($i === false ? 0 : $i) - 1; $j >= 0; $j--) {
            if (! in_array($keys[$j], self::CLOSED, true)) {
                return $keys[$j];
            }
        }

        return 'engaged';
    }
}
