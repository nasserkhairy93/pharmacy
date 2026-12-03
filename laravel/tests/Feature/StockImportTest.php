<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The opening-stock Excel import, run on a sheet built here so the real pharmacy file is never
 * part of the repository or the test run. Column layout is the pharmacy's own:
 * B name, C boxes, D loose strips, E total strips, F box price, G strip price, I expiry, J note.
 */
class StockImportTest extends PharmacyBase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $f) { @unlink($f); }
        parent::tearDown();
    }

    private function sheet(array $rows): string
    {
        $wb = new Spreadsheet();
        $ws = $wb->getActiveSheet();
        $ws->fromArray(['', 'Item', 'Boxes', 'Loose', 'Total strips', 'Box price', 'Strip price', '', 'Expiry', 'Note'], null, 'A1');
        $line = 2;
        foreach ($rows as $r) { $ws->fromArray($r, null, 'A' . $line++); }
        $path = sys_get_temp_dir() . '/pharmacy-import-' . uniqid() . '.xlsx';
        (new Xlsx($wb))->save($path);
        $this->files[] = $path;

        return $path;
    }

    private function fixedFile(array $map): string
    {
        $wb = new Spreadsheet();
        $ws = $wb->getActiveSheet()->setTitle('review');
        $ws->fromArray(['sheet_row', 'drug_id (fill to import)'], null, 'A1');
        $line = 2;
        foreach ($map as $row => $drugId) { $ws->fromArray([$row, $drugId], null, 'A' . $line++); }
        $path = sys_get_temp_dir() . '/pharmacy-fixed-' . uniqid() . '.xlsx';
        (new Xlsx($wb))->save($path);
        $this->files[] = $path;

        return $path;
    }

    public function test_a_preview_classifies_every_row_and_imports_nothing(): void
    {
        $this->admin();
        $panadol = $this->drug('PANADOL 500MG 20 TAB', 10000);
        $this->drug('AMOXIL 500MG 20 CAP', 6000);
        $file = $this->sheet([
            ['1', 'PANADOL 500MG 20 TAB', 10, 0, 200, 100, 5, null, '2027-06-30', ''],
            ['2', 'AMOXIL 500MG 20 CAP', 2, 5, 45, 60, 3, null, '', 'مراجعة'],
            ['3', 'XYZABC SYRUP 100 ML', null, null, 5, null, 3, null, '2027-01-31', ''],
        ]);

        $r = $this->api('import_preview', ['file' => $file]);
        $this->assertSame(3, $r['rows']);
        $this->assertSame(1, $r['matched']);
        $this->assertSame(1, $r['review'], 'a matched row with a problem waits for a human');
        $this->assertSame(1, $r['unmatched'], 'a row the catalog does not know is never imported');
        $this->assertFileExists($r['report']);
        $this->assertSame(0, $this->onHand($panadol), 'a preview must not move stock');
        $this->assertSame(0, (int) DB::selectOne('SELECT COUNT(*) c FROM purchases')->c);
    }

    public function test_the_report_lists_the_rows_that_need_a_decision(): void
    {
        $this->admin();
        $this->drug('PANADOL 500MG 20 TAB', 10000);
        $this->drug('AMOXIL 500MG 20 CAP', 6000);
        $file = $this->sheet([
            ['1', 'PANADOL 500MG 20 TAB', 10, 0, 200, 100, 5, null, '2027-06-30', ''],
            ['2', 'AMOXIL 500MG 20 CAP', 2, 5, 45, 60, 3, null, '', 'مراجعة'],
            ['3', 'XYZABC SYRUP 100 ML', null, null, 5, null, 3, null, '2027-01-31', ''],
        ]);

        $r = $this->api('import_preview', ['file' => $file]);
        $wb = \PhpOffice\PhpSpreadsheet\IOFactory::load($r['report']);

        $this->assertNotNull($wb->getSheetByName('review'));
        $this->assertNotNull($wb->getSheetByName('matched'));
        $review = $wb->getSheetByName('review')->toArray(null, true, false, false);
        $this->assertCount(3, $review, 'header plus the two rows that need a decision');
        $rows = array_map(fn ($x) => (int) $x[0], array_slice($review, 1));
        sort($rows);
        $this->assertSame([3, 4], $rows, 'the matched row is not in the review sheet');
        $matched = $wb->getSheetByName('matched')->toArray(null, true, false, false);
        $this->assertSame('PANADOL 500MG 20 TAB', $matched[1][2]);
    }

    public function test_a_commit_imports_the_confident_rows_as_one_purchase(): void
    {
        $this->admin();
        $panadol = $this->drug('PANADOL 500MG 20 TAB', 10000);
        $this->drug('AMOXIL 500MG 20 CAP', 6000);
        $file = $this->sheet([
            ['1', 'PANADOL 500MG 20 TAB', 10, 0, 200, 100, 5, null, '2027-06-30', ''],
            ['2', 'AMOXIL 500MG 20 CAP', 2, 5, 45, 60, 3, null, '', 'مراجعة'],
        ]);

        $r = $this->api('import_commit', ['file' => $file]);

        $this->assertSame(1, $r['imported']);
        $this->assertSame(100000, $r['total'], '200 strips at 5.00 = 1000.00');
        $this->assertSame(200, $this->onHand($panadol));
        $this->assertSame(200, $this->ledgerSum($panadol));
        $batch = DB::selectOne('SELECT * FROM batches WHERE drug_id=?', [$panadol]);
        $this->assertSame('2027-06-30', $batch->expiry, 'an expiry month is kept to the last day of that month');
        $this->assertSame(500, (int) $batch->cost_cents);
        $this->assertSame('OPENING-STOCK', DB::selectOne('SELECT supplier_invoice_no s FROM purchases')->s);
        $this->assertSame(10000, (int) DB::selectOne('SELECT price_cents p FROM drugs WHERE id=?', [$panadol])->p,
            'an import never changes a selling price');
    }

    public function test_the_opening_stock_can_only_be_imported_once(): void
    {
        $this->admin();
        $panadol = $this->drug('PANADOL 500MG 20 TAB', 10000);
        $file = $this->sheet([['1', 'PANADOL 500MG 20 TAB', 10, 0, 200, 100, 5, null, '2027-06-30', '']]);

        $this->api('import_commit', ['file' => $file]);
        $this->api('import_commit', ['file' => $file], 409);
        $this->assertSame(200, $this->onHand($panadol), 'the refused second import changed nothing');
    }

    public function test_a_row_the_user_fixed_in_the_report_is_imported(): void
    {
        $this->admin();
        $target = $this->drug('SOMETHING ELSE 5 ML', 3000);
        $file = $this->sheet([['1', 'XYZABC SYRUP 100 ML', null, null, 5, null, 3, null, '2027-01-31', '']]);

        $preview = $this->api('import_preview', ['file' => $file]);
        $this->assertSame(0, $preview['matched']);
        $this->assertSame(1, $preview['review'] + $preview['unmatched']);

        $r = $this->api('import_commit', ['file' => $file, 'fixed' => $this->fixedFile([2 => $target])]);
        $this->assertSame(1, $r['imported']);
        $this->assertSame(5, $this->onHand($target));
    }

    public function test_nothing_to_import_is_refused_without_writing(): void
    {
        $this->admin();
        $file = $this->sheet([['1', 'XYZABC SYRUP 100 ML', null, null, 5, null, 3, null, '2027-01-31', '']]);

        $this->api('import_commit', ['file' => $file], 422);
        $this->assertSame(0, (int) DB::selectOne('SELECT COUNT(*) c FROM purchases')->c);
    }

    public function test_a_missing_file_is_reported(): void
    {
        $this->admin();
        $this->api('import_preview', ['file' => '/tmp/does-not-exist.xlsx'], 404);
    }
}
