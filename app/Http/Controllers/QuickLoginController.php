<?php

namespace App\Http\Controllers;

use App\Models\Passkey;
use App\Models\User;
use App\Pilot\Log;
use App\Support\WebAuthn;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

/** Quick sign-in on the lock screen: a passcode, or a passkey (fingerprint / face). Plus setting them up in Settings → Security. */
class QuickLoginController extends Controller
{
    private const MAX_FAILS = 5;

    // ------------------------------------------------------------------ lock screen

    public function pin(Request $request)
    {
        $d = $request->validate(['email' => 'required|email', 'pin' => 'required|digits_between:4,8']);
        $u = User::where('email', $d['email'])->first();
        if (! $u || ! $u->pin_hash) {
            return response()->json(['error' => 'Passcode is not set up for this account. Use your password.'], 422);
        }
        if ($u->pin_locked_until && $u->pin_locked_until->isFuture()) {
            return response()->json(['error' => 'Too many wrong tries. Use your password, or wait until '.$u->pin_locked_until->format('g:i A').'.', 'locked' => true], 423);
        }
        if (! Hash::check($d['pin'], $u->pin_hash)) {
            $fails = $u->pin_fails + 1;
            $u->forceFill(['pin_fails' => $fails >= self::MAX_FAILS ? 0 : $fails, 'pin_locked_until' => $fails >= self::MAX_FAILS ? now()->addMinutes(15) : null])->save();
            $left = self::MAX_FAILS - $fails;

            return response()->json(['error' => $left > 0 ? 'Wrong passcode. '.$left.' tr'.($left === 1 ? 'y' : 'ies').' left.' : 'Too many wrong tries. Passcode is locked for 15 minutes; use your password.', 'locked' => $left <= 0], 422);
        }
        $u->forceFill(['pin_fails' => 0, 'pin_locked_until' => null])->save();

        return $this->signIn($request, $u, 'passcode');
    }

    public function passkeyOptions(Request $request)
    {
        if (! WebAuthn::available()) {
            return response()->json(['error' => 'Fingerprint and face sign-in need a secure address.', 'alt' => WebAuthn::altUrl()], 422);
        }
        $email = (string) $request->input('email');
        $u = $email !== '' ? User::where('email', $email)->first() : null;
        $allow = $u ? Passkey::where('user_id', $u->id)->pluck('credential_id')->map(fn ($id) => ['type' => 'public-key', 'id' => $id])->values() : [];
        if ($u && ! count($allow)) {
            return response()->json(['error' => 'No fingerprint or face is set up for this account on any device yet. Sign in with your password, then add it in Settings → Security.'], 422);
        }

        return response()->json(['challenge' => WebAuthn::challenge('get'), 'rpId' => WebAuthn::rpId(), 'allow' => $allow, 'timeout' => 60000]);
    }

