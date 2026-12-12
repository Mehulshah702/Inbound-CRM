<?php

namespace App\Http\Middleware;

use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;

/**
 * Picks the company for this request before the session starts:
 * - the super admin portal has its own login session and works on the company list;
 * - WhatsApp webhooks belong to the company in their session name ("pilot-acme-3");
 * - everything else follows the company cookie (set by /c/<code> or the login form), else main.
 * Each company gets its own session cookie, so being logged in to one never logs you in to another.
 */
class SelectCompany
{
    public function handle(Request $request, Closure $next)
    {
        $path = trim($request->path(), '/');

        if ($path === 'superadmin' || str_starts_with($path, 'superadmin/')) {
            config(['session.cookie' => config('session.cookie').'_super']);
            Tenant::switchTo(Tenant::MAIN);

            return $next($request);
        }

        if ($path === 'walite/webhook') {
            $payload = json_decode($request->getContent(), true);
            $slug = Tenant::fromSession((string) ($payload['session'] ?? ''));
        } elseif (preg_match('#^c/([A-Za-z0-9]{2,20})$#', $path, $m)) {
            $slug = strtolower($m[1]);
        } elseif ($path === 'login' && $request->isMethod('post') && $request->filled('company')) {
            $slug = strtolower(trim((string) $request->input('company')));
        } else {
            $slug = strtolower((string) $request->cookie(Tenant::COOKIE, Tenant::MAIN));
        }

        $company = Tenant::find($slug);
        if (! $company) {
            if ($path === 'login' && $request->isMethod('post')) {
                return back()->withErrors(['company' => 'There is no company with that code.'])->onlyInput('email', 'company');
            }
            $slug = Tenant::MAIN;
        } elseif (empty($company['active'])) {
            return response()->view('auth.paused', ['company' => $company], 403)->withCookie(cookie()->forget(Tenant::COOKIE));
        }

        Tenant::switchTo($slug);
        Tenant::ensureMigrated($slug);
        if ($slug !== Tenant::MAIN) {
            config(['session.cookie' => config('session.cookie').'_'.$slug]);
        }

        return $next($request);
    }
}
