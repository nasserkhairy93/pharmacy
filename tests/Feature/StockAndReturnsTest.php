<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/** Returns, stocktake adjustments, alerts and the day report. */
class StockAndReturnsTest extends PharmacyBase
{
    public function test_a_customer_return_is_bounded_by_what_was_sold_and_not_yet_returned(): void
    {
        $this->admin();
        $d = $this->drug('RETURN CHECK 20 TAB', 1000);
        $this->buy($d, 10, '2027-01', '5.00');
        $s = $this->sell([['drug_id' => $d, 'qty' => 4]]);
        $line = $s['lines'][0]['id'];

        $this->api('return_customer', ['sale_movement_id' => $line, 'qty' => 3]);
        $this->assertSame(1, $this->api('sale_get', ['id' => $s['id']])['returnable'][$line]);

        $this->api('return_customer', ['sale_movement_id' => $line, 'qty' => 2], 422);
        $this->api('return_customer', ['sale_movement_id' => $line, 'qty' => 1]);
        $this->api('return_customer', ['sale_movement_id' => $line, 'qty' => 1], 422);

        $this->assertSame(10, $this->onHand($d), 'everything came back');
        $this->assertSame(0, $this->api('sale_get', ['id' => $s['id']])['returnable'][$line]);
    }

    public function test_a_return_puts_the_units_back_in_the_same_batch(): void
    {
        $this->admin();
        $d = $this->drug('BATCH RETURN 20 TAB', 1000);
        $this->buy($d, 2, '2026-12', '5.00', 'A');
        $this->buy($d, 5, '2027-06', '5.00', 'B');
        $s = $this->sell([['drug_id' => $d, 'qty' => 4]]);
        $first = $s['lines'][0];
        $this->assertSame('2026-12-31', $first['expiry']);

        $this->api('return_customer', ['sale_movement_id' => $first['id'], 'qty' => 2]);
        $this->assertSame(2, $this->batchQty($d, '2026-12-31'), 'the returned units go back to their own batch');
        $this->assertSame(3, $this->batchQty($d, '2027-06-30'));
    }

    public function test_a_supplier_return_cannot_exceed_the_batch(): void
    {
        $this->admin();
        $d = $this->drug('SUPPLIER RETURN 30 CAP', 1500);
        $this->buy($d, 6, '2027-02', '9.00', 'X');
        $batch = DB::selectOne('SELECT * FROM batches WHERE drug_id=?', [$d]);

        $this->api('return_supplier', ['batch_id' => $batch->id, 'qty' => 7], 409);
        $this->api('return_supplier', ['batch_id' => $batch->id, 'qty' => 2, 'supplier' => 'مورد تجريبي']);

        $this->assertSame(4, $this->onHand($d));
        $this->assertSame($this->onHand($d), $this->ledgerSum($d));
    }

    public function test_a_stocktake_adjustment_needs_a_reason_and_records_the_difference(): void
    {
        $this->admin();
        $d = $this->drug('ADJUST CHECK 20 TAB', 1000);
        $this->buy($d, 10, '2027-01', '5.00');
        $batch = DB::selectOne('SELECT * FROM batches WHERE drug_id=?', [$d]);

        $this->api('adjust', ['batch_id' => $batch->id, 'new_qty' => 8, 'reason' => ''], 422);
        $r = $this->api('adjust', ['batch_id' => $batch->id, 'new_qty' => 8, 'reason' => 'كسر في المخزن']);

        $this->assertSame(-2, $r['changed']);
        $this->assertSame(8, $this->onHand($d));
        $mv = DB::selectOne("SELECT * FROM stock_movements WHERE type='adjustment'");
        $this->assertSame(-2, (int) $mv->qty);
        $this->assertSame('كسر في المخزن', $mv->note);
    }

    public function test_a_stocktake_with_no_difference_writes_nothing(): void
    {
        $this->admin();
        $d = $this->drug('NO CHANGE 20 TAB', 1000);
        $this->buy($d, 4, '2027-01', '5.00');
        $batch = DB::selectOne('SELECT * FROM batches WHERE drug_id=?', [$d]);
        $r = $this->api('adjust', ['batch_id' => $batch->id, 'new_qty' => 4, 'reason' => 'جرد دوري']);

        $this->assertSame(0, $r['changed']);
        $this->assertNull($r['id']);
    }

