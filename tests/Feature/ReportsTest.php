<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/**
 * The reports screen and the shift: what came in over a period, which drugs moved, and closing
 * the shift so the next one starts clean. A cashier sees the takings of a shift but never profit.
 */
class ReportsTest extends PharmacyBase
{
    public function test_a_period_adds_up_sales_cost_profit_and_discount(): void
    {
        $this->admin();
        $d = $this->drug('CONGESTAL 20 TAB', 1000);
        $this->buy($d, 10, '2027-01', '5.00');
        $this->sell([['drug_id' => $d, 'qty' => 3]], 10.0);   // 3 × 9.00 = 27.00, cost 15.00

        $r = $this->api('report_sales');

        $this->assertSame(2700, $r['revenue']);
        $this->assertSame(1500, $r['cost']);
        $this->assertSame(1200, $r['profit']);
        $this->assertSame(300, $r['discount'], 'the 10% given away');
        $this->assertSame(1, $r['invoices']);
        $this->assertSame(3, $r['units']);
        $this->assertSame(44.4, $r['margin_pct']);
        $this->assertCount(1, $r['days']);
        $this->assertSame(2700, $r['days'][0]['revenue']);
    }

    public function test_a_customer_return_is_taken_out_of_the_period(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 24 TAB', 1000);
        $this->buy($d, 10, '2027-01', '5.00');
        $s = $this->sell([['drug_id' => $d, 'qty' => 2]]);

        $this->api('return_customer', ['sale_movement_id' => $s['lines'][0]['id'], 'qty' => 1]);

        $r = $this->api('report_sales');
        $this->assertSame(1000, $r['revenue'], '2 sold, 1 came back');
        $this->assertSame(1000, $r['returns']);
        $this->assertSame(500, $r['cost']);
        $this->assertSame(500, $r['profit']);
    }

    public function test_a_sale_outside_the_period_is_not_counted(): void
    {
        $this->admin();
        $d = $this->drug('AUGMENTIN 20 TAB', 2000);
        $this->buy($d, 5, '2027-01', '10.00');
        $this->sell([['drug_id' => $d, 'qty' => 1]]);

        $r = $this->api('report_sales', ['from' => '2020-01-01', 'to' => '2020-01-31']);
        $this->assertSame(0, $r['revenue']);
        $this->assertSame(0, $r['invoices']);
        $this->assertSame([], $r['days']);

        $r = $this->api('report_sales', ['from' => '2020-01-31', 'to' => '2020-01-01']);
        $this->assertSame('2020-01-01', $r['from'], 'the two ends are put the right way round');
    }

    public function test_the_best_sellers_come_out_by_quantity_and_by_value(): void
    {
        $this->admin();
        $cheap = $this->drug('CHEAP 20 TAB', 500);
        $dear = $this->drug('DEAR 20 TAB', 10000);
        $this->buy($cheap, 50, '2027-01', '2.00');
        $this->buy($dear, 10, '2027-01', '80.00');
        $this->sell([['drug_id' => $cheap, 'qty' => 10]]);   // 50.00
        $this->sell([['drug_id' => $dear, 'qty' => 2]]);     // 200.00

        $byQty = $this->api('report_top')['rows'];
        $this->assertSame('CHEAP 20 TAB', $byQty[0]['name_en']);
        $this->assertSame(10, $byQty[0]['qty']);
        $this->assertSame(3000, $byQty[0]['profit'], '10 × (5.00 price - 2.00 cost)');

        $byValue = $this->api('report_top', ['by' => 'value'])['rows'];
        $this->assertSame('DEAR 20 TAB', $byValue[0]['name_en']);
        $this->assertSame(20000, $byValue[0]['revenue']);
    }

    public function test_dates_must_look_like_dates(): void
    {
        $this->admin();
        $this->api('report_sales', ['from' => 'first of january'], 422);
        $this->api('report_top', ['to' => '2026-13-99'], 422);
    }

    public function test_a_cashier_cannot_open_the_reports(): void
    {
        $this->cashier();
        $this->api('report_sales', [], 403);
        $this->api('report_top', [], 403);
    }

    // ------------------------------------------------------------ the shift

    public function test_the_shift_shows_its_invoices_and_closing_it_starts_a_new_one(): void
    {
        $this->admin();
        $d = $this->drug('INSULIN 5 PEN', 30000);
        $this->buy($d, 5, '2027-01', '200.00');
        $this->sell([['drug_id' => $d, 'qty' => 2]]);

        $shift = $this->api('shift_current');
        $this->assertSame(1, $shift['invoices']);
        $this->assertSame(60000, $shift['revenue']);
        $this->assertSame(20000, $shift['profit']);
        $this->assertCount(1, $shift['list']);

        $closed = $this->api('shift_close');
        $this->assertGreaterThan(0, $closed['id']);
        $this->assertSame(60000, $closed['revenue']);
        $row = DB::selectOne('SELECT * FROM shift_closes WHERE id=?', [$closed['id']]);
        $this->assertSame(60000, (int) $row->revenue_cents);
        $this->assertSame(20000, (int) $row->profit_cents);
        $this->assertNotNull(DB::selectOne("SELECT id FROM audit_log WHERE action='shift_close' LIMIT 1"));

        $next = $this->api('shift_current');
        $this->assertSame(0, $next['invoices'], 'the new shift starts empty');
        $this->assertSame(0, $next['revenue']);
    }

    public function test_a_cashier_closes_a_shift_without_seeing_profit(): void
    {
        $this->admin();
        $d = $this->drug('VENTOLIN INHALER', 4500);
        $this->buy($d, 5, '2027-01', '30.00');

        $this->cashier();
        $this->sell([['drug_id' => $d, 'qty' => 1]]);
        $shift = $this->api('shift_current');
        $this->assertSame(4500, $shift['revenue']);
        $this->assertArrayNotHasKey('profit', $shift);
        $this->assertArrayNotHasKey('cost', $shift);
        $this->assertArrayNotHasKey('margin_pct', $shift);

        $closed = $this->api('shift_close');
        $this->assertArrayNotHasKey('profit', $closed);
        $this->assertSame(4500, $closed['revenue']);
    }

    public function test_a_shift_with_no_movement_cannot_be_closed(): void
    {
        $this->admin();
        $this->api('shift_close', [], 422);
    }
}
