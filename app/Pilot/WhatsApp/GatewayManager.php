<?php

namespace App\Pilot\WhatsApp;

use App\Pilot\Settings;

/**
 * Looks after Pilot's own WhatsApp gateway (the Node.js service in /wa-gateway):
 * says exactly what is missing, and can install and start it from inside Pilot.
 */
class GatewayManager
{
    public static function dir(): string
    {
        return base_path('wa-gateway');
    }

    public static function logFile(): string
    {
        return storage_path('logs/wa-gateway.log');
    }

    /** Full path of a program, looking in the usual places too (a web server often has a short PATH). */
    public static function find(string $program): ?string
    {
        // The Windows installer ships its own Node.js and tells Pilot where it is.
        $bundled = getenv('PILOT_'.strtoupper($program));
        if ($bundled && is_file($bundled)) {
            return $bundled;
        }
        if (! function_exists('shell_exec')) {
            return null;
        }
        if (PHP_OS_FAMILY === 'Windows') {
            $path = trim(strtok((string) @shell_exec('where '.escapeshellarg($program).' 2>NUL'), "\r\n") ?: '');

            return $path !== '' && is_file($path) ? $path : null;
        }
        $path = trim((string) @shell_exec('command -v '.escapeshellarg($program).' 2>/dev/null'));
        if ($path !== '' && is_executable($path)) {
            return $path;
        }
        foreach (['/opt/homebrew/bin/', '/usr/local/bin/', '/usr/bin/', (getenv('HOME') ?: '').'/node/bin/'] as $dir) {
            if (is_executable($dir.$program)) {
                return $dir.$program;
            }
        }

        return null;
    }

    public static function nodeVersion(): ?int
    {
        $node = self::find('node');
        if (! $node) {
            return null;
        }

        return (int) ltrim(explode('.', trim((string) @shell_exec(escapeshellarg($node).' -v 2>/dev/null')))[0] ?? '', 'v') ?: null;
    }

    public static function port(): int
    {
        return (int) (parse_url((string) Settings::get('gateway_url'), PHP_URL_PORT) ?: 3101);
    }

    /** Everything the WhatsApp page needs to explain the gateway in plain words. */
    public static function status(): array
    {
        $node = self::nodeVersion();
        $installed = is_dir(self::dir().'/node_modules/baileys');
        $installing = is_file(self::dir().'/.installing') && filemtime(self::dir().'/.installing') > time() - 600;
        $running = app(GatewayClient::class)->health();
        $step = match (true) {
            $running => 'running',
            $node === null => 'no_node',
            $node < 20 => 'old_node',
            $installing => 'installing',
            ! $installed => 'not_installed',
            default => 'stopped',
        };

        return ['step' => $step, 'node' => $node, 'installed' => $installed, 'running' => $running, 'log' => self::logTail()];
    }

    public static function logTail(int $lines = 14): array
    {
        if (! is_file(self::logFile())) {
            return [];
        }
        $rows = array_slice(array_filter(explode("\n", (string) @file_get_contents(self::logFile(), false, null, max(0, filesize(self::logFile()) - 12000)))), -$lines);

        $text = fn ($v) => is_scalar($v) || $v === null ? (string) $v : (string) (is_array($v) ? ($v['message'] ?? json_encode($v, JSON_UNESCAPED_SLASHES)) : json_encode($v));

        return array_values(array_filter(array_map(function ($row) use ($text) {
            $j = json_decode($row, true);
            if (! is_array($j)) {
                // Lines that are not JSON (stack traces of WhatsApp's encryption library) are noise here.
                return preg_match('/^\s*(at |\}|\{|[A-Za-z]+:\s*<Buffer)/', $row) ? null : mb_substr($row, 0, 220);
            }
            $msg = $text($j['msg'] ?? '');
            $err = $text($j['err'] ?? '');
            if (str_contains($msg.$err, 'No session found to decrypt') || str_contains($msg.$err, 'Bad MAC') || str_contains($msg, 'failed to decrypt')) {
                return null;   // normal WhatsApp encryption noise; Baileys recovers by itself
            }
            $extra = collect($j)->only(['session', 'status', 'code', 'reason', 'hint', 'err', 'event'])->filter(fn ($v) => $v !== null && $v !== '')
                ->map(fn ($v, $k) => $k.': '.mb_substr($text($v), 0, 160))->implode(' · ');
            // The gateway writes time as milliseconds (older versions) or as an ISO date like 2026-12-01T06:58:51.161Z (v2 core).
            $t = $j['time'] ?? null;
            $ts = is_numeric($t) ? (int) ((float) $t / 1000) : (is_string($t) ? (strtotime($t) ?: time()) : time());

            return trim(date('H:i:s', $ts).'  '.$msg.($extra ? '  ('.$extra.')' : ''));
        }, $rows)));
    }

