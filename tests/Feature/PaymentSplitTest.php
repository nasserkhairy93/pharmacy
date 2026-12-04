<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/** Where the money came from: the drawer, the card machine, or both, and what the shift should hold. */
class PaymentSplitTest extends PharmacyBase
{
    private function drugWithStock(int $price = 5000): int
    {
        $d = $this->drug('PAY DRUG 20 TABS', $price);
        $this->buy($d, 20, '2028-01', '30.00');

        return $d;
    }

    public function test_a_cash_sale_puts_the_whole_amount_in_the_drawer(): void
    {
        $this->admin();
        $d = $this->drugWithStock();
        $sale = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'pay_method' => 'cash']);

        $this->assertSame(5000, $sale['pay']['cash']);
        $this->assertSame(0, $sale['pay']['card']);
        $this->assertSame('cash', $sale['pay']['method']);
    }

    public function test_a_card_sale_never_touches_the_drawer(): void
    {
        $this->admin();
        $d = $this->drugWithStock();
        $sale = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 2]], 'pay_method' => 'card']);

        $this->assertSame(10000, $sale['pay']['card']);
        $this->assertSame(0, $sale['pay']['cash']);
        $this->assertSame('card', $sale['pay']['method']);

        $shift = $this->api('shift_current');
        $this->assertSame(10000, $shift['card_expected']);
        $this->assertSame(0, $shift['cash_expected'], 'the drawer holds nothing from a card sale');
    }

    public function test_a_mixed_sale_splits_between_the_two(): void
    {
        $this->admin();
        $d = $this->drugWithStock();
        $sale = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'pay_method' => 'mixed', 'card_amount' => '30.00']);

        $this->assertSame(3000, $sale['pay']['card']);
        $this->assertSame(2000, $sale['pay']['cash']);
        $this->assertSame('mixed', $sale['pay']['method']);
    }

    public function test_the_card_cannot_take_more_than_the_invoice(): void
    {
        $this->admin();
        $d = $this->drugWithStock();
        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'pay_method' => 'mixed', 'card_amount' => '80.00'], 422);
        $this->assertSame(20, $this->onHand($d), 'nothing was sold');
    }

    public function test_a_credit_sale_leaves_nothing_to_split(): void
    {
        $this->admin();
        $d = $this->drugWithStock();
        $c = $this->api('customer_save', ['id' => 0, 'name' => 'شركة النور', 'phone' => '01000000000', 'credit_limit' => '1000.00'])['id'];
        $sale = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'customer_id' => $c, 'credit' => 1, 'pay_method' => 'card']);

        $this->assertSame(5000, $sale['credit_cents']);
        $this->assertSame(0, $sale['pay']['card']);
        $this->assertSame(0, $sale['pay']['cash']);
    }

    public function test_the_shift_counts_both_and_takes_cash_refunds_out_of_the_drawer(): void
    {
        $this->admin();
        $d = $this->drugWithStock();
        $cash = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 2]], 'pay_method' => 'cash']);
        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'pay_method' => 'card']);

        $moveId = (int) DB::selectOne('SELECT id FROM stock_movements WHERE sale_id=? AND qty<0 LIMIT 1', [$cash['id']])->id;
        $this->api('return_customer', ['sale_movement_id' => $moveId, 'qty' => 1, 'refund' => 'cash']);

        $shift = $this->api('shift_current');
        $this->assertSame(10000 - 5000, $shift['cash_expected'], 'two sold, one came back in cash');
        $this->assertSame(5000, $shift['card_expected']);
        $this->assertSame(5000, $shift['cash_refunds']);
    }

    public function test_closing_the_shift_records_the_machine_total_and_its_difference(): void
    {
        $this->admin();
        $d = $this->drugWithStock();
        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 2]], 'pay_method' => 'cash']);
        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'pay_method' => 'card']);

        $close = $this->api('shift_close', ['counted_cash' => '100.00', 'counted_card' => '45.00']);
        $this->assertSame(10000, $close['cash_expected']);
        $this->assertSame(0, $close['cash_diff']);
        $this->assertSame(5000, $close['card_expected']);
        $this->assertSame(-500, $close['card_diff'], 'the machine is 5 short');
        $row = DB::selectOne('SELECT * FROM shift_closes WHERE id=?', [$close['id']]);
        $this->assertSame(5000, (int) $row->card_expected_cents);
        $this->assertSame(4500, (int) $row->card_counted_cents);
        $this->assertSame(-500, (int) $row->card_diff_cents);
    }

    public function test_old_invoices_without_a_split_still_count_as_cash(): void
    {
        $this->admin();
        $d = $this->drugWithStock();
        $sale = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]]]);
        // an invoice written before the split existed
        DB::update('UPDATE sales SET paid_cash_cents=0, paid_card_cents=0 WHERE id=?', [$sale['id']]);

        $shift = $this->api('shift_current');
        $this->assertSame(5000, $shift['cash_expected']);
        $this->assertSame(0, $shift['card_expected']);
    }
}
