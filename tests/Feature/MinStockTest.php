<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/** The lowest shelf level per item, and the order the shop should place from real sales. */
class MinStockTest extends PharmacyBase
{
    public function test_the_pharmacist_sets_the_minimum_from_the_item_itself(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 20 TAB', 1000, ['min_stock' => 5]);
        $this->buy($d, 12, '2027-01', '5.00');

        $r = $this->api('min_stock_save', ['drug_id' => $d, 'min_stock' => 20]);
        $this->assertSame(20, $r['min_stock']);
        $this->assertSame(5, $r['old']);
        $this->assertSame(20, (int) DB::selectOne('SELECT min_stock FROM drugs WHERE id=?', [$d])->min_stock);
        $this->assertNotNull(DB::selectOne("SELECT id FROM audit_log WHERE action='min_stock' AND detail LIKE ?", ['%-> 20']));

        // 12 on the shelf is now under the new minimum, so the item shows up as short
        $stock = $this->api('stock', ['q' => 'PANADOL'])['rows'];
        $this->assertTrue($stock[0]['low']);
    }

    public function test_a_minimum_that_makes_no_sense_is_refused(): void
    {
        $this->admin();
        $d = $this->drug('ZINNAT 10 TAB', 2000);
        $this->api('min_stock_save', ['drug_id' => $d, 'min_stock' => -1], 422);
        $this->api('min_stock_save', ['drug_id' => $d, 'min_stock' => 100001], 422);
        $this->api('min_stock_save', ['drug_id' => 999999, 'min_stock' => 5], 404);
        $this->assertSame(5, (int) DB::selectOne('SELECT min_stock FROM drugs WHERE id=?', [$d])->min_stock);
    }

    public function test_a_cashier_does_not_set_minimums(): void
    {
        $this->admin();
        $d = $this->drug('CONGESTAL 20 TAB', 1000);
        $this->cashier();
        $this->api('min_stock_save', ['drug_id' => $d, 'min_stock' => 50], 403);
    }

    public function test_the_order_carries_the_supplier_and_what_it_will_cost(): void
    {
        $this->admin();
        $d = $this->drug('VENTOLIN INHALER', 4500, ['min_stock' => 10]);
        $this->buy($d, 4, '2027-01', '30.00');

        $plan = $this->api('reorder');
        $this->assertCount(1, $plan['rows']);
        $row = $plan['rows'][0];
        $this->assertSame('مورد تجريبي', $row['supplier']);
        $this->assertSame(3000, $row['cost'], 'last purchase cost in piasters');
        $this->assertSame(6, $row['suggest']);
        $this->assertSame(6 * 3000, $row['est_cost']);
        $this->assertSame(14, $plan['cover_days']);
        $this->assertSame(30, $plan['window_days']);
    }

    public function test_a_cashier_gets_the_quantities_without_the_costs(): void
    {
        $this->admin();
        $d = $this->drug('AMOXIL 500 CAPS', 3000, ['min_stock' => 10]);
        $this->buy($d, 3, '2027-01', '20.00');

        $this->cashier();
        $plan = $this->api('reorder');
        $this->assertCount(1, $plan['rows']);
        $this->assertSame(7, $plan['rows'][0]['suggest']);
        $this->assertArrayNotHasKey('cost', $plan['rows'][0]);
        $this->assertArrayNotHasKey('est_cost', $plan['rows'][0]);
    }

    public function test_the_cover_and_window_can_be_asked_for(): void
    {
        $this->admin();
        $d = $this->drug('FLAGYL 20 TAB', 1500, ['min_stock' => 6]);
        $this->buy($d, 2, '2027-01', '10.00');
        $this->sell([['drug_id' => $d, 'qty' => 1]]);

        $plan = $this->api('reorder', ['days' => 60, 'cover' => 30]);
        $this->assertSame(60, $plan['window_days']);
        $this->assertSame(30, $plan['cover_days']);
        // 1 sold in 60 days = 0.0166/day, 30 days cover = 0.5 -> 1, plus minimum 6, minus 1 on the shelf
        $this->assertSame(6, $plan['rows'][0]['suggest']);
    }
}
