<?php

namespace App\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Companies. Each company has its own database and its own folder for files, so one company can never see
 * another's leads, chats or settings. The business that was here before companies existed is "main": it keeps
 * database/database.sqlite and storage/app exactly as they were.
 *
 * The list of companies and the super admin login live in database/companies/companies.json.
 * Other companies use database/companies/<slug>.sqlite and storage/app/companies/<slug>/.
 */
class Tenant
{
    public const MAIN = 'main';
    public const COOKIE = 'pilot_co';

    private static string $current = self::MAIN;
    private static ?string $mainDb = null;
    private static ?string $mainFiles = null;
    private static ?string $mainCache = null;
    private static ?array $registry = null;

    // ---------------------------------------------------------------- registry

    public static function dir(): string
    {
        return database_path('companies');
    }

    private static function file(): string
    {
        return self::dir().DIRECTORY_SEPARATOR.'companies.json';
    }

    /** Everything in the registry: ['companies' => [slug => [...]], 'super' => [...]]. */
    public static function registry(bool $fresh = false): array
    {
        if (self::$registry === null || $fresh) {
            $data = is_file(self::file()) ? json_decode((string) @file_get_contents(self::file()), true) : null;
            self::$registry = is_array($data) ? $data : [];
            self::$registry['companies'] = (array) (self::$registry['companies'] ?? []);
        }

        return self::$registry;
    }

