<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/**
 * A cashier who clicks twice, or a screen that answers slowly so he clicks again, must not end up
 * with two invoices and the stock taken twice. One checkout attempt carries one key.
 */
class SaleIdempotencyTest extends PharmacyBase
{
    public function test_the_same_request_key_saves_one_invoice_and_takes_the_stock_once(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 10, '2028-06', '10.00');

        $body = ['lines' => [['drug_id' => $d, 'qty' => 2]], 'discount_pct' => 0, 'request_key' => 'sk-test-1'];
        $first = $this->api('sale_save', $body);
        $second = $this->api('sale_save', $body);

        $this->assertSame($first['ref'], $second['ref'], 'the second click gets the invoice that already exists');
        $this->assertSame($first['id'], $second['id']);
        $this->assertSame(1, (int) DB::selectOne('SELECT COUNT(*) c FROM sales')->c, 'one invoice only');
        $this->assertSame(8, $this->onHand($d), 'the stock came down once');
    }

    public function test_a_second_invoice_with_a_new_key_is_a_new_sale(): void
    {
        $this->admin();
        $d = $this->drug('ADOL 500 MG 20 TABS', 2000);
        $this->buy($d, 10, '2028-06', '8.00');

        $a = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'discount_pct' => 0, 'request_key' => 'sk-a']);
        $b = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'discount_pct' => 0, 'request_key' => 'sk-b']);

        $this->assertNotSame($a['ref'], $b['ref']);
        $this->assertSame(8, $this->onHand($d));
    }

    public function test_a_failed_attempt_can_be_retried_with_the_same_key(): void
    {
        $this->admin();
        $d = $this->drug('CONGESTAL 20 TABS', 1500);
        $this->buy($d, 2, '2028-06', '6.00');

        $this->postJson('/api/sale_save', ['lines' => [['drug_id' => $d, 'qty' => 9]], 'discount_pct' => 0,
            'request_key' => 'sk-retry'])->assertStatus(409);

        $ok = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 2]], 'discount_pct' => 0, 'request_key' => 'sk-retry']);
        $this->assertSame(0, $this->onHand($d));
        $this->assertNotEmpty($ok['ref']);
    }
}
