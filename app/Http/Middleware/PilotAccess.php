<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Notes when each person was last seen (the office shows who is at their desk) and enforces role permissions. */
class PilotAccess
{
    /** Route name (or its first part) => area. Anything not listed is open to every signed-in person. */
    public const MAP = [
        'office' => 'office', 'overview' => 'office', 'agent' => 'office',
        'inbox' => 'inbox',
        'leads' => 'sales', 'leadfinder' => 'sales', 'leadmap' => 'sales', 'leadbank' => 'sales', 'pipeline' => 'sales', 'orders' => 'sales', 'tickets' => 'sales', 'questions' => 'inbox',
        'ads' => 'growth', 'followups' => 'growth', 'broadcasts' => 'growth', 'content' => 'growth',
        'catalog' => 'catalog', 'knowledge' => 'catalog',
        'tasks' => 'tasks', 'approvals' => 'tasks', 'reports' => 'tasks', 'dataroom' => 'tasks', 'command' => 'tasks', 'google' => 'settings',
        'channels' => 'whatsapp', 'simulator' => 'whatsapp',
        'team' => 'team', 'settings' => 'settings',
        'accounts' => 'accounts', 'money' => 'accounts', 'salesdash' => 'sales', 'sellbird' => 'sales',
    ];

    public static function area(?string $routeName): ?string
    {
        return self::MAP[explode('.', (string) $routeName)[0]] ?? null;
    }

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if ($user) {
            if (! $user->last_seen_at || $user->last_seen_at->lt(now()->subSeconds(40))) {
                $user->forceFill(['last_seen_at' => now()])->saveQuietly();
            }
            $name = (string) $request->route()?->getName();
            $area = self::area($name);
            // Appearance and login details are personal: everyone may open Settings, the business part is checked in the controller.
            if ($area && $area !== 'settings' && $name !== 'pulse' && ! $user->allows($area)) {
                if ($request->expectsJson()) {
                    abort(403, 'Your role does not include this area.');
                }
                foreach (['office', 'inbox', 'leads', 'tasks'] as $try) {
                    if ($user->allows(self::MAP[$try])) {
                        return redirect()->route($try)->with('err', 'Your role does not include that area. Ask the Director to change your role.');
                    }
                }

                return redirect()->route('settings')->with('err', 'Your role does not include that area.');
            }
        }

        return $next($request);
    }
}