    public function test_alerts_split_expired_from_near_expiry_and_flag_low_stock(): void
    {
        $this->admin();
        $near = $this->drug('NEAR EXPIRY 20 TAB', 1000);
        $gone = $this->drug('EXPIRED 20 TAB', 1000);
        $low = $this->drug('LOW STOCK 20 TAB', 1000);
        $this->buy($near, 6, date('Y-m') , '5.00', 'N');            // expires this month, above min_stock
        $this->buy($gone, 3, '2024-01', '5.00', 'G');               // long expired
        $this->buy($low, 2, '2028-01', '5.00', 'L');                // under min_stock 5, expiry far off

        $a = $this->api('alerts');

        $this->assertSame(1, count($a['expired']));
        $this->assertSame('EXPIRED 20 TAB', $a['expired'][0]['name_en']);
        $this->assertSame(1, count($a['near_expiry']));
        $this->assertSame('NEAR EXPIRY 20 TAB', $a['near_expiry'][0]['name_en']);
        $names = array_map(fn ($x) => $x['drug']['name_en'], $a['low_stock']);
        $this->assertContains('LOW STOCK 20 TAB', $names);
        $this->assertNotContains('NEAR EXPIRY 20 TAB', $names);
    }

    public function test_the_day_report_counts_sales_returns_cost_and_profit(): void
    {
        $this->admin();
        $d = $this->drug('DAY REPORT 20 TAB', 2000);   // sells at 20.00, costs 12.00
        $this->buy($d, 10, '2027-01', '12.00');
        $s = $this->sell([['drug_id' => $d, 'qty' => 3]]);          // 60.00 revenue, 36.00 cost
        $this->api('return_customer', ['sale_movement_id' => $s['lines'][0]['id'], 'qty' => 1]);  // −20.00 revenue

        $r = $this->api('daily');

        $this->assertSame(4000, $r['revenue'], '3 sold then 1 returned = 2 units at 20.00');
        $this->assertSame(2400, $r['cost']);
        $this->assertSame(1600, $r['profit']);
        $this->assertSame(1, $r['invoices']);
    }

    public function test_a_batch_with_zero_stock_is_not_reported_as_an_alert(): void
    {
        $this->admin();
        $d = $this->drug('SOLD OUT 20 TAB', 1000);
        $this->buy($d, 2, '2024-05', '5.00');
        $this->api('return_supplier', ['batch_id' => DB::selectOne('SELECT id FROM batches WHERE drug_id=?', [$d])->id, 'qty' => 2]);

        $a = $this->api('alerts');

        $this->assertSame([], $a['expired']);
    }

    public function test_the_shelf_calls_an_expired_batch_expired_not_near_expiry(): void
    {
        $this->admin();
        $old = $this->drug('ALLERFEN 180 MG 20 F.C. TABS.', 8400, ['min_stock' => 2]);
        $this->buy($old, 3, '2024-04', '42.00');            // already past
        $soon = $this->drug('BETASERC 24 MG 40 TABS.', 21800, ['min_stock' => 2]);
        $this->buy($soon, 3, date('Y-m-d', strtotime('+20 days')), '109.00');
        $fine = $this->drug('ADOL 500MG 24 CAPLETS', 3200, ['min_stock' => 2]);
        $this->buy($fine, 3, date('Y-m-d', strtotime('+400 days')), '16.00');

        $rows = [];
        foreach ($this->api('stock')['rows'] as $r) $rows[$r['drug']['id']] = $r;

        $this->assertTrue($rows[$old]['expired']);
        $this->assertFalse($rows[$soon]['expired']);
        $this->assertTrue($rows[$soon]['expired_or_near']);
        $this->assertFalse($rows[$fine]['expired']);
        $this->assertFalse($rows[$fine]['expired_or_near']);
    }
}