    /**
     * Where the gateway sends incoming messages. On Windows Pilot runs a second small web server just for this,
     * because PHP there cannot serve two requests at once (a page waiting on the gateway would block its reply).
     */
    public static function webhookBase(): string
    {
        return rtrim((string) (getenv('PILOT_WEBHOOK_URL') ?: (request()?->getSchemeAndHttpHost() ?: config('app.url'))), '/');
    }

    /** Writes the gateway's settings file so its keys always match Pilot's. */
    public static function writeEnv(): void
    {
        foreach (['gateway_key', 'webhook_secret'] as $k) {
            if ((string) Settings::get($k, '') === '') {
                Settings::set($k, bin2hex(random_bytes(32)));
            }
        }
        $url = self::webhookBase();
        file_put_contents(self::dir().'/.env', implode("\n", [
            '# Written by Pilot. Do not share this file.',
            'PORT='.self::port(), 'HOST=127.0.0.1',
            'GATEWAY_API_KEY='.Settings::get('gateway_key'), 'WEBHOOK_SECRET='.Settings::get('webhook_secret'),
            'CRM_WEBHOOK_URL='.$url.'/walite/webhook', 'DATA_DIR=./data', 'BROWSER_NAME=Pilot', 'LOG_LEVEL=info', '',
        ]));
    }

    /**
     * Installs (first time) and starts the gateway in the background. Returns the new status step.
     * Safe to call again and again.
     */
    public static function ensure(): string
    {
        $s = self::status();
        if (in_array($s['step'], ['running', 'no_node', 'old_node', 'installing'])) {
            return $s['step'];
        }
        $node = self::find('node');
        $dir = escapeshellarg(self::dir());
        $log = escapeshellarg(self::logFile());
        @mkdir(dirname(self::logFile()), 0775, true);
        $path = 'PATH='.escapeshellarg(dirname($node).':'.(getenv('PATH') ?: '/usr/bin:/bin'));

        if (! $s['installed']) {
            $npm = self::find('npm');
            if (! $npm) {
                return 'no_node';
            }
            touch(self::dir().'/.installing');
            // Install, then start, all in the background: the page keeps checking until it is up.
            self::writeEnv();
            @exec("cd $dir && ($path ".escapeshellarg($npm)." install --omit=dev --no-audit --no-fund >> $log 2>&1; rm -f .installing; $path PORT=".self::port().' nohup '.escapeshellarg($node)." src/index.js >> $log 2>&1) > /dev/null 2>&1 &");

            return 'installing';
        }

        self::writeEnv();
        if (PHP_OS_FAMILY === 'Windows') {
            // Normally the Pilot launcher keeps the gateway running; this starts it if it was stopped.
            @pclose(@popen('start "" /B cmd /s /c "cd /d "'.self::dir().'" && set PORT='.self::port().' && "'.$node.'" src\\index.js >> "'.self::logFile().'" 2>&1"', 'r'));
        } else {
            @exec("cd $dir && $path PORT=".self::port().' nohup '.escapeshellarg($node)." src/index.js >> $log 2>&1 &");
        }
        for ($i = 0; $i < 12; $i++) { // give it up to six seconds to come up
            usleep(500000);
            if (app(GatewayClient::class)->health()) {
                return 'running';
            }
        }

        return 'stopped';
    }

    /** One plain sentence for each state. */
    public static function explain(string $step): string
    {
        return match ($step) {
            'running' => 'The WhatsApp gateway is running.',
            'no_node' => 'Node.js is not installed on this computer, so the WhatsApp gateway cannot run. Open Terminal, run "brew install node", then press "Start the gateway" here.',
            'old_node' => 'Node.js on this computer is too old (version 20 or newer is needed). Run "brew upgrade node", then press "Start the gateway".',
            'installing' => 'The WhatsApp gateway is being installed (first time only, about a minute, needs internet). This page checks again by itself.',
            'not_installed' => 'The WhatsApp gateway is not installed yet. Press "Start the gateway": Pilot installs and starts it.',
            default => 'The WhatsApp gateway is installed but not running. Press "Start the gateway". If it stops again, the log below shows why.',
        };
    }
}
