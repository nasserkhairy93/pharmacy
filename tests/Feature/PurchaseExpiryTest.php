<?php

namespace Tests\Feature;

/**
 * Expired stock must not walk onto the shelf because someone typed an old date. The app refuses it and
 * says why; only an admin can record an old batch on purpose, for a stocktake or a backdated invoice.
 */
class PurchaseExpiryTest extends PharmacyBase
{
    private function invoice(int $drugId, string $expiry, array $extra = []): array
    {
        return array_merge(['supplier' => 'مورد النيل', 'supplier_invoice_no' => 'INV-1', 'invoice_date' => '2026-12-04',
            'lines' => [['drug_id' => $drugId, 'qty' => 5, 'batch_no' => 'B1', 'expiry' => $expiry, 'cost' => '10.00']]], $extra);
    }

    public function test_a_past_expiry_is_refused_with_a_reason(): void
    {
        $this->admin();
        $d = $this->drug('OLD DATE 20 TABS', 2000);

        $r = $this->postJson('/api/purchase_save', $this->invoice($d, '2025-01'));

        $r->assertStatus(422);
        $this->assertStringContainsString('عدّت', (string) $r->json('error'));
        $this->assertSame(0, $this->onHand($d), 'nothing reached the shelf');
    }

    public function test_the_expiry_month_itself_is_still_good(): void
    {
        $this->admin();
        $d = $this->drug('THIS MONTH 20 TABS', 2000);

        $this->api('purchase_save', $this->invoice($d, '2026-12'));

        $this->assertSame(5, $this->onHand($d));
    }

    public function test_an_admin_can_record_an_old_batch_on_purpose(): void
    {
        $this->admin();
        $d = $this->drug('BACKDATED 20 TABS', 2000);

        $this->api('purchase_save', $this->invoice($d, '2025-01', ['allow_expired' => true]));

        $this->assertSame(5, $this->onHand($d));
    }

    public function test_a_pharmacist_cannot_use_the_override(): void
    {
        $this->admin();
        $d = $this->drug('NO OVERRIDE 20 TABS', 2000);

        $this->pharmacist();
        $r = $this->postJson('/api/purchase_save', $this->invoice($d, '2025-01', ['allow_expired' => true]));

        $r->assertStatus(422);
        $this->assertSame(0, $this->onHand($d));
    }
}