    public static function save(array $registry): void
    {
        if (! is_dir(self::dir())) {
            @mkdir(self::dir(), 0775, true);
        }
        $tmp = self::file().'.tmp';
        file_put_contents($tmp, json_encode($registry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
        @rename($tmp, self::file()) || (copy($tmp, self::file()) && @unlink($tmp));
        self::$registry = $registry;
    }

    /** All companies, main first. Each: slug, name, active, created_at (+ archived ones only when asked). */
    public static function all(bool $withArchived = false): array
    {
        $list = [self::MAIN => self::mainEntry()];
        foreach (self::registry()['companies'] as $slug => $c) {
            if ($slug === self::MAIN || (! $withArchived && ! empty($c['archived']))) {
                continue;
            }
            $list[$slug] = ['slug' => $slug] + $c;
        }

        return $list;
    }

    public static function active(): array
    {
        return array_filter(self::all(), fn ($c) => ! empty($c['active']));
    }

    public static function find(?string $slug): ?array
    {
        $slug = strtolower(trim((string) $slug));

        return $slug === '' ? null : (self::all()[$slug] ?? null);
    }

    /** True once a second company exists: only then do login pages ask which company. */
    public static function many(): bool
    {
        return count(self::active()) > 1;
    }

    private static function mainEntry(): array
    {
        $c = (array) (self::registry()['companies'][self::MAIN] ?? []);

        return ['slug' => self::MAIN, 'name' => $c['name'] ?? 'Main company', 'active' => true, 'created_at' => $c['created_at'] ?? null, 'main' => true];
    }

    public static function validSlug(string $slug): bool
    {
        return (bool) preg_match('/^[a-z0-9]{2,20}$/', $slug) && ! in_array($slug, [self::MAIN, 'admin', 'super', 'superadmin', 'archive', 'pilot'], true);
    }

    // ---------------------------------------------------------------- switching

    public static function current(): string
    {
        return self::$current;
    }

    public static function isMain(): bool
    {
        return self::$current === self::MAIN;
    }

    public static function dbPath(string $slug): string
    {
        self::remember();

        return $slug === self::MAIN ? self::$mainDb : self::dir().DIRECTORY_SEPARATOR.$slug.'.sqlite';
    }

    public static function filesRoot(?string $slug = null): string
    {
        self::remember();
        $slug ??= self::$current;

        return $slug === self::MAIN ? self::$mainFiles : storage_path('app'.DIRECTORY_SEPARATOR.'companies'.DIRECTORY_SEPARATOR.$slug);
    }

    /** Path of a stored file (a path saved in the database, like "whatsapp/12/photo.jpg") for this company. */
    public static function files(string $relative = ''): string
    {
        return rtrim(self::filesRoot(), '/\\').($relative === '' ? '' : DIRECTORY_SEPARATOR.ltrim($relative, '/\\'));
    }

    private static function remember(): void
    {
        if (self::$mainDb === null) {
            self::$mainDb = (string) config('database.connections.sqlite.database');
            self::$mainFiles = (string) config('filesystems.disks.local.root');
            self::$mainCache = (string) config('cache.stores.file.path');
        }
    }

    /** Point the database, file storage, cache and settings at one company. */
    public static function switchTo(string $slug): void
    {
        self::remember();
        if ($slug !== self::MAIN && ! isset(self::registry()['companies'][$slug])) {
            $slug = self::MAIN;
        }
        if ($slug === self::$current && config('database.connections.sqlite.database') === self::dbPath($slug)) {
            return;
        }
        self::$current = $slug;
        config([
            'database.connections.sqlite.database' => self::dbPath($slug),
            'filesystems.disks.local.root' => self::filesRoot($slug),
            'cache.stores.file.path' => $slug === self::MAIN ? self::$mainCache : self::$mainCache.DIRECTORY_SEPARATOR.'co-'.$slug,
        ]);
        if ($slug !== self::MAIN && ! is_dir(self::filesRoot($slug))) {
            @mkdir(self::filesRoot($slug), 0775, true);
        }
        DB::purge('sqlite');
        Storage::forgetDisk('local');
        try {
            app('cache')->forgetDriver('file');
        } catch (\Throwable $e) {
        }
        \App\Pilot\Settings::flush();
        \App\Pilot\Team::flush();
        \App\Pilot\Pipeline::flush();
    }

    /** Run something for one company, then go back to the one that was active. */
    public static function run(string $slug, callable $fn)
    {
        $before = self::$current;
        self::switchTo($slug);
        try {
            return $fn();
        } finally {
            self::switchTo($before);
        }
    }

    /** Settings the WhatsApp gateway shares across companies always come from main's database. */
    public static function mainSettings(array $keys): array
    {
        self::remember();
        config(['database.connections.pilot_main' => ['database' => self::$mainDb] + config('database.connections.sqlite')]);
        try {
            return DB::connection('pilot_main')->table('settings')->whereIn('key', $keys)->pluck('value', 'key')->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function setMainSetting(string $key, $value): void
    {
        self::mainSettings([]);
        DB::connection('pilot_main')->table('settings')->updateOrInsert(['key' => $key], ['value' => $value, 'updated_at' => now(), 'created_at' => now()]);
    }

    // ---------------------------------------------------------------- database updates

    private static function migrationCount(): int
    {
        return count(glob(database_path('migrations/*.php')) ?: []);
    }

    /** Bring a company's database up to date when the app has new migrations (cheap check, runs at most once per update). */
    public static function ensureMigrated(string $slug): void
    {
        if ($slug === self::MAIN) {
            // Main is updated by the launcher at start-up. If new code arrived without a restart (a Mac update),
            // the first page brings the database up to date itself instead of failing on a missing table.
            $stamp = storage_path('pilot-migrations.txt');
            $want = self::migrationCount();
            if ((int) @file_get_contents($stamp) !== $want) {
                self::migrate(self::MAIN);
                @file_put_contents($stamp, (string) $want);
            }

            return;
        }
        $reg = self::registry();
        $want = self::migrationCount();
        if ((int) ($reg['companies'][$slug]['migrations'] ?? 0) === $want && is_file(self::dbPath($slug))) {
            return;
        }
        self::migrate($slug);
    }

    public static function migrate(string $slug): void
    {
        $path = self::dbPath($slug);
        if (! is_file($path)) {
            @mkdir(dirname($path), 0775, true);
            touch($path);
        }
        $lock = fopen($path.'.lock', 'c');
        flock($lock, LOCK_EX);
        try {
            self::run($slug, function () use ($slug) {
                Artisan::call('migrate', ['--force' => true]);
                if (! \App\Models\Role::exists()) {
                    Artisan::call('db:seed', ['--force' => true]);
                }
            });
            $reg = self::registry(true);
            if ($slug !== self::MAIN && isset($reg['companies'][$slug])) {
                $reg['companies'][$slug]['migrations'] = self::migrationCount();
                self::save($reg);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    // ---------------------------------------------------------------- managing companies

    /**
     * Create a company with its own empty database. With a director, that person can log in straight away;
     * without one, the first visit shows the usual first-run setup.
     */
    public static function create(string $name, string $slug, ?array $director = null, bool $shareAi = false): array
    {
        $slug = strtolower(trim($slug));
        if (! self::validSlug($slug)) {
            throw new \InvalidArgumentException('The company code must be 2–20 small letters or numbers.');
        }
        $reg = self::registry(true);
        if (isset($reg['companies'][$slug])) {
            throw new \InvalidArgumentException('That company code is already used.');
        }
        if (is_file(self::dbPath($slug))) {
            throw new \InvalidArgumentException('A database for that company code already exists. Pick another code.');
        }
        $reg['companies'][$slug] = ['name' => $name, 'active' => true, 'created_at' => now()->toDateTimeString(), 'migrations' => 0];
        self::save($reg);

        $ai = $shareAi ? self::run(self::MAIN, fn () => array_intersect_key(\App\Pilot\Settings::all(), array_flip(['ai_provider', 'ai_api_key', 'ai_model']))) : [];
        self::migrate($slug);
        self::run($slug, function () use ($name, $director, $ai) {
            \App\Pilot\Settings::set('business_name', $name);
            foreach ($ai as $k => $v) {
                if ((string) $v !== '') {
                    \App\Pilot\Settings::set($k, $v);
                }
            }
            if ($director) {
                $user = \App\Models\User::create(['name' => $director['name'], 'email' => $director['email'], 'password' => \Illuminate\Support\Facades\Hash::make($director['password'])]);
                \App\Pilot\Team::bootstrapOffice();
                $user->refresh();
            }
        });

        return self::find($slug);
    }

    public static function update(string $slug, array $changes): void
    {
        $reg = self::registry(true);
        if ($slug === self::MAIN) {
            $reg['companies'][self::MAIN] = array_merge((array) ($reg['companies'][self::MAIN] ?? []), array_intersect_key($changes, ['name' => 1]));
        } elseif (isset($reg['companies'][$slug])) {
            $reg['companies'][$slug] = array_merge($reg['companies'][$slug], array_intersect_key($changes, ['name' => 1, 'active' => 1]));
        }
        self::save($reg);
    }

    /** Take a company out of use. Its database is moved to database/companies/archive, never deleted. */
    public static function archive(string $slug): void
    {
        if ($slug === self::MAIN) {
            throw new \InvalidArgumentException('The main company cannot be archived.');
        }
        $reg = self::registry(true);
        if (! isset($reg['companies'][$slug])) {
            return;
        }
        DB::purge('sqlite');
        $dir = self::dir().DIRECTORY_SEPARATOR.'archive';
        @mkdir($dir, 0775, true);
        $stamp = date('Ymd-His');
        foreach (['', '-wal', '-shm'] as $suffix) {
            if (is_file(self::dbPath($slug).$suffix)) {
                @rename(self::dbPath($slug).$suffix, $dir.DIRECTORY_SEPARATOR.$slug.'-'.$stamp.'.sqlite'.$suffix);
            }
        }
        @unlink(self::dbPath($slug).'.lock');
        $reg['companies'][$slug]['archived'] = $stamp;
        $reg['companies'][$slug]['active'] = false;
        // Free the code for reuse; the archived entry keeps its history under a new key.
        $reg['companies'][$slug.'-'.$stamp] = $reg['companies'][$slug];
        unset($reg['companies'][$slug]);
        self::save($reg);
    }

    /** Numbers for the super admin list. */
    public static function stats(string $slug): array
    {
        try {
            return self::run($slug, fn () => [
                'users' => \App\Models\User::count(),
                'leads' => \App\Models\Lead::count(),
                'open' => \App\Models\Lead::whereNotIn('stage', ['won', 'lost'])->count(),
                'chats' => \App\Models\Conversation::count(),
                'numbers' => \App\Models\Channel::where('is_active', true)->count(),
                'business' => \App\Pilot\Settings::get('business_name') ?: null,
                'setup' => \App\Models\User::exists(),
            ]);
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /** The company a WhatsApp session belongs to: "pilot-12" is main, "pilot-acme-12" is company "acme". */
    public static function fromSession(string $session): string
    {
        return preg_match('/^pilot-([a-z0-9]{2,20})-\d+$/', $session, $m) && isset(self::registry()['companies'][$m[1]]) ? $m[1] : self::MAIN;
    }

    public static function sessionPrefix(): string
    {
        return self::isMain() ? 'pilot-' : 'pilot-'.self::$current.'-';
    }
}
