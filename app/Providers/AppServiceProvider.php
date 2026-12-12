<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The PHP bundled with the Windows app has no "fileinfo" extension; without a file-type guesser every
        // upload failed with "Server Error". Pilot's own guesser reads file signatures instead.
        if (! extension_loaded('fileinfo')) {
            \Symfony\Component\Mime\MimeTypes::getDefault()->registerGuesser(new \App\Support\Mime());
        }
        // Outbound calls to the internet (Google Maps, the AI service, etc.) must never hang the app. On some
        // networks the computer can resolve or reach a host over IPv6 but the connection then stalls for
        // minutes, so a search or an AI reply seems to "do nothing". Two guards fix that for every outbound
        // request in one place: prefer IPv4 (sidesteps broken-IPv6 stalls), and give up connecting after a few
        // seconds so a dead network fails fast with a clear message instead of spinning. A call's own overall
        // timeout still applies on top of this.
        $curl = defined('CURLOPT_IPRESOLVE') && defined('CURL_IPRESOLVE_V4') ? [CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4] : [];
        \Illuminate\Support\Facades\Http::globalOptions([
            'connect_timeout' => 8,
            'curl' => $curl,
        ]);
        // SQLite: let the web workers and the office engine work at the same time (WAL), and wait briefly
        // instead of failing when another part is writing.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\ConnectionEstablished::class, function ($event) {
            if ($event->connection->getDriverName() === 'sqlite') {
                $event->connection->statement('PRAGMA busy_timeout = 8000');
                $event->connection->statement('PRAGMA journal_mode = WAL');
                $event->connection->statement('PRAGMA synchronous = NORMAL');
            }
        });
    }
}
