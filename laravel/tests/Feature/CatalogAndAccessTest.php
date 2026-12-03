<?php

namespace Tests\Feature;

use App\Services\Arabic;
use Illuminate\Support\Facades\DB;

/** Catalog search (including the Arabic spellings a cashier actually types), barcodes and role limits. */
class CatalogAndAccessTest extends PharmacyBase
{
    public function test_search_finds_the_catalog_spelling_when_the_cashier_types_it_the_way_it_is_said(): void
    {
        $this->admin();
        $this->drug('PANADOL ADVANCE 24 TAB', 4600, ['name_ar' => 'بانادول أدفانسي']);

        $hit = $this->api('drugs', ['q' => 'بنادول'])['rows'];      // ب instead of با
        $this->assertCount(1, $hit);
        $this->assertSame('PANADOL ADVANCE 24 TAB', $hit[0]['name_en']);

        $this->assertCount(1, $this->api('drugs', ['q' => 'بانادول'])['rows'], 'the exact spelling still works');
        $this->assertCount(1, $this->api('drugs', ['q' => 'panadol'])['rows'], 'English works');
    }

    public function test_search_ignores_diacritics_and_letter_shapes(): void
    {
        $this->admin();
        $this->drug('AUGMENTIN 1 GM 16 TAB', 12000, ['name_ar' => 'أوجمنتين ١ جم']);

        foreach (['اوجمنتين', 'أوجمنتين', 'أوجمنتين 1 جم'] as $q) {
            $this->assertCount(1, $this->api('drugs', ['q' => $q])['rows'], 'query: ' . $q);
        }
        $this->assertSame('اوجمنتين 1 جم', Arabic::key('أوجمنتين ١ جم'));
    }

    public function test_search_by_active_ingredient(): void
    {
        $this->admin();
        $this->drug('PARACETAMOL 500 20 TAB', 1500, ['active_ingredient' => 'PARACETAMOL']);
        $this->drug('AMOXICILLIN 500 20 CAP', 3000, ['active_ingredient' => 'AMOXICILLIN']);

        $rows = $this->api('drugs', ['q' => 'paracetamol'])['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame('PARACETAMOL 500 20 TAB', $rows[0]['name_en']);
    }

    public function test_a_barcode_lookup_returns_the_drug(): void
    {
        $this->admin();
        $id = $this->drug('BARCODE DRUG 20 TAB', 1000, ['barcode' => '6221001234567']);

        $this->assertSame($id, $this->api('drug_barcode', ['code' => '6221001234567'])['id']);
        $this->api('drug_barcode', ['code' => '0000000000000'], 404);
    }

    public function test_two_drugs_cannot_share_a_barcode(): void
    {
        $this->admin();
        $this->drug('FIRST 20 TAB', 1000, ['barcode' => '111']);
        $this->api('drug_save', ['name_en' => 'SECOND 20 TAB', 'barcode' => '111'], 409);
    }

    public function test_the_same_name_and_manufacturer_cannot_be_added_twice(): void
    {
        $this->admin();
        $this->drug('DUPLICATE 20 TAB', 1000, ['manufacturer' => 'HIKMA']);
        $this->api('drug_save', ['name_en' => 'DUPLICATE 20 TAB', 'manufacturer' => 'HIKMA'], 409);
        $this->api('drug_save', ['name_en' => 'DUPLICATE 20 TAB', 'manufacturer' => 'OTHER'], 200);
    }

    public function test_a_cashier_cannot_buy_stock_or_open_the_day_report(): void
    {
        $this->admin();
        $d = $this->drug('CASHIER LIMITS 20 TAB', 1000);

        $this->cashier();
        $this->api('purchase_save', ['supplier' => 'X', 'lines' => [['drug_id' => $d, 'qty' => 1, 'expiry' => '2027-01', 'cost' => '5']]], 403);
        $this->api('daily', [], 403);
        $this->api('users', [], 403);
        $this->api('adjust', ['batch_id' => 1, 'new_qty' => 1, 'reason' => 'x'], 403);
    }

    public function test_a_cashier_can_still_sell(): void
    {
        $this->admin();
        $d = $this->drug('CASHIER SALE 20 TAB', 1000);
        $this->buy($d, 5, '2027-01', '5.00');

        $this->cashier();
        $s = $this->sell([['drug_id' => $d, 'qty' => 1]]);
        $this->assertSame(1000, $s['net']);
    }

    public function test_the_last_active_admin_cannot_be_demoted(): void
    {
        $this->admin();
        $adminId = (int) DB::selectOne("SELECT id FROM ph_users WHERE username='admin'")->id;

        $this->api('user_save', ['id' => $adminId, 'username' => 'admin', 'role' => 'cashier', 'active' => 1], 409);
        $this->api('user_save', ['id' => $adminId, 'username' => 'admin', 'role' => 'admin', 'active' => 1]);
    }

    public function test_a_short_password_is_refused(): void
    {
        $this->admin();
        $this->api('user_save', ['username' => 'newuser', 'password' => 'short', 'role' => 'cashier'], 422);
    }

    public function test_a_password_change_ends_the_other_sessions(): void
    {
        $this->admin();
        $this->api('change_password', ['current' => 'admin1234', 'password' => 'brandnew1234']);
        $this->api('dashboard', [], 401);
        $this->as('admin', 'brandnew1234');
        $this->api('dashboard');
    }

    public function test_wrong_password_and_unknown_actions(): void
    {
        $this->postJson('/api/login', ['username' => 'admin', 'password' => 'nope'])->assertStatus(401);
        $this->admin();
        $this->postJson('/api/not_an_action')->assertStatus(404);
        $this->api('dashboard', [], 200);
    }

    public function test_the_phone_scanner_address_is_reported(): void
    {
        $this->admin();
        $r = $this->api('phone_info');
        $this->assertArrayHasKey('url', $r);
        $this->assertArrayHasKey('alive', $r);
    }

    public function test_the_settings_round_trip(): void
    {
        $this->admin();
        $this->api('settings_save', ['near_expiry_days' => 45]);
        $this->assertSame('45', $this->api('settings')['near_expiry_days']);
        $this->api('settings_save', ['near_expiry_days' => 0], 422);
    }
}
