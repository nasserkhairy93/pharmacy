<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/** Writing off expired stock: a numbered document, the shelf comes down with it, and it can be printed. */
class DestructionTest extends PharmacyBase
{
    public function test_the_expired_batches_on_the_shelf_are_the_candidates(): void
    {
        $this->admin();
        $old = $this->drug('OLD DRUG 20 TABS', 2000);
        $new = $this->drug('FRESH DRUG 20 TABS', 2000);
        $this->buy($old, 5, '2025-06', '10.00', 'OLD1');
        $this->buy($new, 5, '2028-06', '10.00', 'NEW1');

        $rows = $this->api('destroy_candidates')['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame('OLD DRUG 20 TABS', $rows[0]['name_en']);
        $this->assertSame(5, $rows[0]['qty_on_hand']);
        $this->assertSame(5000, $rows[0]['value']);
    }

    public function test_a_document_takes_the_stock_off_the_shelf_and_carries_its_value(): void
    {
        $this->admin();
        $d = $this->drug('EXPIRED 30 CAPS', 3000);
        $this->buy($d, 12, '2025-03', '12.50', 'B1');
        $batch = (int) DB::selectOne('SELECT id FROM batches WHERE drug_id=?', [$d])->id;

        $doc = $this->api('destroy_save', ['reason' => 'expired', 'witness' => 'محمد', 'note' => 'إتلاف شهري',
            'lines' => [['batch_id' => $batch, 'qty' => 10]]]);

        $this->assertStringStartsWith('D-', $doc['ref']);
        $this->assertSame(1, $doc['items']);
        $this->assertSame(10, $doc['qty']);
        $this->assertSame(12500, $doc['value']);
        $this->assertSame('محمد', $doc['witness']);
        $this->assertSame(2, $this->onHand($d), 'the rest stays on the shelf');
        $this->assertSame(-10, $this->ledgerSum($d) - 12, 'the write-off is a stock movement of its own');
        $this->assertSame('destroy', DB::selectOne("SELECT type FROM stock_movements WHERE type='destroy'")->type);
        $this->assertNotNull(DB::selectOne("SELECT id FROM audit_log WHERE action='destroy' AND detail LIKE ?", [$doc['ref'] . '%']));
    }

    public function test_a_batch_that_is_still_good_is_not_written_off_as_expired(): void
    {
        $this->admin();
        $d = $this->drug('GOOD 20 TABS', 2000);
        $this->buy($d, 5, '2028-01', '10.00');
        $batch = (int) DB::selectOne('SELECT id FROM batches WHERE drug_id=?', [$d])->id;

        $this->api('destroy_save', ['reason' => 'expired', 'lines' => [['batch_id' => $batch, 'qty' => 5]]], 422);
        $this->assertSame(5, $this->onHand($d));
    }

    public function test_a_damaged_batch_can_be_written_off_even_before_it_expires(): void
    {
        $this->admin();
        $d = $this->drug('BROKEN 20 TABS', 2000);
        $this->buy($d, 6, '2028-01', '10.00');
        $batch = (int) DB::selectOne('SELECT id FROM batches WHERE drug_id=?', [$d])->id;

        $doc = $this->api('destroy_save', ['reason' => 'damaged', 'lines' => [['batch_id' => $batch, 'qty' => 2]]]);
        $this->assertSame(2, $doc['qty']);
        $this->assertSame(4, $this->onHand($d));
    }

    public function test_you_cannot_write_off_more_than_the_batch_holds(): void
    {
        $this->admin();
        $d = $this->drug('SHORT 20 TABS', 2000);
        $this->buy($d, 3, '2025-01', '10.00');
        $batch = (int) DB::selectOne('SELECT id FROM batches WHERE drug_id=?', [$d])->id;

        $this->api('destroy_save', ['reason' => 'expired', 'lines' => [['batch_id' => $batch, 'qty' => 9]]], 409);
        $this->assertSame(3, $this->onHand($d));
        $this->assertSame(0, (int) DB::selectOne('SELECT COUNT(*) c FROM destructions')->c);
    }

    public function test_the_document_list_and_one_document_come_back_with_their_lines(): void
    {
        $this->admin();
        $a = $this->drug('ONE 20 TABS', 2000);
        $b = $this->drug('TWO 20 TABS', 2000);
        $this->buy($a, 4, '2025-01', '10.00', 'A');
        $this->buy($b, 6, '2025-02', '10.00', 'B');
        $ids = array_map(fn ($r) => (int) $r->id, DB::select('SELECT id FROM batches ORDER BY id'));

        $doc = $this->api('destroy_save', ['reason' => 'expired', 'lines' => [
            ['batch_id' => $ids[0], 'qty' => 4], ['batch_id' => $ids[1], 'qty' => 6]]]);
        $this->assertSame(2, $doc['items']);
        $this->assertSame(10, $doc['qty']);
        $this->assertCount(2, $doc['lines']);
        $this->assertSame('ONE 20 TABS', $doc['lines'][0]['name_en']);

        $list = $this->api('destroy_list')['rows'];
        $this->assertCount(1, $list);
        $this->assertSame($doc['ref'], $list[0]['ref']);
        $this->assertSame(10000, $list[0]['value']);
        $this->assertSame($doc['id'], $this->api('destroy_get', ['id' => $doc['id']])['id']);
    }

    public function test_a_cashier_cannot_write_stock_off(): void
    {
        $this->admin();
        $d = $this->drug('LOCKED 20 TABS', 2000);
        $this->buy($d, 5, '2025-01', '10.00');
        $batch = (int) DB::selectOne('SELECT id FROM batches WHERE drug_id=?', [$d])->id;
        $this->cashier();

        $this->api('destroy_save', ['reason' => 'expired', 'lines' => [['batch_id' => $batch, 'qty' => 5]]], 403);
        $this->assertSame(5, $this->onHand($d));
    }
}
