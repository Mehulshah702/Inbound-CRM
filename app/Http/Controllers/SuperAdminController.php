<?php

namespace App\Http\Controllers;

use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Super admin portal (/superadmin): create and manage companies. It has its own login, kept in the company
 * registry. The first super admin is created by someone who knows a Director login of the main company.
 */
class SuperAdminController extends Controller
{
    private function super(): ?array
    {
        $s = Tenant::registry()['super'] ?? null;

        return is_array($s) && ! empty($s['email']) ? $s : null;
    }

    private function signedIn(Request $request): bool
    {
        $s = $this->super();

        return $s && hash_equals((string) $s['email'], (string) $request->session()->get('super_admin', ''))
            && hash_equals(substr((string) $s['password'], -16), (string) $request->session()->get('super_admin_v', ''));
    }

    public function show(Request $request)
    {
        if (! $this->signedIn($request)) {
            return view('superadmin.login', ['setup' => ! $this->super()]);
        }
        $companies = [];
        foreach (Tenant::all() as $slug => $c) {
            $companies[$slug] = $c + ['stats' => Tenant::stats($slug), 'link' => url('/c/'.$slug)];
        }
        $archived = array_filter(Tenant::all(true), fn ($c) => ! empty($c['archived']));

        return view('superadmin.index', ['companies' => $companies, 'archived' => $archived, 'super' => $this->super()]);
    }

    public function login(Request $request)
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required']);
        $s = $this->super();
        if (! $s || strcasecmp($s['email'], $data['email']) !== 0 || ! Hash::check($data['password'], $s['password'])) {
            return back()->withErrors(['email' => 'That email and password do not match.'])->onlyInput('email');
        }
        $this->remember($request, $s);

