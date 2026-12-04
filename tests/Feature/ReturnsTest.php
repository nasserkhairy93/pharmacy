<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/** A customer brings an item back: full or partial, the right batch, and the money back as cash or credit. */
class ReturnsTest extends PharmacyBase
{
    public function test_a_full_return_puts_every_unit_back_in_its_own_batch(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 10, '2027-01', '5.00', 'B-A');
        $this->buy($d, 5, '2027-06', '5.20', 'B-B');
        $sale = $this->sell([['drug_id' => $d, 'qty' => 3]]);
        $line = $this->api('sale_get', ['id' => $sale['id']])['lines'][0];
        $batchId = (int) $line['batch_id'];

        $r = $this->api('return_customer', ['sale_movement_id' => $line['id'], 'qty' => 3]);

        $this->assertSame(3, $r['qty']);
        $this->assertSame(7500, $r['total']);
        $row = DB::selectOne('SELECT * FROM stock_movements WHERE id=?', [$r['id']]);
        $this->assertSame($batchId, (int) $row->batch_id, 'it goes back where it came from');
        $this->assertSame(10, (int) DB::selectOne('SELECT qty_on_hand q FROM batches WHERE id=?', [$batchId])->q, 'all ten are back in that batch');
        $this->assertSame(0, $this->api('sale_get', ['id' => $sale['id']])['returnable'][$line['id']]);
    }

    public function test_two_partial_returns_add_up_and_a_third_is_refused(): void
    {
        $this->admin();
        $d = $this->drug('CONCOR 5 MG 30 TABS', 2000);
        $this->buy($d, 10, '2027-06', '12.00');
        $sale = $this->sell([['drug_id' => $d, 'qty' => 5]]);
        $line = $this->api('sale_get', ['id' => $sale['id']])['lines'][0];

        $this->api('return_customer', ['sale_movement_id' => $line['id'], 'qty' => 2]);
        $this->assertSame(3, $this->api('sale_get', ['id' => $sale['id']])['returnable'][$line['id']]);
        $this->api('return_customer', ['sale_movement_id' => $line['id'], 'qty' => 3]);
        $this->assertSame(0, $this->api('sale_get', ['id' => $sale['id']])['returnable'][$line['id']]);
        $this->assertSame(10, $this->onHand($d));
        $this->api('return_customer', ['sale_movement_id' => $line['id'], 'qty' => 1], 422);
    }

    public function test_a_paid_invoice_returns_cash_by_default(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 10, '2027-01', '5.00');
        $sale = $this->sell([['drug_id' => $d, 'qty' => 2]]);
        $line = $this->api('sale_get', ['id' => $sale['id']])['lines'][0];

        $r = $this->api('return_customer', ['sale_movement_id' => $line['id'], 'qty' => 1]);
        $this->assertSame('cash', $r['refund']);
        $this->assertNull($r['balance'], 'no account was touched');
        $this->assertSame('cash', DB::selectOne('SELECT refund_method m FROM stock_movements WHERE id=?', [$r['id']])->m);
        $this->assertSame(0, (int) DB::selectOne('SELECT COUNT(*) c FROM customer_ledger')->c);
    }

    public function test_a_credit_invoice_returns_a_credit_on_the_account(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 10, '2027-01', '5.00');
        $c = $this->api('customer_save', ['name' => 'أحمد علي', 'phone' => '01000000001', 'credit_limit' => 50000]);
        $sale = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 4]], 'discount_pct' => 0,
            'customer_id' => $c['id'], 'credit' => true]);
        $this->assertSame(10000, $this->api('customer_statement', ['id' => $c['id']])['customer']['balance']);
        $line = $this->api('sale_get', ['id' => $sale['id']])['lines'][0];

        $r = $this->api('return_customer', ['sale_movement_id' => $line['id'], 'qty' => 1]);

        $this->assertSame('credit', $r['refund']);
        $this->assertSame(7500, $r['balance'], '2500 came off what he owes');
        $st = $this->api('customer_statement', ['id' => $c['id']]);
        $this->assertSame(7500, $st['customer']['balance']);
        $ret = array_values(array_filter($st['ledger'], fn ($l) => $l['kind'] === 'return'))[0] ?? null;
        $this->assertNotNull($ret, 'the statement shows the return');
        $this->assertSame(-2500, $ret['amount']);
    }

    public function test_cash_can_be_chosen_even_on_a_credit_invoice(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 10, '2027-01', '5.00');
        $c = $this->api('customer_save', ['name' => 'أحمد علي', 'phone' => '01000000001', 'credit_limit' => 50000]);
        $sale = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 2]], 'discount_pct' => 0,
            'customer_id' => $c['id'], 'credit' => true]);
        $line = $this->api('sale_get', ['id' => $sale['id']])['lines'][0];

        $r = $this->api('return_customer', ['sale_movement_id' => $line['id'], 'qty' => 1, 'refund' => 'cash']);

        $this->assertSame('cash', $r['refund']);
        $this->assertSame(5000, $this->api('customer_statement', ['id' => $c['id']])['customer']['balance'],
            'the account is untouched: the money went back in hand');
    }

    public function test_a_credit_refund_on_a_walk_in_sale_is_refused(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 10, '2027-01', '5.00');
        $sale = $this->sell([['drug_id' => $d, 'qty' => 2]]);
        $line = $this->api('sale_get', ['id' => $sale['id']])['lines'][0];

        $this->api('return_customer', ['sale_movement_id' => $line['id'], 'qty' => 1, 'refund' => 'credit'], 422);
        $this->assertSame(2, $this->api('sale_get', ['id' => $sale['id']])['returnable'][$line['id']],
            'nothing was returned');
        $this->assertSame(8, $this->onHand($d));
    }

    public function test_an_unknown_refund_method_is_refused(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 10, '2027-01', '5.00');
        $sale = $this->sell([['drug_id' => $d, 'qty' => 1]]);
        $line = $this->api('sale_get', ['id' => $sale['id']])['lines'][0];

        $this->api('return_customer', ['sale_movement_id' => $line['id'], 'qty' => 1, 'refund' => 'cheque'], 422);
    }

    public function test_the_shift_cash_expectation_moves_with_a_cash_return(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 10, '2027-01', '5.00');
        $sale = $this->sell([['drug_id' => $d, 'qty' => 2]]);   // 50.00 in the drawer
        $line = $this->api('sale_get', ['id' => $sale['id']])['lines'][0];
        $this->assertSame(5000, $this->api('shift_current')['cash_expected']);

        $this->api('return_customer', ['sale_movement_id' => $line['id'], 'qty' => 1]);
        $this->assertSame(2500, $this->api('shift_current')['cash_expected'], '25.00 went back to the customer');
    }
}
