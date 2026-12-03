<?php

namespace App\Console\Commands;

use App\Services\Backup;
use App\Services\Pharmacy;
use App\Services\PharmacyException;
use Illuminate\Console\Command;

/**
 * Take a backup of the pharmacy's data now.
 *
 *   php artisan pharmacy:backup
 *   php artisan pharmacy:backup --keep=30 --dir=D:\backups\pharmacy
 *
 * The copy is made by SQLite itself, so it is consistent while the app is running, and it is
 * opened and checked before the command says it worked.
 */
class PharmacyBackup extends Command
{
    protected $signature = 'pharmacy:backup {--keep=} {--dir=}';

    protected $description = 'Take a checked backup of the pharmacy database';

    public function handle(Backup $backup, Pharmacy $pharmacy): int
    {
        try {
            $made = $backup->create($this->option('dir') ?: null);
        } catch (PharmacyException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $deleted = $backup->prune((int) ($this->option('keep') ?: config('pharmacy.backup_keep', 14)),
            $this->option('dir') ?: null);
        $pharmacy->audit(null, 'backup', $made['name'] . ' ' . $made['bytes'] . ' bytes');

        $this->info('Backup written and checked: ' . $made['file']);
        $this->line(sprintf('  %s KB, %s', number_format($made['bytes'] / 1024, 0), $made['detail']));
        if ($deleted) $this->line('  removed ' . count($deleted) . ' older backup(s)');

        return self::SUCCESS;
    }
}
