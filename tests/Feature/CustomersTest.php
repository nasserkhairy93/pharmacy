<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/** Customer files, credit against a limit, payments, and points on the invoice. */
class CustomersTest extends PharmacyBase
{
    private function customer(string $name = 'أبو محمد', string $phone = '01001234567', float $limit = 0): int
    {
        return (int) $this->api('customer_save', ['name' => $name, 'phone' => $phone, 'credit_limit' => $limit])['id'];
    }

    public function test_a_customer_file_holds_the_phone_and_starts_at_zero(): void
    {
        $this->admin();
        $id = $this->customer('أم أحمد', '01112223333', 200);

        $c = $this->api('customer_get', ['id' => $id]);
        $this->assertSame('أم أحمد', $c['name']);
        $this->assertSame('01112223333', $c['phone']);
        $this->assertSame(20000, $c['credit_limit']);
        $this->assertSame(0, $c['balance']);
        $this->assertSame(0, $c['points']);
    }

    public function test_two_customers_cannot_share_a_phone(): void
    {
        $this->admin();
        $this->customer('أحمد', '01001234567');
        $r = $this->postJson('/api/customer_save', ['name' => 'أحمد تاني', 'phone' => '01001234567', 'credit_limit' => 0]);
        $r->assertStatus(409);
        $this->assertStringContainsString('أحمد', (string) $r->json('error'));
    }

    public function test_a_credit_sale_is_a_normal_sale_and_lands_on_the_account(): void
    {
        $this->admin();
        $id = $this->customer('أبو محمد', '01001234567', 100);
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 20, '2027-01', '10.00');

        $sale = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 4]],
            'discount_pct' => 0, 'customer_id' => $id, 'credit' => true]);

        $this->assertSame(10000, $sale['net']);
        $this->assertSame(10000, $sale['credit_cents']);
        $this->assertSame($id, $sale['customer_id']);
        $this->assertSame(16, $this->onHand($d), 'stock still moves');
        $this->assertSame(10000, $this->api('customer_get', ['id' => $id])['balance']);

        // the shift counts it like any other invoice
        $shift = $this->api('shift_current');
        $this->assertSame(1, $shift['invoices']);
        $this->assertSame(10000, $shift['revenue']);

        $this->assertSame(1, (int) DB::selectOne("SELECT COUNT(*) c FROM audit_log WHERE action='credit_sale'")->c);
    }

    public function test_a_credit_sale_over_the_limit_is_refused_and_writes_nothing(): void
    {
        $this->admin();
        $id = $this->customer('أبو محمد', '01001234567', 50);
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 20, '2027-01', '10.00');

        $r = $this->postJson('/api/sale_save', ['lines' => [['drug_id' => $d, 'qty' => 4]],
            'discount_pct' => 0, 'customer_id' => $id, 'credit' => true]);
        $r->assertStatus(422);

        $this->assertSame(0, (int) DB::selectOne('SELECT COUNT(*) c FROM sales')->c);
        $this->assertSame(20, $this->onHand($d), 'nothing left the shelf');
        $this->assertSame(0, $this->api('customer_get', ['id' => $id])['balance']);
    }

    public function test_credit_needs_a_customer_with_a_limit(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 20, '2027-01', '10.00');
        $noLimit = $this->customer('بدون حد', '01099999999', 0);

        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'credit' => true], 422);
        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'customer_id' => $noLimit, 'credit' => true], 422);
    }

    public function test_a_payment_lowers_the_balance_and_never_goes_over_it(): void
    {
        $this->admin();
        $id = $this->customer('أبو محمد', '01001234567', 200);
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 20, '2027-01', '10.00');
        $sale = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 2]], 'customer_id' => $id, 'credit' => true]);

        $c = $this->api('customer_pay', ['customer_id' => $id, 'amount' => '30.00']);
        $this->assertSame(2000, $c['balance'], '50 owed minus 30 paid');
        $this->api('customer_pay', ['customer_id' => $id, 'amount' => '99.00'], 422);

        // the invoice that was already written does not change
        $this->assertSame(5000, $this->api('sale_get', ['id' => $sale['id']])['net']);
    }

    public function test_points_are_earned_and_can_be_spent_as_a_discount(): void
    {
        $this->admin();
        $id = $this->customer('أبو محمد', '01001234567', 0);
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 40, '2027-01', '10.00');

        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 4]], 'customer_id' => $id]);
        $this->assertSame(10, $this->api('customer_get', ['id' => $id])['points'], '100 EGP paid = 10 points');

        $second = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]],
            'customer_id' => $id, 'points_redeem' => 10]);
        $this->assertSame(2250, $second['net'], '25.00 minus 10 points worth 2.50');
        $this->assertSame(250, $second['points_cents']);
        $this->assertSame(2, $this->api('customer_get', ['id' => $id])['points'], 'spent 10, earned 2 on 22.50');
    }

    public function test_a_cashier_cannot_spend_points_past_the_discount_cap(): void
    {
        $this->admin();
        $id = $this->customer('أبو محمد', '01001234567', 0);
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 40, '2027-01', '10.00');
        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 4]], 'customer_id' => $id]);   // 10 points

        $this->cashier();
        // 25.00 invoice, 10 points = 2.50 = exactly the 10% cap
        $ok = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'customer_id' => $id, 'points_redeem' => 10]);
        $this->assertSame(2250, $ok['net']);
    }

    public function test_a_cashier_cannot_touch_the_file_the_limit_or_the_payments(): void
    {
        $this->admin();
        $id = $this->customer('أبو محمد', '01001234567', 100);
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 20, '2027-01', '10.00');

        $this->cashier();
        $this->assertSame($id, $this->api('customers', ['q' => 'أبو'])['rows'][0]['id'], 'a cashier can look a customer up');
        $this->api('customer_save', ['id' => $id, 'name' => 'أبو محمد', 'credit_limit' => 5000], 403);
        $this->api('customer_pay', ['customer_id' => $id, 'amount' => '1.00'], 403);
        $this->assertSame(10000, $this->api('customer_get', ['id' => $id])['credit_limit']);
    }

    public function test_the_statement_lists_every_movement(): void
    {
        $this->admin();
        $id = $this->customer('أبو محمد', '01001234567', 300);
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 20, '2027-01', '10.00');
        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 2]], 'customer_id' => $id, 'credit' => true]);
        $this->api('customer_pay', ['customer_id' => $id, 'amount' => '20.00']);

        $st = $this->api('customer_statement', ['id' => $id]);
        $kinds = array_map(fn ($r) => $r['kind'], $st['ledger']);
        $this->assertContains('charge', $kinds);
        $this->assertContains('payment', $kinds);
        $this->assertContains('points_earn', $kinds);
        $this->assertSame(3000, $st['customer']['balance']);
        $this->assertCount(1, $st['sales']);
    }
}
