<?php

namespace Tests\Feature;

/**
 * The small holes a busy counter falls into: a discount that leaves nothing to pay, half a strip,
 * a customer name too long for the column, and a reasons list that says "not recorded" four times.
 */
class GuardRailsTest extends PharmacyBase
{
    public function test_a_hundred_percent_discount_is_refused(): void
    {
        $this->admin();
        $d = $this->drug('GUARD DISCOUNT 20 TABS', 1000);
        $this->buy($d, 5, '2028-06', '5.00');

        $r = $this->postJson('/api/sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'discount_pct' => 100]);

        $r->assertStatus(422);
        $this->assertStringContainsString('صفر', (string) $r->json('error'));
        $this->assertSame(5, $this->onHand($d), 'nothing left the shelf');
    }

    public function test_half_a_strip_is_refused(): void
    {
        $this->admin();
        $d = $this->drug('GUARD FRACTION 20 TABS', 1000);
        $this->buy($d, 5, '2028-06', '5.00');

        $r = $this->postJson('/api/sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1.5]], 'discount_pct' => 0]);

        $r->assertStatus(422);
        $this->assertStringContainsString('صحيح', (string) $r->json('error'));
        $this->assertSame(5, $this->onHand($d));
    }

    public function test_a_customer_name_longer_than_the_column_is_refused(): void
    {
        $this->admin();

        $r = $this->postJson('/api/customer_save', ['name' => str_repeat('م', 150), 'phone' => '']);

        $r->assertStatus(422);
        $this->assertStringContainsString('١٢٠', (string) $r->json('error'));
    }

    public function test_the_tax_invoice_takes_the_rate_it_is_asked_for(): void
    {
        $this->admin();
        $d = $this->drug('GUARD VAT 20 TABS', 1000);
        $this->buy($d, 5, '2028-06', '5.00');
        $sale = $this->sell([['drug_id' => $d, 'qty' => 1]]);

        $t = $this->api('tax_invoice', ['id' => $sale['id'], 'vat_pct' => 15]);

        $this->assertSame(15, (int) $t['vat_pct'], 'the asked rate wins over the shop setting');
        $this->assertSame(130, (int) $t['vat'], '15% inside a 10.00 price');

        $r = $this->postJson('/api/tax_invoice', ['id' => $sale['id'], 'vat_pct' => 150]);
        $r->assertStatus(422);
    }

    public function test_the_reasons_list_says_not_recorded_once(): void
    {
        $this->admin();
        $source = $this->drug('GUARD SOURCE 20 TABS', 1000, ['active_ingredient' => 'GUARDINE']);
        $this->drug('GUARD TWIN 20 TABS', 900, ['active_ingredient' => 'GUARDINE']);

        $alt = $this->api('alternatives', ['id' => $source]);

        $this->assertNotEmpty($alt['others'], 'the twin is listed as a near match');
        $blank = array_values(array_filter($alt['others'][0]['differs'], fn ($x) => str_contains($x, 'مش مسجل')));
        $this->assertCount(1, $blank, 'one line for the whole row, not one per field');
    }
}
