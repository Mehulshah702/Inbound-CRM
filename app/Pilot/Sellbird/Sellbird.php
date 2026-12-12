<?php

namespace App\Pilot\Sellbird;

use App\Pilot\Settings;
use Illuminate\Support\Facades\Http;

/**
 * Talks to Sellbird (github.com/ethanplusai/sellbird), the open-source cold email outreach app, running on this computer.
 *
 * Sellbird keeps its own dashboard on 127.0.0.1:5555. It only answers to loopback with the owner's token
 * (data/dashboard-token in its folder). Pilot reads that token on the server and calls Sellbird for the person,
 * so the token never reaches the browser except through "Open Sellbird", which hands the person their own unlock link.
 */
class Sellbird
{
    public const DEFAULT_PORT = 5555;

    /** Sellbird's folder: Settings → sellbird_home, else ~/Sellbird. */
    public static function home(): string
    {
        $set = trim((string) Settings::get('sellbird_home', ''));
        if ($set !== '') {
            return rtrim($set, '/');
        }
        $home = getenv('HOME') ?: ($_SERVER['HOME'] ?? '');
        if (! $home && function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
            $home = posix_getpwuid(posix_geteuid())['dir'] ?? '';
        }

        return rtrim($home, '/').'/Sellbird';
    }

    public static function port(): int
    {
        $p = (int) Settings::get('sellbird_port', self::DEFAULT_PORT);

        return $p > 0 && $p < 65536 ? $p : self::DEFAULT_PORT;
    }

    public static function base(): string
    {
        return 'http://127.0.0.1:'.self::port();
    }

    public static function binary(): string
    {
        return self::home().'/.venv/bin/sellbird';
    }

    public static function installed(): bool
    {
        return is_file(self::binary());
    }

    public static function token(): ?string
    {
        $f = self::home().'/data/dashboard-token';
        if (! is_readable($f)) {
            return null;
        }
        $t = trim((string) @file_get_contents($f));

        return $t !== '' ? $t : null;
    }

    /** True when Sellbird's dashboard answers on its port. */
    public static function running(): bool
    {
        try {
            return Http::timeout(2)->connectTimeout(1)->get(self::base().'/api/instance')->ok();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * One call to Sellbird's API. Returns ['ok' => bool, 'status' => int, 'data' => mixed, 'error' => ?string].
     */
    public static function call(string $method, string $path, ?array $body = null, int $timeout = 15): array
    {
        $token = self::token();
        if (! $token) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => self::installed()
                ? 'Sellbird has not made its key yet. Press "Start Sellbird" once.'
                : 'Sellbird is not installed in '.self::home().'.'];
        }
        try {
            $req = Http::withToken($token)->acceptJson()->timeout($timeout)->connectTimeout(2);
            $url = self::base().'/'.ltrim($path, '/');
            $method = strtoupper($method);
            if ($method === 'GET') {
                $res = $req->get($url);
            } else {
                // Sellbird refuses bodies that are not JSON; send {} when there is nothing to say.
                $res = $req->withBody(json_encode($body ?: new \stdClass()), 'application/json')->send($method, $url);
            }
            $data = $res->json();
            if ($data === null && $res->body() !== '') {
                $data = ['text' => $res->body()];
            }
            $err = $res->successful() ? null : (is_array($data) ? ($data['message'] ?? $data['error'] ?? null) : null) ?? ('Sellbird answered '.$res->status().'.');

            return ['ok' => $res->successful(), 'status' => $res->status(), 'data' => $data, 'error' => $err];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Sellbird is not running. Press "Start Sellbird".'];
        }
    }

    /** Starts Sellbird's dashboard in the background (it keeps running after the page closes). */
    public static function start(): array
    {
        if (self::running()) {
            return ['ok' => true, 'message' => 'Sellbird is already running.'];
        }
        if (! self::installed()) {
            return ['ok' => false, 'message' => 'Sellbird is not installed in '.self::home().'. See the steps on this page.'];
        }
        $home = self::home();
        @mkdir($home.'/data', 0700, true);
        $path = implode(':', array_filter([dirname(self::binary()), (getenv('HOME') ?: '').'/.local/bin', '/opt/homebrew/bin', '/usr/local/bin', '/usr/bin', '/bin', '/usr/sbin', '/sbin']));
        $cmd = 'cd '.escapeshellarg($home).' && PATH='.escapeshellarg($path).' nohup '.escapeshellarg(self::binary()).' dashboard --port '.self::port()
            .' >> '.escapeshellarg($home.'/data/dashboard-service.log').' 2>&1 < /dev/null &';
        @exec('/bin/sh -c '.escapeshellarg($cmd));
        for ($i = 0; $i < 20; $i++) {
            usleep(400000);
            if (self::running()) {
                return ['ok' => true, 'message' => 'Sellbird is running.'];
            }
        }

        return ['ok' => false, 'message' => 'Sellbird did not start. The reason is in '.$home.'/data/dashboard-service.log.'];
    }

    /** The person's unlock link for Sellbird's own dashboard. The token rides after #, which the browser never sends anywhere. */
    public static function dashboardLink(string $screen = '', string $back = ''): ?string
    {
        $t = self::token();

        // back= is read by pilot-back.js in Sellbird's page, which shows a "Back to Pilot" button.
        return $t ? self::base().'/#token='.rawurlencode($t).($screen ? '&page='.rawurlencode($screen) : '').($back ? '&back='.rawurlencode($back) : '') : null;
    }
}
