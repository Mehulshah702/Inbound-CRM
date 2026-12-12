<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Pilot\Settings;
use App\Pilot\Team;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function show()
    {
        if (! User::exists()) {
            return redirect()->route('setup');
        }

        if (Auth::check()) {
            return redirect()->route('office');
        }
        if (\App\Support\Ui::companyUi() === 'studio') {
            // Lock screen: the last person who signed in on this computer (kept in an encrypted cookie).
            $last = json_decode((string) request()->cookie('pilot_last'), true);
            $last = is_array($last) && ! empty($last['email']) && ! request()->boolean('switch') ? $last : null;

            $who = $last ? User::where('email', $last['email'])->first() : null;
            $quick = ['pin' => $who && $who->pin_hash ? (int) $who->pin_length : 0, 'pin_locked' => $who && $who->pin_locked_until && $who->pin_locked_until->isFuture(),
                'keys' => $who ? \App\Models\Passkey::where('user_id', $who->id)->count() : 0,
                'secure' => \App\Support\WebAuthn::available(), 'alt' => \App\Support\WebAuthn::altUrl()];

            return view('auth.login-lock', ['last' => $last, 'style' => \App\Support\Ui::companyStyle(), 'quick' => $quick]);
        }

        return view('auth.login');
    }

    /** First run: the business is empty, so the first person creates their own Director login and names the company. */
    public function setup()
    {
        return User::exists() ? redirect()->route('login') : view('auth.setup');
    }

    public function setupSave(Request $request)
    {
        abort_if(User::exists(), 403, 'This business is already set up.');
        $data = $request->validate([
            'company' => 'required|max:120', 'name' => 'required|max:60', 'email' => 'required|email|max:150',
            'password' => 'required|min:8|max:100|confirmed',
        ]);
        $user = User::create(['name' => $data['name'], 'email' => $data['email'], 'password' => Hash::make($data['password'])]);
        Settings::set('business_name', $data['company']);
        Team::bootstrapOffice();   // makes this login the Director, with full access and a seat on the floor
        Auth::login($user, true);
        $request->session()->regenerate();
        \Illuminate\Support\Facades\Cookie::queue(self::companyCookie(\App\Support\Tenant::current()));

        return redirect()->route('team')->with('ok', "Welcome, {$user->name}. {$data['company']} is ready — start by adding your first office.");
    }

    public function login(Request $request)
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required']);
        if (Auth::attempt($data, true)) {
            $request->session()->regenerate();

            self::rememberCookies(Auth::user());

            return redirect()->intended(route('office'));
        }

        return back()->withErrors(['email' => 'That email and password do not match.'])->onlyInput('email');
    }

    /** After any sign-in: remember the company and who signed in on this computer (for the lock screen). */
    public static function rememberCookies(User $u): void
    {
        $last = json_encode(['email' => $u->email, 'name' => $u->name, 'role' => $u->is_director ? 'Director' : ($u->role?->name ?? 'Team member'),
            'color' => $u->agent?->color ?? '#0E9F9E', 'company' => \App\Pilot\Settings::get('business_name')]);
        \Illuminate\Support\Facades\Cookie::queue(self::companyCookie(\App\Support\Tenant::current()));
        \Illuminate\Support\Facades\Cookie::queue(cookie('pilot_last', $last, 60 * 24 * 365, null, null, null, true, false, 'lax'));
    }

    /** Remembers which company this browser signs in to (a year; the code is not secret). */
    public static function companyCookie(string $slug)
    {
        return cookie(\App\Support\Tenant::COOKIE, $slug, 60 * 24 * 365, null, null, null, true, false, 'lax');
    }

    /** /c/<code>: the link a company's people use. Picks that company, then shows its login (or its first-run setup). */
    public function company(Request $request, string $slug)
    {
        $company = \App\Support\Tenant::find($slug);
        abort_if(! $company, 404, 'There is no company with that code.');
        $cookie = self::companyCookie($company['slug']);
        // One-time link from the super admin portal: sign in as this company's Director.
        if ($request->filled('t') && ($id = \Illuminate\Support\Facades\Cache::pull('pilot-enter-'.$request->query('t')))) {
            Auth::loginUsingId($id, true);
            $request->session()->regenerate();

            return redirect()->route('office')->withCookie($cookie);
        }

        return redirect()->route('login')->withCookie($cookie);
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
