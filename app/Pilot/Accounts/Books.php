<?php

namespace App\Pilot\Accounts;

use Illuminate\Support\Facades\DB;

/**
 * Ledger Books (the accounting app) keeps one JSON database per Pilot company, in the `ledger_books` table.
 * The app itself (resources/accounts/ledger-books.html) reads and writes it; Pilot only reads it here,
 * to show balances, remind about unpaid bills, find past buyers and fill the sales dashboard.
 *
 * Shape (same as the app's backup file): {companies:[{id,name,state,gstin,…}], active, settings, data:{<companyId>:{parties,products,pis,invoices,purchases,payments,creditNotes,debitNotes,journals,…}}}
 */
class Books
{
    private static ?array $cache = null;

    public static function row(): ?object
    {
        return DB::table('ledger_books')->orderBy('id')->first();
    }

    public static function db(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $row = self::row();

        return self::$cache = $row ? (json_decode($row->data, true) ?: []) : [];
    }

    /** The stored JSON exactly as the app wrote it (PHP arrays would turn empty {} into [] and break the app). */
    public static function raw(): ?string
    {
        return self::row()->data ?? null;
    }

    public static function version(): int
    {
        return (int) (self::row()->version ?? 0);
    }

    /** Save the whole database. Returns the new version, or null when someone saved a newer copy since $base. */
    public static function save(string $json, int $base, string $by): ?int
    {
        return DB::transaction(function () use ($json, $base, $by) {
            $row = DB::table('ledger_books')->orderBy('id')->lockForUpdate()->first();
            if ($row && (int) $row->version !== $base) {
                return null;
            }
            if ($row) {
                DB::table('ledger_books')->where('id', $row->id)->update(['data' => $json, 'version' => $base + 1, 'updated_by' => $by, 'updated_at' => now()]);
            } else {
                DB::table('ledger_books')->insert(['data' => $json, 'version' => 1, 'updated_by' => $by, 'created_at' => now(), 'updated_at' => now()]);
            }
            self::$cache = null;

            return $row ? $base + 1 : 1;
        });
    }

    public static function flush(): void
    {
        self::$cache = null;
    }

    /** The books of the company that is open in Ledger Books (most firms keep one). */
    public static function data(): array
    {
        $db = self::db();
        $id = $db['active'] ?? ($db['companies'][0]['id'] ?? null);
        $d = $id ? ($db['data'][$id] ?? []) : [];
        foreach (['parties', 'products', 'pis', 'invoices', 'purchases', 'payments', 'creditNotes', 'debitNotes', 'journals'] as $k) {
            $d[$k] = (array) ($d[$k] ?? []);
        }

        return $d;
    }

    public static function company(): array
    {
        $db = self::db();
        $id = $db['active'] ?? null;
        foreach ((array) ($db['companies'] ?? []) as $c) {
            if (($c['id'] ?? null) === $id) {
                return $c;
            }
        }

        return (array) ($db['companies'][0] ?? []);
    }

    public static function dueDays(): int
    {
        return (int) (self::db()['settings']['defaultDueDays'] ?? 30);
    }

    public static function phoneKey(?string $phone): string
    {
        $d = preg_replace('/\D+/', '', (string) $phone);

        return strlen($d) >= 10 ? substr($d, -10) : $d;
    }

    public static function partyByPhone(?string $phone): ?array
    {
        $k = self::phoneKey($phone);
        if (strlen($k) < 10) {
            return null;
        }
        foreach (self::data()['parties'] as $p) {
            if (self::phoneKey($p['phone'] ?? '') === $k) {
                return $p;
            }
        }

        return null;
    }

    /** What the party owes (positive) or is owed (negative), exactly as the app's own partyBalance(). */
    public static function balance(string $partyId): float
    {
        $d = self::data();
        $p = collect($d['parties'])->firstWhere('id', $partyId);
        if (! $p) {
            return 0;
        }
        $b = (float) ($p['openingBalance'] ?? 0);
        foreach ($d['invoices'] as $x) { if (($x['partyId'] ?? '') === $partyId) { $b += (float) ($x['total'] ?? 0); } }
        foreach ($d['purchases'] as $x) { if (($x['partyId'] ?? '') === $partyId) { $b -= (float) ($x['total'] ?? 0); } }
        foreach ($d['creditNotes'] as $x) { if (($x['partyId'] ?? '') === $partyId) { $b -= (float) ($x['total'] ?? 0); } }
        foreach ($d['debitNotes'] as $x) { if (($x['partyId'] ?? '') === $partyId) { $b += (float) ($x['total'] ?? 0); } }
        foreach ($d['payments'] as $x) { if (($x['partyId'] ?? '') === $partyId) { $b += ($x['type'] ?? '') === 'in' ? -(float) $x['amount'] : (float) $x['amount']; } }
        foreach ($d['journals'] as $j) { foreach ((array) ($j['lines'] ?? []) as $l) { if (($l['partyId'] ?? '') === $partyId) { $b += (float) ($l['debit'] ?? 0) - (float) ($l['credit'] ?? 0); } } }

        return round($b, 2);
    }

