<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/** The settings screen: the pharmacy's own head and foot, the warning windows, and the shift rules. */
class SettingsTest extends PharmacyBase
{
    public function test_the_pharmacy_details_are_saved_and_handed_back(): void
    {
        $this->admin();
        $s = $this->api('settings_save', [
            'pharmacy_name' => 'صيدلية النيل',
            'pharmacy_address' => 'شارع الجمهورية، المنيا',
            'pharmacy_phone' => '086 234 5678',
            'receipt_footer' => 'الاسترجاع خلال 3 أيام بالإيصال',
        ]);

        $this->assertSame('صيدلية النيل', $s['pharmacy_name']);
        $this->assertSame('شارع الجمهورية، المنيا', $s['pharmacy_address']);
        $this->assertSame('086 234 5678', $s['pharmacy_phone']);
        $this->assertSame('الاسترجاع خلال 3 أيام بالإيصال', $s['receipt_footer']);

        $again = $this->api('settings');
        $this->assertSame('صيدلية النيل', $again['pharmacy_name'], 'it survives a fresh read');
        $this->assertNotNull(DB::selectOne("SELECT id FROM audit_log WHERE action='settings' AND detail LIKE '%pharmacy_name%' LIMIT 1"));
    }

    public function test_a_fresh_install_prints_a_sensible_head_and_foot(): void
    {
        $this->admin();
        $s = $this->api('settings');

        $this->assertSame('الصيدلية', $s['pharmacy_name']);
        $this->assertSame('', $s['pharmacy_address']);
        $this->assertSame('شكرًا لزيارتكم', $s['receipt_footer']);
        $this->assertSame('90', $s['near_expiry_days']);
        $this->assertSame('14', $s['low_stock_days']);
        $this->assertSame('12', $s['shift_max_hours']);
        $this->assertSame('1', $s['shift_count_cash']);
    }

    public function test_the_name_cannot_be_blank_and_text_has_a_limit(): void
    {
        $this->admin();
        $this->api('settings_save', ['pharmacy_name' => '   '], 422);
        $this->api('settings_save', ['pharmacy_name' => str_repeat('ا', 81)], 422);
        $this->api('settings_save', ['receipt_footer' => str_repeat('ا', 201)], 422);

        $s = $this->api('settings');
        $this->assertSame('الصيدلية', $s['pharmacy_name'], 'a refused save changes nothing');
    }

    public function test_the_warning_windows_stay_inside_their_range(): void
    {
        $this->admin();
        $this->api('settings_save', ['low_stock_days' => 0]);
        $this->assertSame('0', $this->api('settings')['low_stock_days']);
        $this->api('settings_save', ['low_stock_days' => 181], 422);
        $this->api('settings_save', ['near_expiry_days' => 0], 422);
        $this->api('settings_save', ['shift_max_hours' => 0], 422);
        $this->api('settings_save', ['shift_max_hours' => 49], 422);
        $this->api('settings_save', ['max_discount_pct' => 101], 422);
    }

    public function test_only_the_admin_changes_the_settings(): void
    {
        $this->cashier();
        $this->api('settings_save', ['pharmacy_name' => 'صيدلية تانية'], 403);
        $this->pharmacist();
        $this->api('settings_save', ['pharmacy_name' => 'صيدلية تانية'], 403);
        $this->admin();
        $this->assertSame('الصيدلية', $this->api('settings')['pharmacy_name']);
    }

    public function test_what_runs_out_inside_the_window_is_listed(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 500 MG 20 TABS', 1000);
        $this->buy($d, 10, '2027-01', '5.00');
        $this->sell([['drug_id' => $d, 'qty' => 8]]);   // 8 of 10 gone, 2 left

        $this->api('settings_save', ['low_stock_days' => 30]);
        $a = $this->api('alerts');
        $this->assertSame(30, $a['cover_days']);
        $this->assertCount(1, $a['low_cover']);
        $this->assertSame(2, $a['low_cover'][0]['qty']);
        $this->assertLessThanOrEqual(30, $a['low_cover'][0]['cover_days']);

        $this->api('settings_save', ['low_stock_days' => 0]);
        $a = $this->api('alerts');
        $this->assertSame(0, $a['cover_days']);
        $this->assertSame([], $a['low_cover'], 'zero switches the warning off');
    }

