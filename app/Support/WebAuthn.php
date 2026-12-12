<?php

namespace App\Support;

/**
 * Passkeys (WebAuthn) without extra packages: the browser hands us the public key (SPKI) when a passkey is made,
 * and we check each sign-in signature with OpenSSL. Fingerprint / face is required (userVerification "required").
 * Works on https sites and on http://localhost (not on a bare IP address: browsers refuse passkeys there).
 */
class WebAuthn
{
    public static function b64u(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function unb64u(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/').str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    }

    public static function rpId(): string
    {
        return strtolower(request()->getHost());
    }

    /** Browsers only allow passkeys on a domain name (localhost counts), and only on https or localhost. */
    public static function available(): bool
    {
        $host = self::rpId();
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }

        return request()->isSecure() || $host === 'localhost' || str_ends_with($host, '.localhost');
    }

    /** The address to open for passkeys when this one cannot have them (127.0.0.1 → localhost). */
    public static function altUrl(): ?string
    {
        $host = self::rpId();
        if (in_array($host, ['127.0.0.1', '::1', '[::1]'], true)) {
            return request()->getScheme().'://localhost'.(request()->getPort() && ! in_array(request()->getPort(), [80, 443]) ? ':'.request()->getPort() : '').'/login';
        }

        return null;
    }

    public static function origin(): string
    {
        return request()->getSchemeAndHttpHost();
    }

    public static function challenge(string $purpose): string
    {
        $c = random_bytes(32);
        session(['webauthn.'.$purpose => ['c' => self::b64u($c), 'at' => time()]]);

        return self::b64u($c);
    }

    /** Checks clientDataJSON: right ceremony, our challenge (used once, 5 minutes), our origin. */
    public static function checkClient(string $clientJson, string $type, string $purpose): void
    {
        $saved = session()->pull('webauthn.'.$purpose);
        $c = json_decode($clientJson, true);
        if (! is_array($c) || ($c['type'] ?? '') !== $type) {
            throw new \RuntimeException('The fingerprint answer was not for this step. Try again.');
        }
        if (! $saved || time() - (int) $saved['at'] > 300 || ! hash_equals((string) $saved['c'], (string) ($c['challenge'] ?? ''))) {
            throw new \RuntimeException('That took too long. Try again.');
        }
        if (($c['origin'] ?? '') !== self::origin()) {
            throw new \RuntimeException('This passkey belongs to another address.');
        }
    }

    /** Checks authenticator data: our site, the person was there and verified (fingerprint / face / device PIN). Returns the sign counter. */
    public static function checkAuthData(string $auth): int
    {
        if (strlen($auth) < 37 || ! hash_equals(hash('sha256', self::rpId(), true), substr($auth, 0, 32))) {
            throw new \RuntimeException('This passkey belongs to another site.');
        }
        $flags = ord($auth[32]);
        if (! ($flags & 0x01) || ! ($flags & 0x04)) {
            throw new \RuntimeException('Fingerprint or face was not confirmed.');
        }

        return unpack('N', substr($auth, 33, 4))[1];
    }

    public static function spkiToPem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n").'-----END PUBLIC KEY-----';
    }

    public static function verify(string $auth, string $clientJson, string $sig, string $pem): bool
    {
        $key = openssl_pkey_get_public($pem);

        return $key && openssl_verify($auth.hash('sha256', $clientJson, true), $sig, $key, OPENSSL_ALGO_SHA256) === 1;
    }
}
