<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/** What each supplier is owed: invoices add, payments and returns take away, nothing is edited. */
class SupplierLedgerTest extends PharmacyBase
{
    public function test_a_purchase_invoice_lands_on_the_supplier_account(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 10, '2027-01', '5.00');       // 50.00

        $rows = $this->api('suppliers')['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame('مورد تجريبي', $rows[0]['name']);
        $this->assertSame(5000, $rows[0]['balance']);
        $this->assertSame(1, $rows[0]['invoices']);
    }

    public function test_a_payment_lowers_the_balance_and_leaves_the_invoice_alone(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $p = $this->buy($d, 10, '2027-01', '5.00');
        $supplierId = $this->api('suppliers')['rows'][0]['id'];

        $s = $this->api('supplier_pay', ['supplier_id' => $supplierId, 'amount' => '30.00', 'method' => 'cash']);
        $this->assertSame(2000, $s['balance']);

        $purchase = DB::selectOne('SELECT * FROM purchases WHERE id=?', [$p['id']]);
        $this->assertSame(5000, (int) $purchase->total_cents, 'the invoice itself never changes');
        $this->assertSame(1, (int) DB::selectOne("SELECT COUNT(*) c FROM audit_log WHERE action='supplier_payment'")->c);
    }

    public function test_a_return_credit_is_its_own_line(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 10, '2027-01', '5.00');
        $supplierId = $this->api('suppliers')['rows'][0]['id'];

        $this->api('supplier_pay', ['supplier_id' => $supplierId, 'amount' => '10.00', 'method' => 'return',
            'note' => '5 علب تالفة رجعت للمورد'], 200);
        $s = $this->api('suppliers')['rows'][0];
        $this->assertSame(4000, $s['balance']);

        $st = $this->api('supplier_statement', ['id' => $supplierId]);
        $kinds = array_map(fn ($r) => $r['kind'], $st['ledger']);
        $this->assertContains('invoice', $kinds);
        $this->assertContains('return', $kinds);
    }

    public function test_a_return_credit_needs_a_reason(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 10, '2027-01', '5.00');
        $supplierId = $this->api('suppliers')['rows'][0]['id'];

        $this->api('supplier_pay', ['supplier_id' => $supplierId, 'amount' => '10.00', 'method' => 'return'], 422);
    }

    public function test_a_cashier_cannot_record_a_payment(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 10, '2027-01', '5.00');
        $supplierId = $this->api('suppliers')['rows'][0]['id'];

        $this->cashier();
        $this->api('supplier_pay', ['supplier_id' => $supplierId, 'amount' => '10.00'], 403);
        $this->api('supplier_save', ['name' => 'مورد جديد'], 403);
        $this->api('suppliers', [], 403);
        $this->assertSame(5000, (int) DB::selectOne('SELECT COALESCE(SUM(amount_cents),0) s FROM supplier_ledger')->s);
    }

    public function test_the_reports_screen_sees_the_total_owed(): void
    {
        $this->admin();
        $a = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($a, 10, '2027-01', '5.00');                          // 50.00 to supplier A
        $this->api('purchase_save', ['supplier' => 'مورد تاني', 'supplier_invoice_no' => 'X2', 'invoice_date' => '2026-12-01',
            'lines' => [['drug_id' => $a, 'qty' => 4, 'batch_no' => 'B2', 'expiry' => '2027-02', 'cost' => '10.00']]]);   // 40.00

        $owed = $this->api('report_owed');
        $this->assertSame(9000, $owed['total']);
        $this->assertSame(2, $owed['count']);
    }

    public function test_a_supplier_can_be_added_by_hand_and_is_not_duplicated(): void
    {
        $this->admin();
        $s = $this->api('supplier_save', ['name' => 'شركة النيل', 'phone' => '0223456789']);
        $this->assertSame('شركة النيل', $s['name']);
        $this->assertSame(0, $s['balance']);
        $this->api('supplier_save', ['name' => 'شركة النيل'], 409);
    }
}
