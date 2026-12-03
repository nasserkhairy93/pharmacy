<?php

namespace App\Console\Commands;

use App\Services\PharmacyException;
use App\Services\StockImport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Opening stock from the pharmacy's Excel sheet.
 *
 *   php artisan pharmacy:import-stock stock.xlsx                 (preview + report, imports nothing)
 *   php artisan pharmacy:import-stock stock.xlsx --commit         (import the matched rows)
 *   php artisan pharmacy:import-stock stock.xlsx --commit --fixed=report.xlsx
 *        (also import the rows where you filled drug_id in the report's review sheet)
 */
class PharmacyImportStock extends Command
{
    protected $signature = 'pharmacy:import-stock {file} {--commit} {--fixed=}';

    protected $description = 'Preview or import opening stock from an Excel sheet';

    public function handle(StockImport $import): int
    {
        $file = (string) $this->argument('file');
        try {
            $preview = $import->preview($file);
        } catch (PharmacyException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info(sprintf('Sheet rows: %d   matched: %d   need review: %d   not found: %d',
            $preview['rows'], $preview['matched'], $preview['review'], $preview['unmatched']));
        $this->info('Report: ' . $preview['report']);

        if (!$this->option('commit')) {
            $this->info('Preview only, nothing imported. Run again with --commit to import.');

            return self::SUCCESS;
        }

        $admin = DB::selectOne("SELECT * FROM ph_users WHERE role='admin' AND active=1 ORDER BY id");
        if (!$admin) {
            $this->error('No admin user yet: run php artisan pharmacy:init first.');

            return self::FAILURE;
        }
        try {
            $r = $import->commit($file, (string) $this->option('fixed'), ['id' => (int) $admin->id]);
        } catch (PharmacyException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info(sprintf('Imported %d items as %s, total cost %s, skipped %d.',
            $r['imported'], $r['ref'], number_format($r['total'] / 100, 2), $r['skipped']));

        return self::SUCCESS;
    }
}
