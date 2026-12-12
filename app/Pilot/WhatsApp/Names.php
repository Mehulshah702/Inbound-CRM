<?php

namespace App\Pilot\WhatsApp;

use App\Models\Contact;
use Illuminate\Support\Facades\DB;

/**
 * Which name to show for a WhatsApp contact, like WhatsApp Web:
 *   1. a name typed in Pilot (never overwritten),
 *   2. the name saved in the phone's contacts,
 *   3. the person's own WhatsApp name.
 */
class Names
{
    /** Names sent by the gateway: [{ phone, name (saved on the phone), notify (their WhatsApp name) }]. */
    public static function apply(array $list): int
    {
        $n = 0;
        foreach ($list as $c) {
            $phone = preg_replace('/\D+/', '', (string) ($c['phone'] ?? ''));
            if (strlen($phone) < 8) {
                continue;
            }
            $key = Inbound::phoneKey($phone);
            $saved = self::clean($c['name'] ?? null);
            $wa = self::clean($c['notify'] ?? $c['verified'] ?? null);
            if (! $saved && ! $wa) {
                continue;
            }
            $row = DB::table('wa_names')->where('phone_key', $key)->first();
            $values = array_filter(['saved_name' => $saved, 'wa_name' => $wa]);
            if ($row) {
                DB::table('wa_names')->where('id', $row->id)->update($values + ['updated_at' => now()]);
            } else {
                DB::table('wa_names')->insert($values + ['phone_key' => $key, 'created_at' => now(), 'updated_at' => now()]);
            }
            if ($contact = Contact::where('phone_key', $key)->first()) {
                $n += self::update($contact, $saved, $wa) ? 1 : 0;
            }
        }

        return $n;
    }

    /** Sets the names on a contact; the shown name follows the order above. */
    public static function update(Contact $contact, ?string $saved, ?string $wa): bool
    {
        $changes = array_filter(['saved_name' => $saved, 'wa_name' => $wa]);
        if ($contact->name_source !== 'user') {
            if ($saved && $contact->name !== $saved) {
                $changes += ['name' => $saved, 'name_source' => 'phone'];
            } elseif (! $saved && ! $contact->saved_name && $wa && (! $contact->name || $contact->name_source === 'wa' || ($contact->name_source === null && $contact->name === $contact->wa_name))) {
                $changes += ['name' => $wa, 'name_source' => 'wa'];
            }
        }
        $changes = array_filter($changes, fn ($v, $k) => $contact->{$k} !== $v, ARRAY_FILTER_USE_BOTH);
        if (! $changes) {
            return false;
        }
        $contact->update($changes);

        return true;
    }

    /** Known names for a phone that has no contact yet. */
    public static function known(string $phoneKey): ?object
    {
        return DB::table('wa_names')->where('phone_key', $phoneKey)->first();
    }

    private static function clean($v): ?string
    {
        $v = trim(preg_replace('/\s+/u', ' ', (string) $v));

        return $v === '' || preg_match('/^\+?[\d\s()-]+$/', $v) ? null : mb_substr($v, 0, 120);
    }
}
