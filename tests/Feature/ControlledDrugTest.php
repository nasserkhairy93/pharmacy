<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/**
 * A narcotic leaves the shelf through the pharmacist, and every sale of it is written down with the
 * invoice number. This is the safe minimum: it still needs a pharmacist to review the rule.
 */
class ControlledDrugTest extends PharmacyBase
{
    private function controlledDrug(): int
    {
        $id = $this->drug('CONTROLLED MORPHINE 10 MG', 5000, ['controlled' => 1]);
        $this->buy($id, 10, '2028-06', '30.00');

        return $id;
    }

    public function test_a_cashier_cannot_sell_a_controlled_drug(): void
    {
        $this->admin();
        $d = $this->controlledDrug();
        $this->cashier();

        $r = $this->postJson('/api/sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'discount_pct' => 0]);

        $r->assertStatus(422);
        $this->assertStringContainsString('خاضع للرقابة', (string) $r->json('error'));
        $this->assertSame(10, $this->onHand($d), 'nothing left the shelf');
    }

    public function test_the_pharmacist_sells_it_and_the_sale_is_written_down(): void
    {
        $this->admin();
        $d = $this->controlledDrug();
        $this->pharmacist();

        $sale = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 2]], 'discount_pct' => 0]);

        $this->assertSame(8, $this->onHand($d));
        $row = DB::selectOne("SELECT detail, user_id FROM audit_log WHERE action='controlled_sale' ORDER BY id DESC LIMIT 1");
        $this->assertNotNull($row, 'the sale is in the log');
        $this->assertStringContainsString($sale['ref'], (string) $row->detail, 'the log carries the invoice number');
        $this->assertStringContainsString('CONTROLLED MORPHINE', (string) $row->detail);
    }

    public function test_a_normal_drug_still_sells_from_the_cashier(): void
    {
        $this->admin();
        $d = $this->drug('NORMAL PARACETAMOL 20 TABS', 1000);
        $this->buy($d, 5, '2028-06', '5.00');
        $this->cashier();

        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'discount_pct' => 0]);

        $this->assertSame(4, $this->onHand($d));
    }

    public function test_the_drug_screen_marks_it(): void
    {
        $this->admin();
        $d = $this->controlledDrug();

        $rows = $this->api('drugs', ['q' => 'CONTROLLED'])['rows'];

        $this->assertSame(1, (int) $rows[0]['controlled']);
        $this->assertSame($d, (int) $rows[0]['id']);
    }
}
