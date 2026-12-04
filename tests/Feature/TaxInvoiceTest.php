<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/** The tax invoice: the seller's registration, the buyer's number, and VAT that is part of the price. */
class TaxInvoiceTest extends PharmacyBase
{
    private function saleOf(int $price): array
    {
        $d = $this->drug('TAX DRUG 20 TABS', $price);
        $this->buy($d, 10, '2028-01', '30.00');

        return $this->sell([['drug_id' => $d, 'qty' => 1]]);
    }

    public function test_medicines_are_exempt_until_the_shop_sets_a_rate(): void
    {
        $this->admin();
        $this->api('settings_save', ['tax_id' => '123-456-789', 'commercial_register' => 'CR-9988']);
        $sale = $this->saleOf(11400);

        $t = $this->api('tax_invoice', ['id' => $sale['id']]);
        $this->assertSame(0, $t['vat_pct']);
        $this->assertSame(0, $t['vat']);
        $this->assertSame(11400, $t['subtotal']);
        $this->assertSame(11400, $t['net']);
        $this->assertSame('123-456-789', $t['seller']['tax_id']);
        $this->assertSame('CR-9988', $t['seller']['commercial_register']);
        $this->assertCount(1, $t['lines']);
    }

    public function test_vat_is_taken_out_of_the_shelf_price_not_added_to_it(): void
    {
        $this->admin();
        $this->api('settings_save', ['vat_pct' => 14]);
        $sale = $this->saleOf(11400);

        $t = $this->api('tax_invoice', ['id' => $sale['id']]);
        $this->assertSame(14, $t['vat_pct']);
        $this->assertSame(1400, $t['vat'], '14 of 114');
        $this->assertSame(10000, $t['subtotal']);
        $this->assertSame(11400, $t['net'], 'the customer still pays what the shelf said');
        $this->assertSame($t['subtotal'] + $t['vat'], $t['net']);
    }

    public function test_the_buyers_tax_number_is_saved_on_the_invoice(): void
    {
        $this->admin();
        $sale = $this->saleOf(5000);

        $r = $this->api('sale_tax_save', ['sale_id' => $sale['id'], 'buyer_tax_id' => '555-777']);
        $this->assertSame('555-777', $r['buyer_tax_id']);
        $this->assertSame('555-777', $this->api('tax_invoice', ['id' => $sale['id']])['buyer_tax_id']);
        $this->assertSame('555-777', $this->api('sale_get', ['id' => $sale['id']])['buyer_tax_id']);
        $this->assertNotNull(DB::selectOne("SELECT id FROM audit_log WHERE action='sale_tax' AND detail LIKE ?", [$sale['ref'] . '%']));
    }

    public function test_a_tax_number_that_is_not_a_number_is_refused(): void
    {
        $this->admin();
        $sale = $this->saleOf(5000);
        $this->api('sale_tax_save', ['sale_id' => $sale['id'], 'buyer_tax_id' => 'abc def'], 422);
        $this->api('sale_tax_save', ['sale_id' => $sale['id'], 'buyer_tax_id' => 'x'], 422);
        $this->api('sale_tax_save', ['sale_id' => 999999, 'buyer_tax_id' => '12345'], 404);
        $this->assertSame('', $this->api('tax_invoice', ['id' => $sale['id']])['buyer_tax_id']);
    }

    public function test_the_shop_settings_are_checked(): void
    {
        $this->admin();
        $this->api('settings_save', ['vat_pct' => 101], 422);
        $this->api('settings_save', ['tax_id' => 'has spaces'], 422);
        $this->api('settings_save', ['commercial_register' => 'ok-123']);
        $this->assertSame('ok-123', $this->api('settings')['commercial_register']);
        $this->assertSame('0', $this->api('settings')['vat_pct']);
    }

    public function test_a_cashier_prints_the_tax_invoice_without_the_costs(): void
    {
        $this->admin();
        $sale = $this->saleOf(7000);
        $this->cashier();

        $t = $this->api('tax_invoice', ['id' => $sale['id']]);
        $this->assertSame(7000, $t['net']);
        $this->assertArrayNotHasKey('unit_cost', $t['lines'][0]);
    }
}
