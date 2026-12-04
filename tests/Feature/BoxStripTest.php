<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/**
 * A box holds 20 strips. The shelf counts strips, the customer pays for a box, and the invoice must say
 * "1 علبة" while the stock comes down by 20. A box sale that took one strip off the shelf, or charged one
 * strip's price, would quietly destroy both the stock count and the profit figure.
 */
class BoxStripTest extends PharmacyBase
{
    private function boxed(int $price = 5000, int $spb = 20): int
    {
        return $this->drug('BOXSTRIP 20 TABS', $price, ['strips_per_box' => $spb]);
    }

    public function test_a_box_leaves_the_shelf_as_twenty_strips_and_is_charged_as_one_box(): void
    {
        $this->admin();
        $d = $this->boxed();
        $this->buy($d, 40, '2028-06', '2.00');

        $sale = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1, 'unit' => 'b']], 'discount_pct' => 0]);

        $this->assertSame(20, $this->onHand($d), 'one box took twenty strips off the shelf');
        $this->assertSame(5000, (int) $sale['net'], 'the customer paid the box price');
        $this->assertSame(1, $sale['lines'][0]['qty_sold'], 'the invoice says one box');
        $this->assertSame('علبة', $sale['lines'][0]['unit']);
        $this->assertSame(5000, (int) $sale['lines'][0]['amount']);
    }

    public function test_a_strip_is_charged_as_a_strip_and_takes_one_off_the_shelf(): void
    {
        $this->admin();
        $d = $this->boxed();
        $this->buy($d, 40, '2028-06', '2.00');

        $sale = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 3, 'unit' => 's']], 'discount_pct' => 0]);

        $this->assertSame(37, $this->onHand($d));
        $this->assertSame(750, (int) $sale['net'], 'three strips at 2.50');
        $this->assertSame(3, $sale['lines'][0]['qty_sold']);
        $this->assertSame('شريط', $sale['lines'][0]['unit']);
    }

    public function test_a_box_split_over_two_batches_still_carries_exactly_the_box_price(): void
    {
        $this->admin();
        $d = $this->boxed();
        $this->buy($d, 15, '2028-06', '2.00');
        $this->buy($d, 25, '2029-01', '2.00');

        $sale = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1, 'unit' => 'b']], 'discount_pct' => 0]);

        $this->assertSame(20, $this->onHand($d), 'twenty strips left the shelf, fifteen from the first batch');
        $this->assertSame(5000, (int) $sale['net']);
        $rows = DB::select('SELECT amount_cents FROM stock_movements WHERE sale_id=?', [(int) $sale['id']]);
        $this->assertCount(2, $rows, 'the box came out of two batches');
        $this->assertSame(5000, array_sum(array_map(fn ($r) => (int) $r->amount_cents, $rows)),
            'the two rows add up to the box price, no piaster lost');
    }

    public function test_the_reports_show_the_box_money_and_the_strips_that_moved(): void
    {
        $this->admin();
        $d = $this->boxed();
        $this->buy($d, 40, '2028-06', '2.00');
        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1, 'unit' => 'b']], 'discount_pct' => 0]);

        $sum = $this->api('report_sales');
        $this->assertSame(5000, (int) $sum['revenue'], 'the day took one box price');
        $this->assertSame(20, (int) $sum['units'], 'twenty strips left the shelf');
        $this->assertSame(5000 - 20 * 200, (int) $sum['profit'], 'profit is the box price minus the cost of its strips');
    }

    public function test_the_home_dashboard_shows_the_same_money_as_the_report(): void
    {
        $this->admin();
        $d = $this->boxed();
        $this->buy($d, 40, '2028-06', '2.00');
        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1, 'unit' => 'b']], 'discount_pct' => 0]);

        $today = $this->api('daily');
        $report = $this->api('report_sales');

        $this->assertSame(5000, (int) $today['revenue'], 'today on the dashboard is one box price, not twenty');
        $this->assertSame((int) $report['revenue'], (int) $today['revenue']);
        $this->assertSame(20, (int) $today['units']);
    }

    public function test_a_returned_box_puts_twenty_strips_back_and_refunds_the_box(): void
    {
        $this->admin();
        $d = $this->boxed();
        $this->buy($d, 40, '2028-06', '2.00');
        $sale = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1, 'unit' => 'b']], 'discount_pct' => 0]);
        $moveId = (int) $sale['lines'][0]['id'];

        $this->assertSame(1, $sale['returnable'][$moveId], 'one box can come back');

        $r = $this->api('return_customer', ['sale_movement_id' => $moveId, 'qty' => 1]);

        $this->assertSame(40, $this->onHand($d), 'the twenty strips are back on the shelf');
        $this->assertSame(5000, (int) $r['total'], 'the box price went back to the customer');
        $this->assertSame(0, (int) $this->api('report_sales')['revenue'], 'the sale is off the day');
    }

    public function test_a_cashier_cannot_sell_a_box_at_the_strip_price(): void
    {
        $this->admin();
        $d = $this->boxed();
        $this->buy($d, 40, '2028-06', '2.00');
        $this->cashier();

        $r = $this->postJson('/api/sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1, 'unit' => 'b', 'unit_price' => '2.50']], 'discount_pct' => 0]);

        $r->assertStatus(422);
        $this->assertStringContainsString('السعر', (string) $r->json('error'));
        $this->assertSame(40, $this->onHand($d), 'nothing left the shelf');
    }
}
