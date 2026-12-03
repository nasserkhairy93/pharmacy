<?php

namespace App\Services;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The first time the app opens on a machine there is nothing yet: no tables, no catalog, no user.
 * This creates all three, and keeps the admin password just long enough for the login screen to
 * show it once. After the first sign-in the password is gone from the database.
 *
 * The web version does the same thing from the command line (`php artisan pharmacy:init`), so this
 * only runs when the tables are missing.
 */
class FirstRun
{
    public const PASSWORD_KEY = 'first_run_password';
    public const ADMIN = 'admin';

    /** No pharmacy tables yet: a brand new machine. */
    public function isFresh(): bool
    {
        return !Schema::hasTable('ph_users');
    }

    /**
     * Create the schema, load the catalog, create the admin. Returns the password it made, or null
     * when the app was already set up.
     */
    public function setup(?string $catalog = null, bool $withCatalog = true): ?string
    {
        if (!$this->isFresh()) {
            return null;
        }

        Artisan::call('migrate', ['--force' => true]);

        $password = Str::password(10, symbols: false);
        $args = ['--admin' => self::ADMIN, '--password' => $password];
        if (!$withCatalog) {
            $args['--skip-catalog'] = true;
        } elseif ($catalog !== null) {
            $args['--catalog'] = $catalog;
        }
        Artisan::call('pharmacy:init', $args);

        $this->remember($password);

        return $password;
    }

    /** Keep the password for the login screen. */
    public function remember(string $password): void
    {
        DB::table('ph_settings')->updateOrInsert(['key' => self::PASSWORD_KEY], ['value' => $password]);
    }

    /** The credentials to show once, or null when there is nothing to show. */
    public function pending(): ?array
    {
        if (!Schema::hasTable('ph_settings')) {
            return null;
        }
        $row = DB::table('ph_settings')->where('key', self::PASSWORD_KEY)->first();

        return $row ? ['username' => self::ADMIN, 'password' => (string) $row->value] : null;
    }

    /** The first sign-in has happened: the password is not shown again. */
    public function clear(): void
    {
        if (Schema::hasTable('ph_settings')) {
            DB::table('ph_settings')->where('key', self::PASSWORD_KEY)->delete();
        }
    }
}
