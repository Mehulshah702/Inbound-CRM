<?php

namespace App\Pilot;

use Illuminate\Http\Request;

/**
 * The data center (Data room) is locked with a passcode. The default is 95748; the Director can change it in Settings.
 * Unlocking lasts 30 minutes for that login, and needs the "datacenter" ability of the role.
 */
class DataCenter
{
    public const DEFAULT_CODE = '95748';

    public const MINUTES = 30;

    public static function check(string $code): bool
    {
        $stored = (string) Settings::get('datacenter_code');

        return $stored === '' ? hash_equals(self::DEFAULT_CODE, $code) : password_verify($code, $stored);
    }

    public static function isDefault(): bool
    {
        return (string) Settings::get('datacenter_code') === '';
    }

    public static function setCode(string $code): void
    {
        Settings::set('datacenter_code', password_hash($code, PASSWORD_DEFAULT));
    }

    public static function open(Request $request): bool
    {
        return (int) $request->session()->get('datacenter_until', 0) > time();
    }

    public static function unlock(Request $request): void
    {
        $request->session()->put('datacenter_until', time() + self::MINUTES * 60);
    }

    public static function lock(Request $request): void
    {
        $request->session()->forget('datacenter_until');
    }

    public static function minutesLeft(Request $request): int
    {
        return max(0, (int) ceil(((int) $request->session()->get('datacenter_until', 0) - time()) / 60));
    }
}
