<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Notes every request that takes longer than 1.5 s in storage/logs/slow.log (method, path, time, status),
 * so "it feels slow" can be traced to the page or call that is slow. Only the path is written, never
 * the query string or the request body.
 */
class SlowLog
{
    public function handle(Request $request, Closure $next)
    {
        $t = microtime(true);
        $response = $next($request);
        $ms = (int) round((microtime(true) - $t) * 1000);
        if ($ms >= 1500) {
            try {
                $file = storage_path('logs/slow.log');
                if (is_file($file) && filesize($file) > 2_000_000) @rename($file, $file.'.old');
                @file_put_contents($file, sprintf("%s %6dms %s /%s %s\n", date('Y-m-d H:i:s'), $ms, $request->method(),
                    ltrim($request->path(), '/'), method_exists($response, 'getStatusCode') ? $response->getStatusCode() : '-'), FILE_APPEND | LOCK_EX);
            } catch (\Throwable $e) {
            }
        }
        return $response;
    }
}
