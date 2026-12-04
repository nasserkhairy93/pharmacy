<?php

namespace Tests\Feature;

/**
 * The people behind the counter read Arabic. An error that comes back in English is a dead end for a
 * cashier in the middle of a queue, so every message the screen can show has to be Arabic.
 */
class ArabicMessagesTest extends PharmacyBase
{
    private function assertArabic($message, string $where): void
    {
        $text = (string) $message;
        $this->assertNotSame('', $text, $where . ': there is a message');
        $this->assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', $text, $where . ': the message is Arabic, got "' . $text . '"');
    }

    public function test_a_wrong_login_answers_in_arabic(): void
    {
        $r = $this->postJson('/api/login', ['username' => 'admin', 'password' => 'nope']);

        $r->assertStatus(401);
        $this->assertArabic($r->json('error'), 'login');
    }

    public function test_a_zero_quantity_sale_answers_in_arabic(): void
    {
        $this->admin();
        $d = $this->drug('ARABIC QTY 20 TABS', 1000);
        $this->buy($d, 5, '2028-06', '5.00');
        $this->cashier();

        $r = $this->postJson('/api/sale_save', ['lines' => [['drug_id' => $d, 'qty' => 0]], 'discount_pct' => 0]);

        $r->assertStatus(422);
        $this->assertArabic($r->json('error'), 'zero quantity');
    }

    public function test_an_unknown_drug_answers_in_arabic(): void
    {
        $this->cashier();

        $r = $this->postJson('/api/sale_save', ['lines' => [['drug_id' => 99999, 'qty' => 1]], 'discount_pct' => 0]);

        $r->assertStatus(409);
        $this->assertArabic($r->json('error'), 'unknown drug');
    }

    public function test_selling_more_than_the_shelf_has_answers_in_arabic(): void
    {
        $this->admin();
        $d = $this->drug('ARABIC OVERSELL 20 TABS', 1000);
        $this->buy($d, 2, '2028-06', '5.00');

        $r = $this->postJson('/api/sale_save', ['lines' => [['drug_id' => $d, 'qty' => 9]], 'discount_pct' => 0]);

        $r->assertStatus(409);
        $this->assertArabic($r->json('error'), 'oversell');
    }

    public function test_a_purchase_without_a_supplier_answers_in_arabic(): void
    {
        $this->admin();
        $d = $this->drug('ARABIC SUPPLIER 20 TABS', 1000);

        $r = $this->postJson('/api/purchase_save', ['supplier' => '', 'invoice_date' => '2026-12-04',
            'lines' => [['drug_id' => $d, 'qty' => 1, 'batch_no' => 'B1', 'expiry' => '2028-06', 'cost' => '5.00']]]);

        $r->assertStatus(422);
        $this->assertArabic($r->json('error'), 'missing supplier');
    }

    public function test_a_duplicate_drug_name_answers_in_arabic(): void
    {
        $this->admin();
        $this->drug('ARABIC DUPLICATE 20 TABS', 1000);

        $r = $this->postJson('/api/drug_save', ['name_en' => 'ARABIC DUPLICATE 20 TABS', 'name_ar' => '', 'manufacturer' => '', 'price' => '10.00']);

        $r->assertStatus(409);
        $this->assertArabic($r->json('error'), 'duplicate drug');
    }

    public function test_bad_settings_answer_in_arabic(): void
    {
        $this->admin();

        $r = $this->postJson('/api/settings_save', ['pharmacy_name' => 'صيدلية النيل', 'vat_pct' => '150']);

        $r->assertStatus(422);
        $this->assertArabic($r->json('error'), 'bad vat');
    }

    public function test_returning_more_than_was_sold_answers_in_arabic(): void
    {
        $this->admin();
        $d = $this->drug('ARABIC RETURN 20 TABS', 1000);
        $this->buy($d, 5, '2028-06', '5.00');
        $sale = $this->sell([['drug_id' => $d, 'qty' => 1]]);
        $movement = (int) \Illuminate\Support\Facades\DB::selectOne(
            'SELECT id FROM stock_movements WHERE ref=? AND qty<0 LIMIT 1', [$sale['ref']])->id;

        $r = $this->postJson('/api/return_customer', ['sale_movement_id' => $movement, 'qty' => 3]);

        $r->assertStatus(422);
        $this->assertArabic($r->json('error'), 'over return');
    }

    /** Every message the app can throw is Arabic; this catches a new English one slipping in. */
    public function test_no_english_only_message_is_left_in_the_services_or_the_api(): void
    {
        $files = array_merge(glob(base_path('app/Services/*.php')), glob(base_path('app/Http/Controllers/*.php')));
        $bad = [];

        foreach ($files as $file) {
            $src = (string) file_get_contents($file);
            preg_match_all('/(?:PharmacyException|->fail)\(\s*\'([^\']{3,})\'/', $src, $m);
            foreach ($m[1] as $text) {
                if (!preg_match('/[\x{0600}-\x{06FF}]/u', $text)) {
                    $bad[] = basename($file) . ': ' . $text;
                }
            }
        }

        $this->assertSame([], $bad, "these messages are still English:\n" . implode("\n", $bad));
    }
}
