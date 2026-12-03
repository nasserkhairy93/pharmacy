<?php

namespace App\Console\Commands;

use App\Services\Pharmacy;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * First run: load the drug catalog and create the admin user.
 *
 *   php artisan pharmacy:init
 *   php artisan pharmacy:init --catalog=../data/drug_catalog.csv.gz --password=...
 *
 * The password is printed once. It is not stored anywhere, so write it down or pass your own.
 */
class PharmacyInit extends Command
{
    protected $signature = 'pharmacy:init {--admin=admin} {--password=} {--catalog=} {--skip-catalog}';

    protected $description = 'Load the drug catalog and create the first admin user';

    public function handle(Pharmacy $ph): int
    {
        $catalog = $this->option('catalog') ?: base_path('../data/drug_catalog.csv.gz');
        if (!$this->option('skip-catalog')) {
            if (!is_file($catalog)) {
                $this->warn('Catalog file not found: ' . $catalog . ' (skip with --skip-catalog)');
            } else {
                $n = $ph->importCatalog($catalog);
                $this->info('Catalog: added ' . $n . ' drugs (total ' . $ph->catalogCount() . ')');
            }
        }

        $username = (string) $this->option('admin');
        $password = (string) $this->option('password');
        if ($password === '') $password = Str::password(10, symbols: false);
        $id = $ph->createFirstAdmin($username, $password);
        if ($id === null) {
            $this->info('A user already exists, so no admin was created.');

            return self::SUCCESS;
        }
        $this->info('');
        $this->info('  Login:    ' . $username);
        $this->info('  Password: ' . $password);
        $this->info('  (shown once: change it from "حسابي" after the first sign-in)');
        $this->info('');

        return self::SUCCESS;
    }
}
