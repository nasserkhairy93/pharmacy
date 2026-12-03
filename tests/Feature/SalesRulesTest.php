<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/**
 * The rules that protect stock and money: FEFO selling, no overselling, expired stock never sold,
 * bounded returns, adjustments with a reason, and the ledger always matching the batch balances.
 */
class SalesRulesTest extends PharmacyBase
{
    public function test_a_sale_takes_the_batch_that_expires_first(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 24 TAB', 1000);
        $this->buy($d, 10, '2027-06', '5.00', 'LATE');
        $this->buy($d, 4, '2026-12', '5.00', 'EARLY');

        $this->sell([['drug_id' => $d, 'qty' => 3]]);

        $this->assertSame(1, $this->batchQty($d, '2026-12-31'), 'the earliest expiry goes first');
        $this->assertSame(10, $this->batchQty($d, '2027-06-30'));
        $this->assertSame(11, $this->onHand($d));
    }

    public function test_a_sale_crosses_into_the_next_batch_when_the_first_is_used_up(): void
    {
        $this->admin();
        $d = $this->drug('AUGMENTIN 20 TAB', 2000);
        $this->buy($d, 2, '2026-12', '10.00', 'A');
        $this->buy($d, 5, '2027-03', '10.00', 'B');

        $this->sell([['drug_id' => $d, 'qty' => 4]]);

        $this->assertSame(0, $this->batchQty($d, '2026-12-31'));
        $this->assertSame(3, $this->batchQty($d, '2027-03-31'));
    }

    public function test_an_expired_batch_is_never_sold(): void
    {
        $this->admin();
        $d = $this->drug('OLD STOCK 10 TAB', 500);
        $this->buy($d, 5, '2025-01', '2.00', 'OLD');
        $this->buy($d, 2, '2027-01', '2.00', 'NEW');

        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 3]], 'discount_pct' => 0], 409);

        $this->assertSame(5, $this->batchQty($d, '2025-01-31'), 'expired stock stays where it is');
        $this->assertSame(2, $this->batchQty($d, '2027-01-31'));
    }

    public function test_overselling_is_refused_and_nothing_is_written(): void
    {
        $this->admin();
        $d = $this->drug('INSULIN 5 PEN', 30000);
        $this->buy($d, 2, '2027-01', '200.00');

        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 3]], 'discount_pct' => 0], 409);

        $this->assertSame(2, $this->onHand($d));
        $this->assertSame(0, DB::table('sales')->count());
        $this->assertSame(0, DB::table('stock_movements')->where('type', 'sale')->count());
    }

    public function test_two_lines_of_the_same_drug_cannot_oversell_together(): void
    {
        $this->admin();
        $d = $this->drug('VENTOLIN INHALER', 4500);
        $this->buy($d, 3, '2027-05', '30.00');

        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 2], ['drug_id' => $d, 'qty' => 2]], 'discount_pct' => 0], 409);

        $this->assertSame(3, $this->onHand($d));
    }

    public function test_the_discount_is_applied_per_unit_and_the_total_is_the_sum_of_lines(): void
    {
        $this->admin();
        $d = $this->drug('CONGESTAL 20 TAB', 1050);   // 10.50
        $this->buy($d, 10, '2027-02', '7.00');

        $s = $this->sell([['drug_id' => $d, 'qty' => 3]], 10.0);   // 10% off 10.50 = 9.45 a unit

        $this->assertSame(3150, $s['gross']);
        $this->assertSame(2835, $s['net'], '9.45 × 3');
    }

    public function test_the_ledger_always_equals_the_batches(): void
    {
        $this->admin();
        $d = $this->drug('LEDGER CHECK 30 TAB', 1000);
        $this->buy($d, 10, '2027-01', '5.00');
        $s = $this->sell([['drug_id' => $d, 'qty' => 4]]);
        $this->api('return_customer', ['sale_movement_id' => $s['lines'][0]['id'], 'qty' => 1]);

        $this->assertSame($this->onHand($d), $this->ledgerSum($d), 'sum of movements = qty on hand');
        $this->assertSame(7, $this->onHand($d));
    }

    public function test_a_sale_with_no_lines_is_refused(): void
    {
        $this->admin();
        $this->api('sale_save', ['lines' => [], 'discount_pct' => 0], 422);
    }

    public function test_a_discount_above_100_percent_is_refused(): void
    {
        $this->admin();
        $d = $this->drug('DISCOUNT CHECK', 1000);
        $this->buy($d, 5, '2027-01', '5.00');
        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'discount_pct' => 120], 422);
    }
}
