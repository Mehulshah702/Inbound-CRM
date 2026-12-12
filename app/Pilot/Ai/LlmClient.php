<?php

namespace App\Pilot\Ai;

use App\Pilot\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** One small client for Claude, OpenAI and Gemini. Pick the provider and paste the key in Settings. */
class LlmClient
{
    /** First choice per service. Checked against each provider's model list in November 2026. */
    public const DEFAULT_MODELS = [
        'anthropic' => 'claude-sonnet-5-5',
        'openai' => 'gpt-6-luna',
        'gemini' => 'gemini-3.8-flash',
    ];

    /** Model names get retired. If the first choice is refused and you did not pick a model yourself, these are tried next. */
    public const FALLBACK_MODELS = [
        'anthropic' => ['claude-haiku-5-5'],
        'openai' => ['gpt-6.1-terra', 'gpt-5.4-mini', 'gpt-5.4'],
        'gemini' => ['gemini-3.6-flash', 'gemini-3.5-flash-lite'],
    ];

    public static function provider(): string
    {
        $p = (string) Settings::get('ai_provider', 'local');

        return isset(self::DEFAULT_MODELS[$p]) && Settings::get('ai_api_key') ? $p : 'local';
    }

    /**
     * @param  array<int, array{role:string, content:string}>  $messages  roles: user | assistant
     */
    public function complete(string $system, array $messages, int $maxTokens = 900): string
    {
        $provider = self::provider();
        if ($provider === 'local') {
            throw new \RuntimeException('No AI provider configured');
        }
        $chosen = trim((string) Settings::get('ai_model'));
        $remembered = (string) Cache::get('pilot-ai-model-'.$provider, '');
        // A model typed by hand is tried first, but a wrong name must never stop the team: the automatic choices follow it.
        $models = array_values(array_unique(array_filter(array_merge([self::cleanModel($chosen)], self::candidates($provider, $remembered)))));
        $messages = $this->normalise($messages);
        // The service could not be reached a moment ago: answer at once instead of making every chat and page wait again.
        if ($down = Cache::get('pilot-ai-down')) {
            throw new \RuntimeException($down);
        }

        $last = null;
        foreach ($models as $model) {
            try {
                $text = $this->ask($provider, $model, $system, $messages, $maxTokens);
                Cache::forever('pilot-ai-model-'.$provider, $model);
                Cache::forget('pilot-ai-error');

                return $text;
            } catch (ConnectionException|\GuzzleHttp\Exception\TransferException $e) {
                $why = self::connectionHelp('the AI service', $e->getMessage());
                Cache::put('pilot-ai-error', $why, now()->addMinutes(30));
                Cache::put('pilot-ai-down', $why, now()->addSeconds(20));
                throw new \RuntimeException($why, 0, $e);
            } catch (RequestException $e) {
                $last = $e;
                // Only an unknown or retired model is worth retrying with another name.
                $body = strtolower((string) $e->response->body());
                $modelProblem = in_array($e->response->status(), [400, 404]) && str_contains($body, 'model');
                if (! $modelProblem) {
                    break;
                }
            }
        }

        $why = self::explain($last);
        Cache::put('pilot-ai-error', $why, now()->addMinutes(30));
        throw new \RuntimeException($why, 0, $last);
    }

    /** Tidies a model name typed by hand: "Models/Gemini 3.8 Flash " becomes "gemini-3.8-flash". Returns '' when it cannot be a model name. */
    public static function cleanModel(string $name): string
    {
        $name = strtolower(trim($name));
        $name = preg_replace('#^models/#', '', $name);
        $name = preg_replace('/\s+/', '-', $name);

        return preg_match('/^[a-z0-9][a-z0-9._:\-]{1,80}$/', $name) ? $name : '';
    }

    /** Models to try, best first: the one that worked last, the ones this key is really allowed to use, then our defaults. */
    public static function candidates(string $provider, string $remembered = ''): array
    {
        $mine = (array) Cache::get('pilot-ai-models-'.$provider, []);

        return array_values(array_unique(array_filter(array_merge([$remembered], array_slice($mine, 0, 3), [self::DEFAULT_MODELS[$provider]], self::FALLBACK_MODELS[$provider]))));
    }

