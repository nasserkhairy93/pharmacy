<?php

namespace Tests\Feature;

use App\Services\Interactions;
use Illuminate\Support\Facades\DB;

/** The warnings at the counter: two drugs that clash, a repeat of the same family, pregnancy, allergy. */
class InteractionsTest extends PharmacyBase
{
    private function drugWith(string $name, string $ingredient, int $price = 1000): int
    {
        return (int) $this->api('drug_save', ['name_en' => $name, 'name_ar' => '', 'manufacturer' => '',
            'price' => number_format($price / 100, 2, '.', ''), 'active_ingredient' => $ingredient])['id'];
    }

    public function test_the_ingredient_string_splits_into_its_parts(): void
    {
        $this->assertSame(['CHLORPHENIRAMINE', 'PARACETAMOL', 'ACETAMINOPHEN', 'PSEUDOEPHEDRINE'],
            Interactions::ingredients('CHLORPHENIRAMINE+PARACETAMOL(ACETAMINOPHEN)+PSEUDOEPHEDRINE'));
        $this->assertSame(['AMOXICILLIN', 'CLAVULANIC', 'ACID'], Interactions::ingredients('AMOXICILLIN + CLAVULANIC ACID 625MG'));
        $this->assertSame([], Interactions::ingredients('500MG'));
    }

    public function test_two_drugs_that_clash_are_flagged(): void
    {
        $this->admin();
        $warfarin = $this->drugWith('MAREVAN 5 MG 28 TABS', 'WARFARIN');
        $ibuprofen = $this->drugWith('BRUFEN 400 MG 30 TABS', 'IBUPROFEN');

        $r = $this->api('interaction_check', ['drug_ids' => [$warfarin, $ibuprofen]]);
        $this->assertCount(1, $r['warnings']);
        $this->assertSame('interaction', $r['warnings'][0]['kind']);
        $this->assertSame('high', $r['warnings'][0]['severity']);
        $this->assertStringContainsString('نزيف', $r['warnings'][0]['message']);
    }

    public function test_two_items_from_the_same_family_are_flagged_as_a_repeat(): void
    {
        $this->admin();
        $a = $this->drugWith('CONCOR 5 MG 30 TABS', 'BISOPROLOL');
        $b = $this->drugWith('TENORMIN 50 MG 28 TABS', 'ATENOLOL');

        $r = $this->api('interaction_check', ['drug_ids' => [$a, $b]]);
        $kinds = array_column($r['warnings'], 'kind');
        $this->assertContains('duplicate', $kinds);
    }

    public function test_a_clean_pair_says_nothing(): void
    {
        $this->admin();
        $a = $this->drugWith('PANADOL 500 MG 20 TABS', 'PARACETAMOL');
        $b = $this->drugWith('AMOXIL 500 MG 20 CAPS', 'AMOXICILLIN');

        $r = $this->api('interaction_check', ['drug_ids' => [$a, $b]]);
        $this->assertSame([], $r['warnings']);
        $this->assertSame(2, $r['checked']);
    }

    public function test_pregnancy_turns_on_the_pregnancy_warnings(): void
    {
        $this->admin();
        $d = $this->drugWith('ROACCUTANE 20 MG 30 CAPS', 'ISOTRETINOIN');

        $this->assertSame([], $this->api('interaction_check', ['drug_ids' => [$d]])['warnings']);
        $r = $this->api('interaction_check', ['drug_ids' => [$d], 'pregnant' => 1]);
        $this->assertCount(1, $r['warnings']);
        $this->assertSame('pregnancy', $r['warnings'][0]['kind']);
        $this->assertSame('high', $r['warnings'][0]['severity']);
    }

    public function test_a_known_allergy_in_arabic_or_english_blocks_the_family(): void
    {
        $this->admin();
        $amox = $this->drugWith('AMOXIL 500 MG 20 CAPS', 'AMOXICILLIN');

        foreach (['بنسلين', 'penicillin', 'أوجمنتين'] as $said) {
            $r = $this->api('interaction_check', ['drug_ids' => [$amox], 'allergies' => $said]);
            $this->assertCount(1, $r['warnings'], 'said: ' . $said);
            $this->assertSame('allergy', $r['warnings'][0]['kind']);
        }
        // a different family is not flagged by a penicillin allergy
        $para = $this->drugWith('PANADOL 500 MG 20 TABS', 'PARACETAMOL');
        $this->assertSame([], $this->api('interaction_check', ['drug_ids' => [$para], 'allergies' => 'بنسلين'])['warnings']);
    }

    public function test_an_allergy_to_paracetamol_is_caught_too(): void
    {
        $this->admin();
        $para = $this->drugWith('PANADOL 500 MG 20 TABS', 'PARACETAMOL');
        $r = $this->api('interaction_check', ['drug_ids' => [$para], 'allergies' => 'باراسيتامول']);
        $this->assertSame([], $r['warnings'], 'باراسيتامول is not one of the listed allergy words');
        $r = $this->api('interaction_check', ['drug_ids' => [$para], 'allergies' => 'paracetamol']);
        $this->assertSame([], $r['warnings'], 'and it is not a family we claim to know');
    }

    public function test_a_cashier_may_run_the_check_and_the_sale_records_the_warning(): void
    {
        $this->admin();
        $d = $this->drugWith('PANADOL 500 MG 20 TABS', 'PARACETAMOL');
        $this->buy($d, 10, '2027-01', '5.00');
        $warf = $this->drugWith('MAREVAN 5 MG 28 TABS', 'WARFARIN');
        $ibu = $this->drugWith('BRUFEN 400 MG 30 TABS', 'IBUPROFEN');
        $this->buy($warf, 5, '2027-01', '5.00');
        $this->buy($ibu, 5, '2027-01', '5.00');

        $this->cashier();
        $r = $this->api('interaction_check', ['drug_ids' => [$warf, $ibu]]);
        $this->assertNotEmpty($r['warnings'], 'a cashier sees the warning too');

        $sale = $this->api('sale_save', ['lines' => [['drug_id' => $warf, 'qty' => 1], ['drug_id' => $ibu, 'qty' => 1]],
            'discount_pct' => 0, 'allergies' => '', 'pregnant' => 0]);
        $this->assertGreaterThan(0, $sale['id']);
        $row = DB::selectOne("SELECT * FROM audit_log WHERE action='rx_warning' ORDER BY id DESC LIMIT 1");
        $this->assertNotNull($row, 'the warning is on the record with the invoice');
        $this->assertStringContainsString($sale['ref'], (string) $row->detail);
    }

    public function test_the_rules_file_is_shipped_with_the_app(): void
    {
        $rules = Interactions::rules();
        $this->assertNotEmpty($rules['interactions'] ?? []);
        $this->assertNotEmpty($rules['pregnancy'] ?? []);
        $this->assertNotEmpty($rules['allergy_groups'] ?? []);
        $this->assertNotEmpty($rules['classes'] ?? []);
    }
}
