<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * What each role may see and do with money: a cashier never sees cost or profit, never sells at
 * a price other than the official one, never discounts past the admin's limit, and every change
 * of users, settings and imports leaves a line in the audit log.
 */
class PermissionsTest extends PharmacyBase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $f) { @unlink($f); }
        parent::tearDown();
    }

    private function sheet(array $rows): string
    {
        $wb = new Spreadsheet();
        $ws = $wb->getActiveSheet();
        $ws->fromArray(['', 'Item', 'Boxes', 'Loose', 'Total strips', 'Box price', 'Strip price', '', 'Expiry', 'Note'], null, 'A1');
        $line = 2;
        foreach ($rows as $r) { $ws->fromArray($r, null, 'A' . $line++); }
        $path = sys_get_temp_dir() . '/pharmacy-perm-' . uniqid() . '.xlsx';
        (new Xlsx($wb))->save($path);
        $this->files[] = $path;

        return $path;
    }

    private function auditCount(string $action): int
    {
        return (int) DB::selectOne('SELECT COUNT(*) c FROM audit_log WHERE action=?', [$action])->c;
    }

    private function lastAudit(string $action): ?object
    {
        return DB::selectOne('SELECT * FROM audit_log WHERE action=? ORDER BY id DESC LIMIT 1', [$action]);
    }

    /** A drug at 10.00 with 10 units bought at 5.00, set up by the admin. */
    private function stocked(int $price = 1000, array $extra = []): int
    {
        $d = $this->drug('PANADOL 20 TAB', $price, $extra);
        $this->buy($d, 10, '2027-01', '5.00');

        return $d;
    }

    // ------------------------------------------------------------ what a cashier sees

    public function test_the_cashier_dashboard_has_no_profit_and_no_cost(): void
    {
        $this->admin();
        $d = $this->stocked();
        $this->cashier();
        $this->sell([['drug_id' => $d, 'qty' => 2]]);

        $dash = $this->api('dashboard');

        $this->assertFalse($dash['can_see_cost']);
        $this->assertSame(2000, $dash['today']['revenue'], 'the cashier still sees the day takings');
        $this->assertArrayNotHasKey('profit', $dash['today']);
        $this->assertArrayNotHasKey('cost', $dash['today']);

        $this->admin();
        $dash = $this->api('dashboard');
        $this->assertTrue($dash['can_see_cost']);
        $this->assertSame(2000, $dash['today']['revenue']);
        $this->assertSame(1000, $dash['today']['cost'], '2 units at 5.00 cost');
        $this->assertSame(1000, $dash['today']['profit']);
    }

    public function test_the_cashier_never_receives_a_cost_field_from_stock_batches_or_movements(): void
    {
        $this->admin();
        $d = $this->stocked();
        $this->sell([['drug_id' => $d, 'qty' => 1]]);

        $this->cashier();
        $stock = $this->api('stock');
        $this->assertArrayNotHasKey('cost_value', $stock['rows'][0]);
        $this->assertSame(9, $stock['rows'][0]['qty'], 'the cashier still sees the balance');

        $batches = $this->api('batches', ['drug_id' => $d]);
        $this->assertArrayNotHasKey('cost_price', $batches['rows'][0]);
        $this->assertSame(9, $batches['rows'][0]['qty_on_hand']);

        $movements = $this->api('movements', ['drug_id' => $d]);
        $this->assertNotEmpty($movements['rows']);
        foreach ($movements['rows'] as $row) {
            $this->assertArrayNotHasKey('unit_cost', $row);
            $this->assertArrayHasKey('unit_price', $row, 'the selling price is not a secret');
        }

        $alerts = $this->api('alerts');
        foreach (array_merge($alerts['expired'], $alerts['near_expiry']) as $row) {
            $this->assertArrayNotHasKey('cost_price', $row);
        }

        $this->admin();
        $this->assertArrayHasKey('cost_value', $this->api('stock')['rows'][0]);
        $this->assertArrayHasKey('cost_price', $this->api('batches', ['drug_id' => $d])['rows'][0]);
        $this->assertArrayHasKey('unit_cost', $this->api('movements', ['drug_id' => $d])['rows'][0]);
    }

    public function test_the_cashier_invoice_has_no_unit_cost_but_the_admin_sees_it(): void
    {
        $this->admin();
        $d = $this->stocked();

        $this->cashier();
        $saved = $this->sell([['drug_id' => $d, 'qty' => 2]]);
        $this->assertArrayNotHasKey('unit_cost', $saved['lines'][0], 'the save response hides it too');

        $sale = $this->api('sale_get', ['id' => $saved['id']]);
        $this->assertArrayNotHasKey('unit_cost', $sale['lines'][0]);
        $this->assertSame(1000, $sale['lines'][0]['unit_price']);

        $this->admin();
        $sale = $this->api('sale_get', ['id' => $saved['id']]);
        $this->assertSame(500, $sale['lines'][0]['unit_cost']);
    }

    // ------------------------------------------------------------ discount limit

    public function test_the_default_discount_limit_is_ten_percent(): void
    {
        $this->admin();
        $this->assertSame('10', $this->api('settings')['max_discount_pct']);
    }

    public function test_a_cashier_cannot_discount_past_the_admin_limit(): void
    {
        $this->admin();
        $d = $this->stocked();
        $this->api('settings_save', ['max_discount_pct' => 10]);

        $this->cashier();
        $ok = $this->sell([['drug_id' => $d, 'qty' => 1]], 10.0);
        $this->assertSame(1000, $ok['gross']);
        $this->assertSame(900, $ok['net'], 'exactly the limit is allowed');

        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'discount_pct' => 10.5], 422);
        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'discount_pct' => 50], 422);
        $this->assertSame(1, (int) DB::table('sales')->count(), 'a refused sale writes nothing');
    }

    public function test_a_new_limit_from_the_admin_applies_to_the_next_sale(): void
    {
        $this->admin();
        $d = $this->stocked();
        $this->api('settings_save', ['max_discount_pct' => 25]);

        $this->cashier();
        $s = $this->sell([['drug_id' => $d, 'qty' => 1]], 20.0);
        $this->assertSame(800, $s['net']);
        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'discount_pct' => 26], 422);

        $this->admin();
        $this->api('settings_save', ['max_discount_pct' => 0]);
        $this->cashier();
        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'discount_pct' => 1], 422);
    }

    public function test_the_pharmacist_is_held_to_the_same_limit(): void
    {
        $this->admin();
        $d = $this->stocked();
        $this->pharmacist();
        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'discount_pct' => 11], 422);
        $this->sell([['drug_id' => $d, 'qty' => 1]], 10.0);
    }

    public function test_the_admin_may_go_past_the_limit_and_it_is_logged(): void
    {
        $this->admin();
        $d = $this->stocked();
        $s = $this->sell([['drug_id' => $d, 'qty' => 1]], 20.0);

        $this->assertSame(800, $s['net']);
        $row = $this->lastAudit('discount_override');
        $this->assertNotNull($row, 'an above-limit discount leaves a trace');
        $this->assertStringContainsString('20% over cap', $row->detail);
    }

    public function test_the_discount_limit_is_validated(): void
    {
        $this->admin();
        $this->api('settings_save', ['max_discount_pct' => 101], 422);
        $this->api('settings_save', ['max_discount_pct' => -1], 422);
        $this->api('settings_save', ['max_discount_pct' => 'abc'], 422);
        $this->assertSame('10', $this->api('settings')['max_discount_pct']);

        $this->api('settings_save', ['max_discount_pct' => 0]);
        $this->assertSame('0', $this->api('settings')['max_discount_pct']);
        $this->api('settings_save', ['max_discount_pct' => 100]);
        $this->assertSame('100', $this->api('settings')['max_discount_pct']);
    }

    // ------------------------------------------------------------ official price

    public function test_a_cashier_cannot_change_the_price_of_a_drug(): void
    {
        $this->admin();
        $d = $this->stocked();

        $this->cashier();
        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1, 'unit_price' => '5.00']], 'discount_pct' => 0], 422);
        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1, 'unit_price' => '99.00']], 'discount_pct' => 0], 422);
        $this->assertSame(0, (int) DB::table('sales')->count(), 'nothing is written for a refused price');

        $s = $this->sell([['drug_id' => $d, 'qty' => 1, 'unit_price' => '10.00']]);
        $this->assertSame(1000, $s['gross'], 'the official price goes through');
        $this->assertSame(9, $this->onHand($d));
    }

    public function test_a_cashier_may_sell_one_strip_at_the_strip_price(): void
    {
        $this->admin();
        $d = $this->stocked(1000, ['strips_per_box' => 3]);   // 10.00 a box, 3.33 a strip

        $this->cashier();
        $s = $this->sell([['drug_id' => $d, 'qty' => 1, 'unit_price' => '3.33']]);
        $this->assertSame(333, $s['gross']);

        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1, 'unit_price' => '2.50']], 'discount_pct' => 0], 422);
    }

    public function test_a_pharmacist_may_change_the_price_and_it_is_logged(): void
    {
        $this->admin();
        $d = $this->stocked();

        $this->pharmacist();
        $s = $this->sell([['drug_id' => $d, 'qty' => 1, 'unit_price' => '8.00']]);
        $this->assertSame(800, $s['gross']);

        $row = $this->lastAudit('price_override');
        $this->assertNotNull($row);
        $this->assertStringContainsString('PANADOL 20 TAB 8.00', $row->detail);
    }

    // ------------------------------------------------------------ audit log

    public function test_a_role_change_is_logged_with_the_old_and_the_new_role(): void
    {
        $this->admin();
        $cashierId = (int) DB::selectOne("SELECT id FROM ph_users WHERE username='cash'")->id;

        $this->api('user_save', ['id' => $cashierId, 'username' => 'cash', 'full_name' => 'Cashier',
            'role' => 'pharmacist', 'password' => '']);

        $row = $this->lastAudit('user_edit');
        $this->assertNotNull($row, 'a role change is a security event');
        $this->assertStringContainsString('cash', $row->detail);
        $this->assertStringContainsString('cashier -> pharmacist', $row->detail);
        $this->assertStringNotContainsString('password_hash', $row->detail);
        $adminId = (int) DB::selectOne("SELECT id FROM ph_users WHERE username='admin'")->id;
        $this->assertSame($adminId, (int) $row->user_id, 'the log says who made the change');
    }

    public function test_a_new_user_is_logged_with_its_role(): void
    {
        $this->admin();
        $this->api('user_save', ['username' => 'newcash', 'full_name' => 'New', 'role' => 'cashier', 'password' => 'secret1234']);

        $row = $this->lastAudit('user_add');
        $this->assertNotNull($row);
        $this->assertStringContainsString('newcash role=cashier', $row->detail);
    }

    public function test_a_settings_change_is_logged(): void
    {
        $this->admin();
        $this->api('settings_save', ['near_expiry_days' => 60, 'max_discount_pct' => 15]);

        $row = $this->lastAudit('settings');
        $this->assertNotNull($row);
        $this->assertStringContainsString('near_expiry_days=60', $row->detail);
        $this->assertStringContainsString('max_discount_pct=15', $row->detail);
    }

    public function test_an_import_is_logged(): void
    {
        $this->admin();
        $this->drug('PANADOL 500MG 20 TAB', 10000);
        $file = $this->sheet([['1', 'PANADOL 500MG 20 TAB', 10, 0, 200, 100, 5, null, '2027-06-30', '']]);

        $this->api('import_commit', ['file' => $file]);

        $row = $this->lastAudit('import_stock');
        $this->assertNotNull($row);
        $this->assertStringContainsString('OPENING-STOCK', $row->detail);
        $this->assertSame(1, $this->auditCount('import_stock'));
    }
}
