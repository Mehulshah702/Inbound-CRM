<?php

use App\Pilot\Engine;
use Illuminate\Support\Facades\Artisan;

/*
| pilot:tick  one round of work for every AI employee (used by the scheduler)
| pilot:run   keeps the office working: a tick every few seconds until you stop it (Ctrl+C)
| pilot:demo  fills the office with sample leads and orders so you can explore the screens
*/

Artisan::command('pilot:tick', function () {
    $this->line(json_encode(app(Engine::class)->tick()));
})->purpose('Run one round of AI employee work');

Artisan::command('pilot:run {--every=5}', function () {
    $every = max(2, (int) $this->option('every'));
    $this->info("Pilot office is running. A work round every {$every}s. Press Ctrl+C to stop.");
    $migrated = [];
    while (true) {
        // Every active company gets a work round, each in its own database. With one company this is the same as before.
        $companies = \App\Support\Tenant::active();
        foreach ($companies as $slug => $company) {
            try {
                \App\Support\Tenant::switchTo($slug);
                if (! isset($migrated[$slug])) {
                    \App\Support\Tenant::ensureMigrated($slug);
                    $migrated[$slug] = true;
                }
                $stats = app(Engine::class)->tick();
                // Tells page polls (/pulse) that the background engine is alive, so they don't run a work round themselves.
                \Illuminate\Support\Facades\Cache::put('pilot-engine-beat', time(), 120);
                \Illuminate\Support\Facades\Cache::put('pilot-engine-stats', $stats, 120);
                if (array_sum(array_filter($stats, 'is_int')) > 0) {
                    $this->line(now()->format('H:i:s').(count($companies) > 1 ? ' ['.$slug.']' : '').' '.json_encode($stats));
                }
            } catch (\Throwable $e) {
                $this->error(($slug !== 'main' ? '['.$slug.'] ' : '').$e->getMessage());
            }
        }
        \App\Support\Tenant::switchTo(\App\Support\Tenant::MAIN);
        sleep($every);
    }
})->purpose('Keep the AI employees working');

Artisan::command('pilot:demo', function () {
    app(\Database\Seeders\DemoSeeder::class)->run();
    $this->info('Demo leads, chats and orders added.');
})->purpose('Add sample data');

/*
| pilot:gateway-env  prints the .env for Pilot's own WhatsApp gateway (wa-gateway) and saves the matching
|                    address and keys in Pilot's settings. start.sh runs this for you.
*/
Artisan::command('pilot:gateway-env {--port=3101}', function () {
    $port = (int) $this->option('port');
    foreach (['gateway_key', 'webhook_secret'] as $k) {
        if ((string) \App\Pilot\Settings::get($k, '') === '') {
            \App\Pilot\Settings::set($k, bin2hex(random_bytes(32)));
        }
    }
    \App\Pilot\Settings::set('gateway_url', 'http://127.0.0.1:'.$port);
    $this->line(implode("\n", [
        '# Written by "php artisan pilot:gateway-env". Do not share this file.',
        'PORT='.$port,
        'HOST=127.0.0.1',
        'GATEWAY_API_KEY='.\App\Pilot\Settings::get('gateway_key'),
        'WEBHOOK_SECRET='.\App\Pilot\Settings::get('webhook_secret'),
        'CRM_WEBHOOK_URL='.rtrim((string) (getenv('PILOT_WEBHOOK_URL') ?: config('app.url')), '/').'/walite/webhook',
        'DATA_DIR=./data',
        'BROWSER_NAME=Pilot',
        'LOG_LEVEL=info',
    ]));
})->purpose('Write the settings for the WhatsApp gateway');

/*
| pilot:prepare  everything the desktop app needs before it starts, in one go (one PHP start instead of eight):
|                database update, the Director role, the gateway's settings file and the speed caches.
*/
Artisan::command('pilot:prepare {--port=3101} {--gateway-file=}', function () {
    $t = microtime(true);
    // Settings cached by an earlier start were loaded before this command could clear them (for example after
    // .env changed). Clear the caches and start again, so everything below runs with the current settings.
    if (app()->configurationIsCached() || app()->routesAreCached()) {
        foreach (glob(base_path('bootstrap/cache/*.php')) ?: [] as $f) {
            if (! in_array(basename($f), ['packages.php', 'services.php'], true)) {
                @unlink($f);
            }
        }
        $args = [PHP_BINARY, base_path('artisan'), 'pilot:prepare', '--port='.$this->option('port')];
        if ($this->option('gateway-file')) {
            $args[] = '--gateway-file='.$this->option('gateway-file');
        }
        $p = new \Symfony\Component\Process\Process($args, base_path());
        $p->setTimeout(300);
        $p->run(fn ($type, $out) => $this->getOutput()->write($out));

        return $p->getExitCode();
    }
    $step = function (string $what, callable $fn) {
        try {
            $fn();
            $this->line("ok   $what");
        } catch (\Throwable $e) {
            $this->line("FAIL $what: ".mb_substr($e->getMessage(), 0, 300));
        }
    };
    $step('clear old caches', fn () => $this->callSilently('optimize:clear'));
    $step('update the database', fn () => $this->callSilently('migrate', ['--force' => true]));
    $step('director role', fn () => $this->callSilently('db:seed', ['--force' => true]));
    if ($file = $this->option('gateway-file')) {
        $step('gateway settings', function () use ($file) {
            \Illuminate\Support\Facades\Artisan::call('pilot:gateway-env', ['--port' => (int) $this->option('port')]);
            $out = \Illuminate\Support\Facades\Artisan::output();
            if (str_contains($out, 'GATEWAY_API_KEY')) {
                file_put_contents($file, $out); // keys go to the file only, never to the screen or a log
            }
        });
    }
    $step('settings cache', fn () => $this->callSilently('config:cache'));
    $step('routes cache', fn () => $this->callSilently('route:cache'));
    $step('events cache', fn () => $this->callSilently('event:cache'));
    $step('pages cache', fn () => $this->callSilently('view:cache'));
    $this->line(sprintf('done in %.1f s', microtime(true) - $t));
})->purpose('Prepare Pilot to start (desktop app)');