    /**
     * Asks the service which models this key may use, and ranks the ones suited to chat (cheap and current first).
     * @return array{ok:bool, status:?int, detail:string, models:array<int,string>}
     */
    public static function listModels(?string $provider = null): array
    {
        $provider ??= (string) Settings::get('ai_provider');
        $key = (string) Settings::get('ai_api_key');
        try {
            $res = match ($provider) {
                'anthropic' => self::http(25)->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])->get('https://api.anthropic.com/v1/models', ['limit' => 100]),
                'openai' => self::http(25)->withToken($key)->get('https://api.openai.com/v1/models'),
                default => self::http(25)->withHeaders(['x-goog-api-key' => $key])->get('https://generativelanguage.googleapis.com/v1beta/models', ['pageSize' => 200]),
            };
        } catch (\Throwable $e) { // no connection, a proxy or firewall in the way, a certificate problem…
            return ['ok' => false, 'status' => null, 'detail' => mb_substr($e->getMessage(), 0, 200), 'models' => []];
        }
        if (! $res->successful()) {
            return ['ok' => false, 'status' => $res->status(), 'detail' => mb_substr((string) ($res->json('error.message') ?? $res->body()), 0, 220), 'models' => []];
        }

        $ids = $provider === 'gemini'
            ? collect($res->json('models'))->filter(fn ($m) => in_array('generateContent', (array) ($m['supportedGenerationMethods'] ?? [])))->map(fn ($m) => str_replace('models/', '', (string) $m['name']))->all()
            : collect($res->json('data'))->pluck('id')->all();
        $ranked = self::rank($provider, array_values(array_filter($ids)));
        Cache::put('pilot-ai-models-'.$provider, $ranked, now()->addDay());

        return ['ok' => true, 'status' => 200, 'detail' => count($ids).' models available to this key', 'models' => $ranked];
    }

    /** Keeps general chat models and puts the newest economical one first. */
    /**
     * Every call to an AI service goes through here. It gives up connecting after 10 seconds (a blocked network
     * or firewall must not freeze Pilot) and, inside a page request, never waits longer than the page may run:
     * long work belongs to the office engine, which runs in the background.
     */
    private static function http(int $seconds): \Illuminate\Http\Client\PendingRequest
    {
        $web = PHP_SAPI !== 'cli';
        if ($web) {
            $seconds = min($seconds, 75);
            @set_time_limit(max(90, $seconds + 20));
        }

        return Http::connectTimeout(15)->timeout($seconds);
    }

    /** Plain advice for a failed connection, by its cause. */
    public static function connectionHelp(string $name, string $detail): string
    {
        $d = strtolower($detail);
        $short = ' ['.mb_substr($detail, 0, 140).']';
        if (preg_match('/curl error (60|77|35|51|58)\b|ssl certificate|certificate file|unable to get local issuer/', $d)) {
            return "Pilot could not check $name's security certificate. Usually antivirus or a company network is inspecting secure connections, or Pilot's certificate file is missing. Allow Pilot in the antivirus (or update Pilot) and test again.".$short;
        }
        if (preg_match('/curl error 6\b|could not resolve host/', $d)) {
            return "This computer could not find $name on the internet (no internet, or the network blocks it). Check the connection and test again.".$short;
        }
        if (preg_match('/curl error 28\b|timed out|timeout/', $d)) {
            return "$name did not answer in time. The internet may be slow, or a firewall, VPN or proxy is holding the connection. Pilot keeps working without AI meanwhile.".$short;
        }

        return "This computer could not connect to $name. Check the internet connection, VPN or firewall.".$short;
    }

    private static function rank(string $provider, array $ids): array
    {
        $skip = '/audio|realtime|image|tts|transcribe|embed|moderation|search-api|codex|whisper|dall|sora|live|vision-only|rosalind|cyber|computer|guard|aqa|robotics|learnlm|gemma|imagen|veo|banana|lyria|omni/i';
        $pattern = ['anthropic' => '/^claude-/', 'openai' => '/^(gpt-|o\d)/', 'gemini' => '/^gemini-/'][$provider];
        $ids = array_values(array_filter($ids, fn ($id) => preg_match($pattern, $id) && ! preg_match($skip, $id) && ! preg_match('/-\d{4}-\d{2}-\d{2}$|-\d{8}$|preview|exp/', $id)));
        $version = fn ($id) => preg_match('/(\d+(?:[.-]\d+)?)/', $id, $m) ? (float) str_replace('-', '.', $m[1]) : 0.0;
        // Economical tiers first (they are plenty for WhatsApp chats), then by how new the model is.
        $tier = fn ($id) => match (true) {
            (bool) preg_match('/luna|terra|mini|flash(?!-lite)|sonnet/i', $id) => 0,
            (bool) preg_match('/nano|lite|haiku/i', $id) => 1,
            default => 2,
        };
        usort($ids, fn ($x, $y) => [$tier($x), -$version($x)] <=> [$tier($y), -$version($y)]);
        $own = array_values(array_intersect(array_merge([self::DEFAULT_MODELS[$provider]], self::FALLBACK_MODELS[$provider]), $ids));

        return array_slice(array_values(array_unique(array_merge($own, $ids))), 0, 8);
    }

    /**
     * Step-by-step check for the Settings screen: can we reach the service, is the key accepted, which model, does it answer.
     * @return array{ok:bool, steps:array<int,array{ok:bool,label:string,detail:string}>}
     */
    public function diagnose(): array
    {
        Cache::forget('pilot-ai-down'); // a test always tries for real
        $provider = (string) Settings::get('ai_provider');
        $name = ['anthropic' => 'Claude', 'openai' => 'OpenAI', 'gemini' => 'Gemini'][$provider] ?? $provider;
        $steps = [];
        $list = self::listModels($provider);
        if ($list['status'] === null) {
            $steps[] = ['ok' => false, 'label' => "Reach $name", 'detail' => self::connectionHelp($name, (string) $list['detail'])];

            return ['ok' => false, 'steps' => $steps];
        }
        $steps[] = ['ok' => true, 'label' => "Reach $name", 'detail' => 'Connected.'];
        if (! $list['ok']) {
            $why = in_array($list['status'], [400, 401, 403]) ? 'The key was refused. Copy it again from the '.$name.' developer site (the whole key, nothing extra), and make sure the service chosen above matches the key.' : 'The service answered with an error ('.$list['status'].').';
            $steps[] = ['ok' => false, 'label' => 'Key accepted', 'detail' => $why.' ['.$list['detail'].']'];

            return ['ok' => false, 'steps' => $steps];
        }
        $steps[] = ['ok' => true, 'label' => 'Key accepted', 'detail' => ucfirst($list['detail']).'.'];

        $typed = trim((string) Settings::get('ai_model'));
        $chosen = self::cleanModel($typed);
        if ($typed !== '' && $chosen === '') {
            $steps[] = ['ok' => true, 'label' => 'Model', 'detail' => '"'.mb_substr($typed, 0, 40).'" in "Model name" is not a valid model name, so Pilot ignores it and chooses one itself: '.($list['models'][0] ?? 'none found').'. Clear that box to remove this note.'];
        } elseif ($chosen !== '' && $list['models'] && ! in_array($chosen, $list['models'], true)) {
            $steps[] = ['ok' => true, 'label' => 'Model', 'detail' => 'You typed "'.$chosen.'". It is not in the usual chat models for this key ('.implode(', ', array_slice($list['models'], 0, 4)).'). If the next step fails, clear "Model name".'];
        } else {
            $steps[] = ['ok' => (bool) $list['models'] || $chosen !== '', 'label' => 'Model', 'detail' => $chosen !== '' ? 'Using the one you typed: '.$chosen : ($list['models'] ? 'Pilot will use: '.$list['models'][0].' (others it can fall back to: '.(implode(', ', array_slice($list['models'], 1, 3)) ?: 'none').')' : 'No chat model was found for this key.')];
        }

        try {
            $reply = $this->complete('You are a connection test. Reply with exactly: OK', [['role' => 'user', 'content' => 'ping']], 20);
            $steps[] = ['ok' => true, 'label' => 'Test reply', 'detail' => 'Answered "'.mb_substr(trim($reply), 0, 30).'" using '.Cache::get('pilot-ai-model-'.$provider).'.'];

            return ['ok' => true, 'steps' => $steps];
        } catch (\Throwable $e) {
            $steps[] = ['ok' => false, 'label' => 'Test reply', 'detail' => mb_substr($e->getMessage(), 0, 300)];

            return ['ok' => false, 'steps' => $steps];
        }
    }

    /** Can the connected AI service search the live web? Claude, OpenAI and Gemini each have their own web search. */
    public static function canSearch(): bool
    {
        return in_array(self::provider(), ['anthropic', 'openai', 'gemini'], true);
    }

    /**
     * Research with live web search where the service offers it.
     * @return array{text:string, sources:array<int,array{title:string,url:string}>, web:bool}
     */
    public function research(string $system, string $prompt, int $maxTokens = 4000): array
    {
        $provider = self::provider();
        if ($provider === 'local') {
            throw new \RuntimeException('No AI provider configured');
        }
        if (! self::canSearch()) {
            return ['text' => $this->complete($system, [['role' => 'user', 'content' => $prompt]], $maxTokens), 'sources' => [], 'web' => false];
        }
        $chosen = trim((string) Settings::get('ai_model'));
        $remembered = (string) Cache::get('pilot-ai-model-'.$provider, '');
        // A model typed by hand is tried first, but a wrong name must never stop the team: the automatic choices follow it.
        $models = array_values(array_unique(array_filter(array_merge([self::cleanModel($chosen)], self::candidates($provider, $remembered)))));
        $key = (string) Settings::get('ai_api_key');
        $last = null;

        foreach ($models as $model) {
            try {
                $out = match ($provider) {
                    'anthropic' => $this->claudeSearch($key, $model, $system, $prompt, $maxTokens),
                    'openai' => $this->openai($key, $model, $system, [['role' => 'user', 'content' => $prompt]], $maxTokens, true),
                    default => $this->geminiSearch($key, $model, $system, $prompt, $maxTokens),
                };
                Cache::forever('pilot-ai-model-'.$provider, $model);
                Cache::forget('pilot-ai-error');

                return $out;
            } catch (ConnectionException|\GuzzleHttp\Exception\TransferException $e) {
                throw new \RuntimeException('Could not reach the AI service. Check the internet connection.', 0, $e);
            } catch (RequestException $e) {
                $last = $e;
                $body = strtolower((string) $e->response->body());
                if (! (in_array($e->response->status(), [400, 404]) && str_contains($body, 'model') && ! str_contains($body, 'web_search'))) {
                    break;
                }
            }
        }
        $why = self::explain($last);
        Cache::put('pilot-ai-error', $why, now()->addMinutes(30));
        throw new \RuntimeException($why, 0, $last);
    }

    private function claudeSearch(string $key, string $model, string $system, string $prompt, int $maxTokens): array
    {
        $messages = [['role' => 'user', 'content' => $prompt]];
        $blocks = [];
        for ($round = 0; $round < 4; $round++) { // a long search can pause; send it back to continue
            $res = self::http(240)->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])->post('https://api.anthropic.com/v1/messages', [
                'model' => $model, 'max_tokens' => $maxTokens, 'system' => $system, 'messages' => $messages,
                'tools' => [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 8, 'user_location' => ['type' => 'approximate', 'country' => 'IN', 'timezone' => 'Asia/Kolkata']]],
            ])->throw();
            $content = (array) $res->json('content');
            $blocks = array_merge($blocks, $content);
            if ($res->json('stop_reason') !== 'pause_turn') {
                break;
            }
            $messages[] = ['role' => 'assistant', 'content' => $content];
        }

        $sources = [];
        $lastResult = -1;
        foreach ($blocks as $i => $b) {
            if (($b['type'] ?? '') === 'web_search_tool_result') {
                $lastResult = $i;
                foreach ((array) ($b['content'] ?? []) as $r) {
                    if (is_array($r) && ! empty($r['url'])) {
                        $sources[$r['url']] = ['title' => (string) ($r['title'] ?? $r['url']), 'url' => $r['url']];
                    }
                }
            }
        }
        // The answer is the text written after the last search; earlier text is "I will search for…" narration.
        $text = '';
        $cited = [];
        foreach ($blocks as $i => $b) {
            if (($b['type'] ?? '') === 'text' && $i > $lastResult) {
                $text .= $b['text'];
                foreach ((array) ($b['citations'] ?? []) as $c) {
                    if (! empty($c['url'])) {
                        $cited[$c['url']] = ['title' => (string) ($c['title'] ?? $c['url']), 'url' => $c['url']];
                    }
                }
            }
        }
        if (trim($text) === '') {
            $text = collect($blocks)->where('type', 'text')->pluck('text')->implode('');
        }

        return ['text' => trim($text), 'sources' => array_values($cited ?: array_slice($sources, 0, 12)), 'web' => $lastResult >= 0];
    }

    private function geminiSearch(string $key, string $model, string $system, string $prompt, int $maxTokens): array
    {
        $res = self::http(240)->withHeaders(['x-goog-api-key' => $key])->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
            'system_instruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
            'tools' => [['google_search' => (object) []]],
            'generationConfig' => ['maxOutputTokens' => max($maxTokens, 4000)],
        ])->throw();
        $sources = [];
        foreach ((array) $res->json('candidates.0.groundingMetadata.groundingChunks') as $c) {
            if (! empty($c['web']['uri'])) {
                $sources[$c['web']['uri']] = ['title' => (string) ($c['web']['title'] ?? $c['web']['uri']), 'url' => $c['web']['uri']];
            }
        }

        return ['text' => trim((string) collect($res->json('candidates.0.content.parts'))->pluck('text')->implode('')), 'sources' => array_values($sources), 'web' => (bool) $sources];
    }

    /**
     * Lets the AI use tools (actions) until the job is done. $tools: [{name, description, schema}].
     * $run(name, input) executes one action and returns an array result.
     * @return array{text:string, steps:int}
     */
    public function agent(string $system, string $prompt, array $tools, callable $run, int $maxSteps = 14): array
    {
        $provider = self::provider();
        if ($provider === 'local') {
            throw new \RuntimeException('No AI provider configured');
        }
        $key = (string) Settings::get('ai_api_key');
        $models = array_values(array_unique(array_filter(array_merge([self::cleanModel((string) Settings::get('ai_model'))], self::candidates($provider, (string) Cache::get('pilot-ai-model-'.$provider, ''))))));
        $last = null;
        foreach ($models as $model) {
            $started = false; // once an action has run, never retry with another model (it would run twice)
            try {
                $out = match ($provider) {
                    'anthropic' => $this->claudeTools($key, $model, $system, $prompt, $tools, $run, $maxSteps, $started),
                    'openai' => $this->openaiTools($key, $model, $system, $prompt, $tools, $run, $maxSteps, $started),
                    default => $this->geminiTools($key, $model, $system, $prompt, $tools, $run, $maxSteps, $started),
                };
                Cache::forever('pilot-ai-model-'.$provider, $model);
                Cache::forget('pilot-ai-error');

                return $out;
            } catch (ConnectionException|\GuzzleHttp\Exception\TransferException $e) {
                $why = 'Could not reach the AI service. Check the internet connection. ['.mb_substr($e->getMessage(), 0, 120).']';
                Cache::put('pilot-ai-error', $why, now()->addMinutes(30));
                Cache::put('pilot-ai-down', $why, now()->addSeconds(20));
                throw new \RuntimeException($why, 0, $e);
            } catch (RequestException $e) {
                $last = $e;
                $body = strtolower((string) $e->response->body());
                $modelProblem = in_array($e->response->status(), [400, 404]) && str_contains($body, 'model');
                if ($started || ! $modelProblem) {
                    break;
                }
            }
        }
        $why = self::explain($last);
        Cache::put('pilot-ai-error', $why, now()->addMinutes(30));
        throw new \RuntimeException($why, 0, $last);
    }

    private static function encode(array $result): string
    {
        return mb_substr(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), 0, 12000);
    }

    private function claudeTools(string $key, string $model, string $system, string $prompt, array $tools, callable $run, int $maxSteps, bool &$started): array
    {
        $defs = array_map(fn ($t) => ['name' => $t['name'], 'description' => $t['description'], 'input_schema' => $t['schema'] + ['properties' => (object) []]], $tools);
        foreach ($defs as &$d) {
            if (empty($d['input_schema']['properties'])) {
                $d['input_schema']['properties'] = (object) [];
            }
        }
        unset($d);
        $messages = [['role' => 'user', 'content' => $prompt]];
        $steps = 0;
        for ($round = 0; $round <= $maxSteps; $round++) {
            $res = self::http(180)->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])->post('https://api.anthropic.com/v1/messages', [
                'model' => $model, 'max_tokens' => 4000, 'system' => $system, 'messages' => $messages, 'tools' => $defs,
            ])->throw();
            $content = (array) $res->json('content');
            $calls = array_values(array_filter($content, fn ($b) => ($b['type'] ?? '') === 'tool_use'));
            if (! $calls || $round === $maxSteps) {
                return ['text' => trim(collect($content)->where('type', 'text')->pluck('text')->implode("\n")), 'steps' => $steps];
            }
            $messages[] = ['role' => 'assistant', 'content' => $content]; // sent back unchanged
            $results = [];
            foreach ($calls as $c) {
                $started = true;
                $steps++;
                $out = $run($c['name'], (array) ($c['input'] ?? []));
                $results[] = ['type' => 'tool_result', 'tool_use_id' => $c['id'], 'content' => self::encode($out), 'is_error' => isset($out['error'])];
            }
            $messages[] = ['role' => 'user', 'content' => $results];
        }

        return ['text' => '', 'steps' => $steps];
    }

    private function openaiTools(string $key, string $model, string $system, string $prompt, array $tools, callable $run, int $maxSteps, bool &$started): array
    {
        $defs = array_map(fn ($t) => ['type' => 'function', 'name' => $t['name'], 'description' => $t['description'], 'parameters' => $t['schema'] + ['properties' => (object) []]], $tools);
        foreach ($defs as &$d) {
            if (empty($d['parameters']['properties'])) {
                $d['parameters']['properties'] = (object) [];
            }
        }
        unset($d);
        $input = [['role' => 'user', 'content' => $prompt]];
        $steps = 0;
        $reasoning = true;
        for ($round = 0; $round <= $maxSteps; $round++) {
            $body = ['model' => $model, 'instructions' => $system, 'input' => $input, 'tools' => $defs, 'max_output_tokens' => 6000];
            $res = self::http(180)->withToken($key)->post('https://api.openai.com/v1/responses', $body + ($reasoning ? ['reasoning' => ['effort' => 'low']] : []));
            if ($reasoning && $res->status() === 400 && str_contains(strtolower((string) $res->body()), 'reasoning')) {
                $reasoning = false;
                $res = self::http(180)->withToken($key)->post('https://api.openai.com/v1/responses', $body);
            }
            $res->throw();
            $output = (array) $res->json('output');
            $calls = array_values(array_filter($output, fn ($o) => ($o['type'] ?? '') === 'function_call'));
            if (! $calls || $round === $maxSteps) {
                $text = '';
                foreach ($output as $o) {
                    if (($o['type'] ?? '') === 'message') {
                        foreach ((array) ($o['content'] ?? []) as $part) {
                            $text .= ($part['type'] ?? '') === 'output_text' ? ($part['text'] ?? '') : '';
                        }
                    }
                }

                return ['text' => trim($text), 'steps' => $steps];
            }
            foreach ($output as $o) {
                $input[] = $o; // the model's own items (reasoning, calls) go back with the results
            }
            foreach ($calls as $c) {
                $started = true;
                $steps++;
                $args = json_decode((string) ($c['arguments'] ?? '{}'), true);
                $out = $run($c['name'], is_array($args) ? $args : []);
                $input[] = ['type' => 'function_call_output', 'call_id' => $c['call_id'], 'output' => self::encode($out)];
            }
        }

        return ['text' => '', 'steps' => $steps];
    }

    private function geminiTools(string $key, string $model, string $system, string $prompt, array $tools, callable $run, int $maxSteps, bool &$started): array
    {
        $decl = array_map(function ($t) {
            $d = ['name' => $t['name'], 'description' => $t['description']];
            if (! empty($t['schema']['properties'])) {
                $d['parameters'] = $t['schema'];
            }

            return $d;
        }, $tools);
        $contents = [['role' => 'user', 'parts' => [['text' => $prompt]]]];
        $steps = 0;
        for ($round = 0; $round <= $maxSteps; $round++) {
            $res = self::http(180)->withHeaders(['x-goog-api-key' => $key])->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                'system_instruction' => ['parts' => [['text' => $system]]],
                'contents' => $contents,
                'tools' => [['functionDeclarations' => $decl]],
                'generationConfig' => ['maxOutputTokens' => 8000],
            ])->throw();
            $content = (array) $res->json('candidates.0.content');
            $parts = (array) ($content['parts'] ?? []);
            $calls = array_values(array_filter($parts, fn ($p) => isset($p['functionCall'])));
            if (! $calls || $round === $maxSteps) {
                return ['text' => trim(collect($parts)->filter(fn ($p) => isset($p['text']) && empty($p['thought']))->pluck('text')->implode('')), 'steps' => $steps];
            }
            $contents[] = $content + ['role' => 'model']; // unchanged, so Gemini's thought signatures go back with it
            $replies = [];
            foreach ($calls as $c) {
                $started = true;
                $steps++;
                $fc = $c['functionCall'];
                $out = $run($fc['name'], (array) ($fc['args'] ?? []));
                $replies[] = ['functionResponse' => array_filter(['name' => $fc['name'], 'id' => $fc['id'] ?? null, 'response' => ['result' => $out]], fn ($v) => $v !== null)];
            }
            $contents[] = ['role' => 'user', 'parts' => $replies];
        }

        return ['text' => '', 'steps' => $steps];
    }

    /** The last AI failure, in plain words, or null when the service is answering. Shown in the top bar. */
    public static function lastError(): ?string
    {
        return self::provider() === 'local' ? null : Cache::get('pilot-ai-error');
    }

    private static function explain(?RequestException $e): string
    {
        if (! $e) {
            return 'The AI service did not answer.';
        }
        $status = $e->response->status();
        $detail = (string) ($e->response->json('error.message') ?? '');

        $code = strtolower((string) ($e->response->json('error.code') ?? $e->response->json('error.type') ?? ''));
        if (str_contains($code, 'insufficient_quota') || str_contains(strtolower($detail), 'exceeded your current quota') || str_contains(strtolower($detail), 'credit balance')) {
            return 'This AI account has no API credit. A ChatGPT or Claude chat subscription does not include API use: add credit under Billing on the provider\'s developer site, then test again.';
        }
        if ($status === 404 && str_contains(strtolower($detail), 'model')) {
            return 'This key cannot use the model "'.(trim((string) Settings::get('ai_model')) ?: 'default').'". Clear "Model name" in Settings to let Pilot choose, or type a model your account has. ['.mb_substr($detail, 0, 120).']';
        }

        return match (true) {
            in_array($status, [401, 403]) => 'The AI key was refused. Check the key in Settings.',
            $status === 429 => 'The AI service says the limit or credit is used up. Check billing with the provider.',
            $status >= 500 => 'The AI service is busy right now. Replies use the basic brain until it recovers.',
            default => 'The AI service refused the request ('.$status.').',
        }.($detail !== '' ? ' ['.mb_substr($detail, 0, 140).']' : '');
    }

    /** The model to use for one-off calls (photos, voice): the one that worked last, else the chosen or first known one. */
    private static function modelFor(string $provider): string
    {
        return (string) (Cache::get('pilot-ai-model-'.$provider) ?: (self::cleanModel((string) Settings::get('ai_model')) ?: (self::candidates($provider)[0] ?? '')));
    }

    /**
     * Look at a picture (a photo a customer sent) and answer $prompt about it. Claude, OpenAI and Gemini all read images.
     */
    public function see(string $prompt, string $path, string $mime, int $maxTokens = 500): string
    {
        $provider = self::provider();
        if ($provider === 'local') {
            throw new \RuntimeException('No AI provider configured');
        }
        if ($down = Cache::get('pilot-ai-down')) {
            throw new \RuntimeException($down);
        }
        $bytes = (string) @file_get_contents($path);
        if ($bytes === '' || strlen($bytes) > 4_500_000) {
            throw new \RuntimeException('The picture is missing or too big to look at.');
        }
        $data = base64_encode($bytes);
        $key = (string) Settings::get('ai_api_key');
        $model = self::modelFor($provider);
        if ($provider === 'anthropic') {
            $res = self::http(60)->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])->post('https://api.anthropic.com/v1/messages', [
                'model' => $model, 'max_tokens' => $maxTokens,
                'messages' => [['role' => 'user', 'content' => [['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => $data]], ['type' => 'text', 'text' => $prompt]]]],
            ])->throw();

            return trim((string) collect($res->json('content'))->where('type', 'text')->pluck('text')->implode(''));
        }
        if ($provider === 'openai') {
            $res = self::http(90)->withToken($key)->post('https://api.openai.com/v1/responses', [
                'model' => $model, 'max_output_tokens' => max($maxTokens, 1500),
                'input' => [['role' => 'user', 'content' => [['type' => 'input_image', 'image_url' => 'data:'.$mime.';base64,'.$data], ['type' => 'input_text', 'text' => $prompt]]]],
            ])->throw();
            $text = '';
            foreach ((array) $res->json('output') as $item) {
                foreach ((array) ($item['content'] ?? []) as $part) {
                    $text .= ($part['type'] ?? '') === 'output_text' ? ($part['text'] ?? '') : '';
                }
            }

            return trim($text);
        }
        $res = self::http(60)->withHeaders(['x-goog-api-key' => $key])->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
            'contents' => [['parts' => [['inline_data' => ['mime_type' => $mime, 'data' => $data]], ['text' => $prompt]]]],
            'generationConfig' => ['maxOutputTokens' => max($maxTokens, 2000)],
        ])->throw();

        return trim((string) collect($res->json('candidates.0.content.parts'))->pluck('text')->implode(''));
    }

    /** True when the chosen AI can turn speech into text (OpenAI and Gemini can; Claude cannot). */
    public static function canHear(): bool
    {
        return in_array(self::provider(), ['openai', 'gemini'], true);
    }

    /** Write down what is said in a voice message. */
    public function hear(string $path, string $mime): string
    {
        $provider = self::provider();
        $key = (string) Settings::get('ai_api_key');
        $bytes = (string) @file_get_contents($path);
        if ($bytes === '' || strlen($bytes) > 15_000_000) {
            throw new \RuntimeException('The recording is missing or too long.');
        }
        if ($provider === 'openai') {
            $ext = ['audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/aac' => 'm4a', 'audio/wav' => 'wav', 'audio/webm' => 'webm'][strtok($mime, ';')] ?? 'ogg';
            $res = self::http(90)->withToken($key)->attach('file', $bytes, 'voice.'.$ext)
                ->post('https://api.openai.com/v1/audio/transcriptions', ['model' => 'whisper-1'])->throw();

            return trim((string) $res->json('text'));
        }
        if ($provider === 'gemini') {
            $res = self::http(90)->withHeaders(['x-goog-api-key' => $key])->post('https://generativelanguage.googleapis.com/v1beta/models/'.self::modelFor('gemini').':generateContent', [
                'contents' => [['parts' => [['text' => 'Write down exactly what is said in this recording, in the language and script spoken. Only the words.'],
                    ['inline_data' => ['mime_type' => strtok($mime, ';') ?: 'audio/ogg', 'data' => base64_encode($bytes)]]]]],
            ])->throw();

            return trim((string) $res->json('candidates.0.content.parts.0.text'));
        }
        throw new \RuntimeException('Voice messages can be understood with an OpenAI or Gemini key.');
    }

    private function ask(string $provider, string $model, string $system, array $messages, int $maxTokens): string
    {
        $key = (string) Settings::get('ai_api_key');

        if ($provider === 'anthropic') {
            $res = self::http(60)->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])
                ->post('https://api.anthropic.com/v1/messages', ['model' => $model, 'max_tokens' => $maxTokens, 'system' => $system, 'messages' => $messages])->throw();

            return (string) collect($res->json('content'))->where('type', 'text')->pluck('text')->implode('');
        }

        if ($provider === 'openai') {
            return $this->openai($key, $model, $system, $messages, $maxTokens, false)['text'];
        }

        $res = self::http(60)->withHeaders(['x-goog-api-key' => $key])
            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                'system_instruction' => ['parts' => [['text' => $system]]],
                'contents' => array_map(fn ($m) => ['role' => $m['role'] === 'assistant' ? 'model' : 'user', 'parts' => [['text' => $m['content']]]], $messages),
                'generationConfig' => ['maxOutputTokens' => max($maxTokens, 2000)], // thinking counts towards this limit
            ])->throw();

        return (string) collect($res->json('candidates.0.content.parts'))->pluck('text')->implode('');
    }

    /**
     * OpenAI through the Responses API (the path OpenAI documents for its current models), with web search when asked.
     * @return array{text:string, sources:array, web:bool}
     */
    private function openai(string $key, string $model, string $system, array $messages, int $maxTokens, bool $search): array
    {
        $body = array_filter([
            'model' => $model,
            'instructions' => $system,
            'input' => array_map(fn ($m) => ['role' => $m['role'], 'content' => $m['content']], $messages),
            'max_output_tokens' => max($maxTokens, 2000), // the model's own reasoning counts towards this limit
            'tools' => $search ? [['type' => 'web_search']] : null,
        ]);
        $send = fn (array $b) => self::http($search ? 240 : 90)->withToken($key)->post('https://api.openai.com/v1/responses', $b);
        // Light reasoning keeps WhatsApp replies quick and cheap. Models that do not take the setting get a plain request.
        $res = $send($body + ['reasoning' => ['effort' => 'low']]);
        if ($res->status() === 400 && str_contains(strtolower((string) $res->body()), 'reasoning')) {
            $res = $send($body);
        }
        $res->throw();

        $text = '';
        $sources = [];
        $searched = false;
        foreach ((array) $res->json('output') as $item) {
            if (($item['type'] ?? '') === 'web_search_call') {
                $searched = true;
            }
            if (($item['type'] ?? '') !== 'message') {
                continue;
            }
            foreach ((array) ($item['content'] ?? []) as $part) {
                if (($part['type'] ?? '') === 'output_text') {
                    $text .= $part['text'] ?? '';
                    foreach ((array) ($part['annotations'] ?? []) as $a) {
                        if (($a['type'] ?? '') === 'url_citation' && ! empty($a['url'])) {
                            $sources[$a['url']] = ['title' => (string) ($a['title'] ?? $a['url']), 'url' => $a['url']];
                        }
                    }
                }
            }
        }
        if (trim($text) === '') {
            $why = $res->json('incomplete_details.reason');
            throw new \RuntimeException('OpenAI answered without any text'.($why ? ' ('.$why.')' : '').'.');
        }

        return ['text' => trim($text), 'sources' => array_values($sources), 'web' => $searched];
    }

    /** Providers want alternating turns that start with the user. */
    private function normalise(array $messages): array
    {
        $out = [];
        foreach ($messages as $m) {
            $content = trim((string) $m['content']);
            if ($content === '') {
                continue;
            }
            if ($out && end($out)['role'] === $m['role']) {
                $out[count($out) - 1]['content'] .= "\n".$content;
            } else {
                $out[] = ['role' => $m['role'], 'content' => $content];
            }
        }
        if (! $out || $out[0]['role'] !== 'user') {
            array_unshift($out, ['role' => 'user', 'content' => '(conversation start)']);
        }

        return $out;
    }

    /** Pull the first JSON object out of a model reply. */
    public static function json(string $text): ?array
    {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }
        $data = json_decode(substr($text, $start, $end - $start + 1), true);

        return is_array($data) ? $data : null;
    }
}
