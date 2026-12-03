<?php

namespace App\Console\Commands;

use App\Services\Backup;
use Illuminate\Console\Command;

/**
 * List the backups on this machine, newest first.
 *
 *   php artisan pharmacy:backups
 */
class PharmacyBackups extends Command
{
    protected $signature = 'pharmacy:backups {--dir=}';

    protected $description = 'List the pharmacy database backups on this machine';

    public function handle(Backup $backup): int
    {
        $rows = $backup->all($this->option('dir') ?: null);
        if (!$rows) {
            $this->warn('No backups yet. Run: php artisan pharmacy:backup');
            $this->line('Folder: ' . ($this->option('dir') ?: $backup->dir()));

            return self::SUCCESS;
        }
        $this->table(['backup', 'taken', 'size KB'],
            array_map(fn ($r) => [$r['name'], $r['at'], number_format($r['bytes'] / 1024, 0)], $rows));
        $this->line('Folder: ' . ($this->option('dir') ?: $backup->dir()));

        return self::SUCCESS;
    }
}