    public function test_a_full_shelf_is_not_a_warning(): void
    {
        $this->admin();
        $d = $this->drug('CONCOR 5 MG 30 TABS', 2000);
        $this->buy($d, 100, '2027-06', '12.00');
        $this->sell([['drug_id' => $d, 'qty' => 2]]);

        $this->api('settings_save', ['low_stock_days' => 7]);
        $a = $this->api('alerts');
        $this->assertSame([], $a['low_cover'], '98 on the shelf covers more than a week');
    }

    public function test_the_shift_says_what_the_drawer_should_hold(): void
    {
        $this->admin();
        $d = $this->drug('INSULIN 5 PEN', 30000);
        $this->buy($d, 5, '2027-01', '200.00');
        $this->sell([['drug_id' => $d, 'qty' => 2]]);

        $shift = $this->api('shift_current');
        $this->assertSame(60000, $shift['revenue']);
        $this->assertSame(0, $shift['credit']);
        $this->assertSame(60000, $shift['cash_expected']);
        $this->assertSame(12, $shift['max_hours']);
        $this->assertTrue($shift['count_cash']);
        $this->assertGreaterThanOrEqual(0, $shift['hours_open']);
    }

    public function test_closing_with_a_count_records_the_gap(): void
    {
        $this->admin();
        $d = $this->drug('INSULIN 5 PEN', 30000);
        $this->buy($d, 5, '2027-01', '200.00');
        $this->sell([['drug_id' => $d, 'qty' => 2]]);

        $closed = $this->api('shift_close', ['counted_cash' => '595.00']);
        $this->assertSame(59500, $closed['counted_cash']);
        $this->assertSame(-500, $closed['cash_diff'], '5.00 short of the expected 600.00');

        $row = DB::selectOne('SELECT * FROM shift_closes WHERE id=?', [$closed['id']]);
        $this->assertSame(59500, (int) $row->counted_cash_cents);
        $this->assertSame(-500, (int) $row->cash_diff_cents);
        $this->assertNotNull(DB::selectOne("SELECT id FROM audit_log WHERE action='shift_close' AND detail LIKE '%counted%' LIMIT 1"));
    }

    public function test_a_shift_still_closes_without_counting(): void
    {
        $this->admin();
        $d = $this->drug('INSULIN 5 PEN', 30000);
        $this->buy($d, 5, '2027-01', '200.00');
        $this->sell([['drug_id' => $d, 'qty' => 1]]);

        $closed = $this->api('shift_close');
        $this->assertNull($closed['counted_cash']);
        $this->assertNull($closed['cash_diff']);
        $row = DB::selectOne('SELECT * FROM shift_closes WHERE id=?', [$closed['id']]);
        $this->assertNull($row->counted_cash_cents);
    }

    public function test_a_count_that_is_not_a_number_is_refused(): void
    {
        $this->admin();
        $d = $this->drug('INSULIN 5 PEN', 30000);
        $this->buy($d, 5, '2027-01', '200.00');
        $this->sell([['drug_id' => $d, 'qty' => 1]]);

        $this->api('shift_close', ['counted_cash' => 'abc'], 422);
        $this->api('shift_close', ['counted_cash' => '-1'], 422);
        $this->assertSame(1, $this->api('shift_current')['invoices'], 'the shift stays open after a refused count');
    }

    public function test_the_users_screen_lists_what_each_role_may_do(): void
    {
        $this->admin();
        $u = $this->api('users');

        $this->assertSame(['admin', 'pharmacist', 'cashier'], $u['roles']);
        $this->assertSame(['admin'], $u['perms']['users']);
        $this->assertSame(['admin', 'pharmacist'], $u['perms']['purchase']);
        $this->assertSame(['admin', 'pharmacist', 'cashier'], $u['perms']['sell']);
    }
}