        return redirect()->route('super');
    }

    /** First super admin: proven by a Director login of the main company, so nobody else on the network can claim it. */
    public function setup(Request $request)
    {
        abort_if($this->super() !== null, 403, 'A super admin already exists.');
        $data = $request->validate([
            'director_email' => 'required|email', 'director_password' => 'required',
            'name' => 'required|max:60', 'email' => 'required|email|max:150', 'password' => 'required|min:8|max:100|confirmed',
        ]);
        $director = Tenant::run(Tenant::MAIN, fn () => \App\Models\User::where('email', $data['director_email'])->where('is_director', true)->first());
        if (! $director || ! Hash::check($data['director_password'], $director->password)) {
            return back()->withErrors(['director_email' => 'That is not a Director login of the main company.'])->onlyInput('director_email', 'name', 'email');
        }
        $reg = Tenant::registry(true);
        $reg['super'] = ['name' => $data['name'], 'email' => strtolower($data['email']), 'password' => Hash::make($data['password']), 'created_at' => now()->toDateTimeString()];
        $reg['companies'][Tenant::MAIN] = array_merge((array) ($reg['companies'][Tenant::MAIN] ?? []), [
            'name' => Tenant::run(Tenant::MAIN, fn () => \App\Pilot\Settings::get('business_name')) ?: 'Main company',
            'created_at' => $reg['companies'][Tenant::MAIN]['created_at'] ?? now()->toDateTimeString(),
        ]);
        Tenant::save($reg);
        $this->remember($request, $reg['super']);

        return redirect()->route('super')->with('ok', 'Super admin created. You can now add companies.');
    }

    private function remember(Request $request, array $s): void
    {
        $request->session()->regenerate();
        $request->session()->put('super_admin', $s['email']);
        $request->session()->put('super_admin_v', substr((string) $s['password'], -16));   // a password change signs out other sessions
    }

    public function logout(Request $request)
    {
        $request->session()->forget(['super_admin', 'super_admin_v']);
        $request->session()->regenerateToken();

        return redirect()->route('super');
    }

    private function guard(Request $request): void
    {
        abort_unless($this->signedIn($request), 403, 'Sign in to the super admin portal first.');
    }

    public function create(Request $request)
    {
        $this->guard($request);
        $data = $request->validate([
            'name' => 'required|max:120',
            'slug' => ['required', 'regex:/^[A-Za-z0-9]{2,20}$/'],
            'director_name' => 'nullable|required_with:director_email|max:60',
            'director_email' => 'nullable|email|max:150',
            'director_password' => 'nullable|required_with:director_email|min:8|max:100',
            'share_ai' => 'nullable|boolean',
        ], ['slug.regex' => 'The company code must be 2–20 letters or numbers, with no spaces.']);
        try {
            $director = ! empty($data['director_email'])
                ? ['name' => $data['director_name'], 'email' => $data['director_email'], 'password' => $data['director_password']] : null;
            $c = Tenant::create($data['name'], strtolower($data['slug']), $director, (bool) ($data['share_ai'] ?? false));
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['slug' => $e->getMessage()])->withInput($request->except('director_password'));
        }

        return redirect()->route('super')->with('ok', $c['name'].' is ready. Its people sign in at '.url('/c/'.$c['slug']).($director ? '.' : ' — the first visit sets up its Director login.'));
    }

    public function update(Request $request, string $slug)
    {
        $this->guard($request);
        abort_unless(Tenant::find($slug), 404);
        $data = $request->validate(['name' => 'nullable|max:120', 'active' => 'nullable|in:0,1']);
        $changes = array_filter(['name' => $data['name'] ?? null], fn ($v) => $v !== null && $v !== '');
        if (isset($data['active']) && $slug !== Tenant::MAIN) {
            $changes['active'] = $data['active'] === '1';
        }
        Tenant::update($slug, $changes);
        if (isset($changes['name'])) {
            Tenant::run($slug, fn () => \App\Pilot\Settings::set('business_name', $changes['name']));
        }
        $msg = isset($changes['active']) ? ($changes['active'] ? 'Turned on again.' : 'Paused. Its people cannot sign in and its AI team stops working until you turn it back on.') : 'Saved.';

        return back()->with('ok', $msg);
    }

    public function password(Request $request, string $slug)
    {
        $this->guard($request);
        abort_unless(Tenant::find($slug), 404);
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|min:8|max:100']);
        $ok = Tenant::run($slug, function () use ($data) {
            $user = \App\Models\User::where('email', $data['email'])->first();
            if (! $user) {
                return false;
            }
            $user->forceFill(['password' => Hash::make($data['password']), 'remember_token' => Str::random(60)])->save();

            return true;
        });

        return back()->with($ok ? 'ok' : 'err', $ok ? 'Password changed for '.$data['email'].'.' : 'No login with that email in this company.');
    }

    /** Opens the company as its Director in this browser, through a one-time link that works for one minute. */
    public function enter(Request $request, string $slug)
    {
        $this->guard($request);
        abort_unless(Tenant::find($slug), 404);
        $token = Str::random(48);
        $userId = Tenant::run($slug, function () use ($token) {
            $u = \App\Models\User::where('is_director', true)->orderBy('id')->first();
            if ($u) {
                Cache::put('pilot-enter-'.$token, $u->id, 60);
            }

            return $u?->id;
        });
        if (! $userId) {
            return redirect('/c/'.$slug);   // no Director yet: the company's first-run setup
        }

        return redirect('/c/'.$slug.'?t='.$token);
    }

    public function archive(Request $request, string $slug)
    {
        $this->guard($request);
        $c = Tenant::find($slug);
        abort_unless($c && $slug !== Tenant::MAIN, 404);
        $request->validate(['confirm' => 'required|in:'.$slug], ['confirm.in' => 'Type the company code exactly to archive it.']);
        Tenant::archive($slug);

        return back()->with('ok', $c['name'].' was archived. Its database is kept in database/companies/archive.');
    }

    public function me(Request $request)
    {
        $this->guard($request);
        $data = $request->validate(['current' => 'required', 'email' => 'required|email|max:150', 'password' => 'nullable|min:8|max:100|confirmed']);
        $reg = Tenant::registry(true);
        if (! Hash::check($data['current'], $reg['super']['password'])) {
            return back()->with('err', 'Your current password is not right.');
        }
        $reg['super']['email'] = strtolower($data['email']);
        if (! empty($data['password'])) {
            $reg['super']['password'] = Hash::make($data['password']);
        }
        Tenant::save($reg);
        $this->remember($request, $reg['super']);

        return back()->with('ok', 'Your super admin login was updated.');
    }
}