    public function passkey(Request $request)
    {
        $d = $request->validate(['id' => 'required|string|max:400', 'clientDataJSON' => 'required|string|max:4000', 'authenticatorData' => 'required|string|max:4000', 'signature' => 'required|string|max:2000']);
        try {
            $key = Passkey::where('credential_id', $d['id'])->first();
            if (! $key) {
                throw new \RuntimeException('This fingerprint or face is not set up in Pilot on this device.');
            }
            $client = WebAuthn::unb64u($d['clientDataJSON']);
            $auth = WebAuthn::unb64u($d['authenticatorData']);
            WebAuthn::checkClient($client, 'webauthn.get', 'get');
            $count = WebAuthn::checkAuthData($auth);
            if (! WebAuthn::verify($auth, $client, WebAuthn::unb64u($d['signature']), $key->public_key)) {
                throw new \RuntimeException('The fingerprint or face could not be confirmed.');
            }
            if ($key->sign_count > 0 && $count > 0 && $count <= $key->sign_count) {
                throw new \RuntimeException('This passkey looks copied. Sign in with your password and add it again.');
            }
            $key->update(['sign_count' => $count, 'last_used_at' => now()]);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return $this->signIn($request, $key->user, 'fingerprint / face');
    }

    private function signIn(Request $request, User $u, string $how)
    {
        Auth::login($u, true);
        $request->session()->regenerate();
        Log::add($u->agent, 'login', $u->name.' signed in with '.$how);
        AuthController::rememberCookies($u);

        return response()->json(['ok' => true, 'url' => redirect()->intended(route('office'))->getTargetUrl()]);
    }

    // ------------------------------------------------------------------ Settings → Security

    public function setPin(Request $request)
    {
        $d = $request->validate(['current_password' => 'required|string', 'pin' => 'required|digits_between:4,8|confirmed']);
        $u = $request->user();
        if (! Hash::check($d['current_password'], $u->password)) {
            return response()->json(['error' => 'Your current password is not right.'], 422);
        }
        if (preg_match('/^(\d)\1+$/', $d['pin']) || str_contains('0123456789', $d['pin']) || str_contains('9876543210', $d['pin'])) {
            return response()->json(['error' => 'Pick a passcode that is not all the same digit or a simple run like 12345.'], 422);
        }
        $u->forceFill(['pin_hash' => Hash::make($d['pin']), 'pin_length' => strlen($d['pin']), 'pin_fails' => 0, 'pin_locked_until' => null])->save();

        return response()->json(['ok' => true, 'length' => strlen($d['pin'])]);
    }

    public function removePin(Request $request)
    {
        $request->user()->forceFill(['pin_hash' => null, 'pin_length' => null, 'pin_fails' => 0, 'pin_locked_until' => null])->save();

        return response()->json(['ok' => true]);
    }

    public function registerOptions(Request $request)
    {
        if (! WebAuthn::available()) {
            return response()->json(['error' => 'Fingerprint and face need a secure address. Open Pilot at '.(WebAuthn::altUrl() ? preg_replace('#/login$#', '', WebAuthn::altUrl()) : 'an https address').' and add it there.', 'alt' => WebAuthn::altUrl()], 422);
        }
        $u = $request->user();

        return response()->json([
            'challenge' => WebAuthn::challenge('create'), 'rp' => ['id' => WebAuthn::rpId(), 'name' => 'Pilot Business Suite'],
            'user' => ['id' => WebAuthn::b64u('pilot-user-'.$u->id), 'name' => $u->email, 'displayName' => $u->name],
            'exclude' => Passkey::where('user_id', $u->id)->pluck('credential_id')->map(fn ($id) => ['type' => 'public-key', 'id' => $id])->values(),
        ]);
    }

    public function register(Request $request)
    {
        $d = $request->validate(['id' => 'required|string|max:400', 'clientDataJSON' => 'required|string|max:4000', 'authenticatorData' => 'required|string|max:8000',
            'publicKey' => 'required|string|max:4000', 'alg' => 'required|integer', 'name' => 'nullable|string|max:120']);
        if (! in_array((int) $d['alg'], [-7, -257], true)) {
            return response()->json(['error' => 'This device uses a kind of key Pilot does not support yet.'], 422);
        }
        try {
            WebAuthn::checkClient(WebAuthn::unb64u($d['clientDataJSON']), 'webauthn.create', 'create');
            WebAuthn::checkAuthData(WebAuthn::unb64u($d['authenticatorData']));
            $pem = WebAuthn::spkiToPem(WebAuthn::unb64u($d['publicKey']));
            if (! openssl_pkey_get_public($pem)) {
                throw new \RuntimeException('The device sent a key Pilot could not read.');
            }
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
        if (Passkey::where('credential_id', $d['id'])->exists()) {
            return response()->json(['error' => 'This device is already added.'], 422);
        }
        $k = Passkey::create(['user_id' => $request->user()->id, 'credential_id' => $d['id'], 'public_key' => $pem, 'alg' => (int) $d['alg'], 'name' => $d['name'] ?: 'This device']);
        Log::add($request->user()->agent, 'login', $request->user()->name.' added fingerprint / face sign-in ('.$k->name.')');

        return response()->json(['ok' => true, 'keys' => $this->keys($request)]);
    }

    public function removeKey(Request $request, Passkey $passkey)
    {
        abort_unless($passkey->user_id === $request->user()->id, 403);
        $passkey->delete();

        return response()->json(['ok' => true, 'keys' => $this->keys($request)]);
    }

    private function keys(Request $request): array
    {
        return Passkey::where('user_id', $request->user()->id)->latest('id')->get()->map(fn ($k) => ['id' => $k->id, 'name' => $k->name, 'added' => $k->created_at?->format('d M Y'),
            'used' => $k->last_used_at?->diffForHumans()])->all();
    }
}
