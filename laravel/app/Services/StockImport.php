<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Opening stock from the pharmacy's own Excel sheet.
 *
 *   preview($file)                reads the sheet, matches every row to the catalog, and writes a
 *                                 report with the rows that need a human decision. Nothing is imported.
 *   commit($file, $fixed)         imports the confident rows (plus any drug_id the user filled into the
 *                                 report's review sheet) as one purchase "OPENING-STOCK".
 *
 * Quantities are counted in strips. The sheet columns are the ones the pharmacy already uses:
 * B item name, C whole boxes, D loose strips, E total strips, F box price, G price per strip,
 * I expiry date, J note. Selling prices are never changed by an import.
 */
class StockImport
{
    public const INVOICE = 'OPENING-STOCK';

    public function __construct(private Pharmacy $ph) {}

    public function reportPath(): string
    {
        $dir = storage_path('app/imports');
        if (!is_dir($dir)) mkdir($dir, 0775, true);

        return $dir . '/stock_import_report.xlsx';
    }

    /** Tokens used to match a sheet line to a catalog name: words and numbers, no punctuation. */
    public static function tokens(string $text): array
    {
        $text = mb_strtoupper(str_replace('-', ' ', $text), 'UTF-8');
        $text = str_replace(['MCG', 'MG'], [' MCG ', ' MG '], $text);
        preg_match_all('/[A-Z]+|\d+(?:\.\d+)?/', $text, $m);

        return $m[0];
    }

    public function preview(string $file): array
    {
        $rows = $this->readSheet($file);
        [$good, $review, $unmatched] = $this->classify($rows);
        $report = $this->writeReport($good, $review, $unmatched);

        return ['file' => $file, 'rows' => count($rows), 'matched' => count($good),
            'review' => count($review), 'unmatched' => count($unmatched),
            'report' => $report, 'sample' => array_slice(array_map(fn ($r) => [
                'row' => $r['row'], 'name' => $r['name'], 'qty' => $r['total'], 'cost' => $r['cost'],
                'expiry' => $r['expiry'], 'drug' => $r['drug']['name_en'] ?? null,
                'problems' => $r['problems'],
            ], array_merge($good, $review, $unmatched)), 0, 12)];
    }

    public function commit(string $file, string $fixed, array $me): array
    {
        if (DB::selectOne('SELECT id FROM purchases WHERE supplier_invoice_no=?', [self::INVOICE])) {
            throw new PharmacyException('Opening stock was already imported (OPENING-STOCK exists). Nothing changed.', 409);
        }
        $rows = $this->readSheet($file);
        [$good, $review, $unmatched] = $this->classify($rows);
        $extra = $this->readFixes($fixed);
        $used = [];
        foreach (array_merge($review, $unmatched) as $r) {
            $drugId = $extra[$r['row']] ?? null;
            if (!$drugId) continue;
            $drug = DB::selectOne('SELECT * FROM drugs WHERE id=?', [$drugId]);
            if (!$drug) continue;
            if (!$r['total'] || $r['total'] <= 0 || $r['cost'] === null || !$r['expiry']) continue;
            $r['drug'] = $this->ph->drugOut($drug);
            $used[] = $r;
        }
        $import = array_merge($good, $used);
        if (!$import) throw new PharmacyException('Nothing to import: no row is matched to a drug.', 422);

        $result = DB::transaction(function () use ($import, $me, $rows) {
            $sup = DB::selectOne('SELECT * FROM suppliers WHERE name=?', ['Opening stock']);
            $supplierId = $sup ? (int) $sup->id : (function () {
                DB::insert('INSERT INTO suppliers(name,phone) VALUES(?,?)', ['Opening stock', '']);

                return (int) DB::getPdo()->lastInsertId();
            })();
            $ref = $this->ph->nextRef('P');
            DB::insert('INSERT INTO purchases(ref,supplier_id,supplier_invoice_no,invoice_date,total_cents,created_by,at) VALUES(?,?,?,?,0,?,?)',
                [$ref, $supplierId, self::INVOICE, Pharmacy::today(), (int) $me['id'], Pharmacy::now()]);
            $purchaseId = (int) DB::getPdo()->lastInsertId();
            $total = 0;
            $count = 0;
            foreach ($import as $r) {
                $qty = (int) round((float) $r['total']);
                if ($qty <= 0) continue;
                $cost = Pharmacy::money($r['cost']);
                $expiry = Pharmacy::expiry(substr((string) $r['expiry'], 0, 7));
                DB::insert('INSERT INTO batches(drug_id,batch_no,expiry,qty_on_hand,cost_cents) VALUES(?,?,?,?,?)',
                    [$r['drug']['id'], 'OPENING', $expiry, $qty, $cost]);
                $batchId = (int) DB::getPdo()->lastInsertId();
                $spb = $r['spb'] !== null ? (int) round((float) $r['spb']) : null;
                if ($spb && $spb >= 1 && empty($r['drug']['strips_per_box'])) {
                    DB::update('UPDATE drugs SET strips_per_box=? WHERE id=?', [$spb, $r['drug']['id']]);
                }
                $note = 'opening stock, qty in strips' . ($r['note'] !== '' ? ', sheet note: ' . $r['note'] : '');
                DB::insert('INSERT INTO stock_movements(at,type,drug_id,batch_id,qty,unit_price_cents,unit_cost_cents,ref,party,note,purchase_id,sale_id,returns_movement_id,user_id) VALUES(?,?,?,?,?,0,?,?,?,?,?,NULL,NULL,?)',
                    [Pharmacy::now(), 'purchase', $r['drug']['id'], $batchId, $qty, $cost, self::INVOICE, 'Opening stock', mb_substr($note, 0, 255), $purchaseId, (int) $me['id']]);
                $total += $cost * $qty;
                $count++;
            }
            DB::update('UPDATE purchases SET total_cents=? WHERE id=?', [$total, $purchaseId]);
            $this->ph->audit((int) $me['id'], 'import_stock', self::INVOICE . ' ' . $count);

            return ['ref' => $ref, 'imported' => $count, 'total' => $total,
                'skipped' => count($rows) - $count];
        });

        return $result;
    }

    /** Read the first sheet into rows with the numbers and the problems we can already see. */
    public function readSheet(string $file): array
    {
        if (!is_file($file)) throw new PharmacyException('File not found: ' . $file, 404);
        $sheet = IOFactory::load($file)->getSheet(0)->toArray(null, true, false, false);
        $rows = [];
        foreach ($sheet as $i => $r) {
            if ($i === 0) continue;
            $r = array_pad($r, 12, null);
            $name = trim((string) ($r[1] ?? ''));
            if ($name === '') continue;
            $num = fn ($v) => is_numeric($v) ? (float) $v : null;
            $boxes = $num($r[2] ?? null);
            $loose = $num($r[3] ?? null);
            $total = $num($r[4] ?? null);
            $boxPrice = $num($r[5] ?? null);
            $stripPrice = $num($r[6] ?? null);
            $problems = [];
            $expiry = $r[8] ?? null;
            if ($expiry instanceof \DateTimeInterface) {
                $expiry = $expiry->format('Y-m-d');
            } elseif (is_numeric($expiry)) {
                $expiry = date('Y-m-d', (int) round(((float) $expiry - 25569) * 86400));
            } elseif (is_string($expiry) && $expiry !== '') {
                $ts = strtotime($expiry);
                $expiry = $ts ? date('Y-m-d', $ts) : null;
            } else {
                $expiry = null;
            }
            if (!$expiry) $problems[] = 'no valid expiry date';
            $note = trim((string) ($r[9] ?? ''));
            $spb = ($boxes && $total !== null) ? ($total - ($loose ?? 0)) / $boxes : null;
            if ($spb === null && $boxPrice && $stripPrice) $spb = round($boxPrice / $stripPrice);
            if ($spb !== null && abs($spb - round($spb)) > 1e-9) $problems[] = 'strips do not divide into whole boxes';
            $cost = $stripPrice;
            if ($cost === null && $boxPrice && $spb) $cost = round($boxPrice / $spb, 2);
            if ($cost === null) {
                $problems[] = 'no strip price';
            } elseif ($spb && $boxPrice && abs($boxPrice / $spb - $cost) > 0.5) {
                $problems[] = sprintf('strip price %g does not match box price %g / %g strips = %.2f', $cost, $boxPrice, $spb, $boxPrice / $spb);
            }
            if ($total === null || $total <= 0) $problems[] = 'no total strips';
            $rows[] = ['row' => $i + 1, 'name' => $name, 'boxes' => $boxes, 'loose' => $loose, 'total' => $total,
                'box_price' => $boxPrice, 'cost' => $cost, 'spb' => $spb, 'expiry' => $expiry, 'note' => $note,
                'problems' => $problems, 'drug' => null, 'cands' => []];
        }

        return $rows;
    }

    private function index(): array
    {
        $idx = [];
        foreach (DB::select('SELECT id, name_en, price_cents FROM drugs WHERE active=1') as $d) {
            $idx[] = ['drug' => ['id' => (int) $d->id, 'name_en' => $d->name_en, 'price' => (int) $d->price_cents],
                'tokens' => array_flip(self::tokens($d->name_en))];
        }

        return $idx;
    }

    private function classify(array $rows): array
    {
        $idx = $this->index();
        $good = [];
        $review = [];
        $unmatched = [];
        foreach ($rows as $r) {
            [$drug, $cands] = $this->match($r, $idx);
            $r['drug'] = $drug;
            $r['cands'] = $cands;
            if ($drug && $r['total'] > 0 && $r['cost'] !== null && $r['expiry']) {
                $good[] = $r;
            } elseif ($drug || $cands) {
                $review[] = $r;
            } else {
                $unmatched[] = $r;
            }
        }

        return [$good, $review, $unmatched];
    }

    /** A row matches a drug when every word of the sheet line appears in the catalog name, and the price agrees. */
    private function match(array $row, array $idx): array
    {
        $want = self::tokens($row['name']);
        if (!$want) return [null, []];
        $set = array_flip($want);
        $cands = [];
        foreach ($idx as $d) {
            $ok = true;
            foreach ($set as $t => $_) {
                if (!isset($d['tokens'][$t])) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) $cands[] = $d['drug'];
        }
        if ($row['box_price'] !== null) {
            $byPrice = array_values(array_filter($cands, fn ($d) => abs($d['price'] / 100 - $row['box_price']) < 0.01));
            if (count($byPrice) === 1) return [$byPrice[0], $cands];
            if ($byPrice) $cands = $byPrice;
        }
        if (count($cands) === 1) return [$cands[0], $cands];
        if ($cands) {
            usort($cands, fn ($a, $b) => count(self::tokens($a['name_en'])) <=> count(self::tokens($b['name_en'])));

            return [null, array_slice($cands, 0, 5)];
        }
        // no full match: suggest by word overlap, never auto-import
        $scored = [];
        foreach ($idx as $d) {
            $overlap = count(array_intersect_key($set, $d['tokens']));
            if ($overlap) $scored[] = [$overlap / max(1, count($set) + count($d['tokens']) - $overlap), $d['drug']];
        }
        usort($scored, fn ($a, $b) => $b[0] <=> $a[0]);

        return [null, array_map(fn ($x) => $x[1], array_slice($scored, 0, 3))];
    }

    /** The drug_id column the user filled in the report's review sheet. */
    private function readFixes(string $fixed): array
    {
        if ($fixed === '' || !is_file($fixed)) return [];
        $out = [];
        $sheet = IOFactory::load($fixed)->getSheetByName('review');
        if (!$sheet) return [];
        foreach ($sheet->toArray(null, true, false, false) as $i => $r) {
            if ($i === 0) continue;
            if (!empty($r[0]) && !empty($r[1])) $out[(int) $r[0]] = (int) $r[1];
        }

        return $out;
    }

    private function writeReport(array $good, array $review, array $unmatched): string
    {
        $wb = new Spreadsheet();
        $ws = $wb->getActiveSheet()->setTitle('review');
        $ws->fromArray(['sheet_row', 'drug_id (fill to import)', 'item in your sheet', 'box price', 'total strips',
            'expiry', 'note', 'problems', 'option 1', 'option 2', 'option 3', 'option 4', 'option 5'], null, 'A1');
        $row = 2;
        foreach (array_merge($review, $unmatched) as $r) {
            $opts = array_map(fn ($d) => $d['id'] . ' | ' . $d['name_en'] . ' | ' . number_format($d['price'] / 100, 2), $r['cands']);
            $line = [$r['row'], $r['drug']['id'] ?? null, $r['name'], $r['box_price'], $r['total'], $r['expiry'],
                $r['note'], implode('; ', $r['problems']) . ($r['cands'] ? '' : 'not found in catalog')];
            foreach (array_pad($opts, 5, null) as $opt) $line[] = $opt;
            $ws->fromArray($line, null, 'A' . $row++);
        }
        $ws2 = $wb->createSheet()->setTitle('matched');
        $ws2->fromArray(['sheet_row', 'item in your sheet', 'catalog name', 'catalog price', 'total strips',
            'cost per strip', 'expiry', 'note', 'problems'], null, 'A1');
        $row = 2;
        foreach ($good as $r) {
            $ws2->fromArray([$r['row'], $r['name'], $r['drug']['name_en'], $r['drug']['price'] / 100, $r['total'],
                $r['cost'], $r['expiry'], $r['note'], implode('; ', $r['problems'])], null, 'A' . $row++);
        }
        $path = $this->reportPath();
        (new Xlsx($wb))->save($path);

        return $path;
    }
}
