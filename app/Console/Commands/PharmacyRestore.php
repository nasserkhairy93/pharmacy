<?php

namespace App\Console\Commands;

use App\Services\Backup;
use App\Services\Pharmacy;
use App\Services\PharmacyException;
use Illuminate\Console\Command;

/**
 * Put a backup back. Close the app first: this replaces the database file.
 *
 *   php artisan pharmacy:backups                                  (list what you have)
 *   php artisan pharmacy:restore storage/app/backups/pharmacy-20261203-213000.sqlite
 *
 * The file is opened and checked before anything is touched, and the database that was live is
 * kept beside it as *.before-restore-<time>, so a restore by mistake can be undone the same way.
 */
class PharmacyRestore extends Command
{
    protected $signature = 'pharmacy:restore {file} {--force}';

    protected $description = 'Restore the pharmacy database from a backup file';

    public function handle(Backup $backup, Pharmacy $pharmacy): int
    {
        $file = (string) $this->argument('file');
        $check = $backup->check($file);
        if (!$check['ok']) {
            $this->error('This file cannot be used as a backup: ' . $check['detail']);

            return self::FAILURE;
        }
        if (!$this->option('force') && !$this->confirm('This replaces the current data with ' . basename($file) . '. Continue?', false)) {
            $this->line('Nothing changed.');

            return self::FAILURE;
        }

        try {
            $done = $backup->restore($file);
        } catch (PharmacyException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $pharmacy->audit(null, 'restore', basename($file));
        $this->info('Restored: ' . $done['database']);
        $this->line('  ' . $done['detail']);
        if ($done['safety_copy']) $this->line('  the database that was there before is kept at ' . $done['safety_copy']);

        return self::SUCCESS;
    }
}
