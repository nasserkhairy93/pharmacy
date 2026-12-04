<?php

namespace Tests\Feature;

/** The data behind every printed slip: a receipt, a return, and a customer statement. */
class PrintingTest extends PharmacyBase
{
    public function test_the_receipt_has_the_shop_the_invoice_and_the_lines(): void
    {
        $this->admin();
        $this->api('settings_save', ['pharmacy_name' => 'صيدلية النيل', 'pharmacy_phone' => '086 234 5678']);
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 10, '2027-01', '5.00');
        $sale = $this->sell([['drug_id' => $d, 'qty' => 2]]);

        $s = $this->api('sale_get', ['id' => $sale['id']]);
        $this->assertSame($sale['ref'], $s['ref']);
        $this->assertNotSame('', (string) $s['at']);
        $this->assertSame('Administrator', $s['cashier'], 'the slip names who served');
        $this->assertCount(1, $s['lines']);
        $this->assertSame('PANADOL 500 MG 20 TABS', $s['lines'][0]['name_en']);
        $this->assertSame(2500, $s['lines'][0]['unit_price']);
        $this->assertSame(5000, $s['net']);
        $this->assertSame('صيدلية النيل', $this->api('settings')['pharmacy_name']);
    }

    public function test_a_customer_return_hands_back_what_the_return_slip_prints(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 10, '2027-01', '5.00');
        $sale = $this->sell([['drug_id' => $d, 'qty' => 2]]);
        $line = $this->api('sale_get', ['id' => $sale['id']])['lines'][0];

        $r = $this->api('return_customer', ['sale_movement_id' => $line['id'], 'qty' => 1]);

        $this->assertStringContainsString('R-', $r['ref']);
        $this->assertSame('PANADOL 500 MG 20 TABS', $r['name_en']);
        $this->assertSame(1, $r['qty']);
        $this->assertSame(2500, $r['unit_price']);
        $this->assertSame(2500, $r['total'], 'the slip shows what comes back to the customer');
        $this->assertSame($sale['ref'], $r['sale_ref'], 'and which invoice it belongs to');
        $this->assertNotSame('', (string) $r['at']);
        $this->assertSame('Administrator', $r['by']);
        $this->assertSame(9, $this->onHand($d), 'the unit is back on the shelf');
    }

    public function test_a_return_of_the_whole_line_totals_the_line(): void
    {
        $this->admin();
        $d = $this->drug('CONCOR 5 MG 30 TABS', 2000);
        $this->buy($d, 10, '2027-06', '12.00');
        $sale = $this->sell([['drug_id' => $d, 'qty' => 3]]);
        $line = $this->api('sale_get', ['id' => $sale['id']])['lines'][0];

        $r = $this->api('return_customer', ['sale_movement_id' => $line['id'], 'qty' => 3]);
        $this->assertSame(6000, $r['total']);
        $this->assertSame(10, $this->onHand($d));
    }

    public function test_the_customer_statement_carries_the_balance_and_every_line(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 10, '2027-01', '5.00');
        $c = $this->api('customer_save', ['name' => 'أحمد علي', 'phone' => '01000000001', 'credit_limit' => 10000]);
        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 2]], 'discount_pct' => 0,
            'customer_id' => $c['id'], 'credit' => true]);

        $st = $this->api('customer_statement', ['id' => $c['id']]);
        $this->assertSame('أحمد علي', $st['customer']['name']);
        $this->assertSame(5000, $st['customer']['balance']);
        $this->assertNotEmpty($st['ledger']);
        $charge = array_values(array_filter($st['ledger'], fn ($l) => $l['kind'] === 'charge'))[0] ?? null;
        $this->assertNotNull($charge, 'the slip prints the credit line');
        $this->assertSame(5000, $charge['amount']);
        $this->assertNotSame('', (string) $charge['at']);
    }

    public function test_the_supplier_statement_has_a_head_and_a_balance(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 10, '2027-01', '5.00');
        $sup = $this->api('suppliers')['rows'][0];

        $st = $this->api('supplier_statement', ['id' => $sup['id']]);
        $this->assertSame('مورد تجريبي', $st['supplier']['name']);
        $this->assertSame(5000, $st['supplier']['balance']);
        $this->assertNotEmpty($st['ledger']);
        $this->assertSame('invoice', $st['ledger'][0]['kind']);
    }
}