    /**
     * Money customers owe, oldest bill first. Payments are set against the oldest invoices (FIFO), so each row says
     * which bills are still open and how many days past the due date the oldest one is.
     * [{party, phone, balance, bills:[{id, number, date, total, open, due, overdue_days}], oldest_overdue}]
     */
    public static function receivables(): array
    {
        $d = self::data();
        $days = self::dueDays();
        $out = [];
        foreach ($d['parties'] as $p) {
            if (($p['type'] ?? 'customer') === 'supplier') {
                continue;
            }
            $bal = self::balance($p['id']);
            if ($bal <= 0.5) {
                continue;
            }
            $bills = collect($d['invoices'])->where('partyId', $p['id'])->sortByDesc('date')->values();
            $left = $bal;
            $open = [];
            foreach ($bills as $iv) {          // newest first: the balance is made of the most recent bills
                if ($left <= 0.5) {
                    break;
                }
                $amt = min($left, (float) ($iv['total'] ?? 0));
                $left -= $amt;
                $due = \Carbon\Carbon::parse($iv['date'] ?? now())->addDays($days);
                $open[] = ['id' => $iv['id'], 'number' => $iv['number'] ?? '', 'date' => $iv['date'] ?? null, 'total' => (float) ($iv['total'] ?? 0), 'open' => round($amt, 2),
                    'due' => $due->toDateString(), 'overdue_days' => $due->isPast() ? (int) $due->diffInDays(now()) : 0];
            }
            $open = array_reverse($open);
            $out[] = ['party_id' => $p['id'], 'party' => $p['name'] ?? '', 'phone' => $p['phone'] ?? '', 'balance' => $bal, 'bills' => $open,
                'opening_part' => round(max(0, $left), 2), 'oldest_overdue' => $open ? max(array_column($open, 'overdue_days')) : 0];
        }
        usort($out, fn ($a, $b) => $b['oldest_overdue'] <=> $a['oldest_overdue'] ?: $b['balance'] <=> $a['balance']);

        return $out;
    }

    /** Sales invoices in a date range (Y-m-d strings). */
    public static function invoices(?string $from = null, ?string $to = null): array
    {
        return array_values(array_filter(self::data()['invoices'], fn ($x) => (! $from || ($x['date'] ?? '') >= $from) && (! $to || ($x['date'] ?? '') <= $to)));
    }

    /** Who bought what, for reorder reminders: [{phone, party, product, date, qty}] newest per phone+product. */
    public static function purchasesByCustomer(): array
    {
        $d = self::data();
        $parties = collect($d['parties'])->keyBy('id');
        $seen = [];
        foreach ($d['invoices'] as $iv) {
            $p = $parties[$iv['partyId'] ?? ''] ?? null;
            if (! $p || ! self::phoneKey($p['phone'] ?? '')) {
                continue;
            }
            foreach ((array) ($iv['items'] ?? []) as $it) {
                $key = self::phoneKey($p['phone']).'|'.mb_strtolower(trim($it['name'] ?? ''));
                if (! isset($seen[$key]) || ($iv['date'] ?? '') > $seen[$key]['date']) {
                    $seen[$key] = ['phone' => $p['phone'], 'party' => $p['name'] ?? '', 'product' => $it['name'] ?? '', 'date' => $iv['date'] ?? '', 'qty' => (float) ($it['qty'] ?? 0), 'invoice' => $iv['number'] ?? ''];
                }
            }
        }

        return array_values($seen);
    }

    public static function money(float $n): string
    {
        $neg = $n < 0;
        $n = abs(round($n));
        $s = (string) $n;
        if (strlen($s) > 3) {
            $last = substr($s, -3);
            $rest = substr($s, 0, -3);
            $s = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest).','.$last;
        }

        return ($neg ? '-' : '').'₹'.$s;
    }
}
