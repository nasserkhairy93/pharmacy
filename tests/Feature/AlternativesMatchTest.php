<?php

namespace Tests\Feature;

/**
 * Same active ingredient is not the same medicine. A catalogue match only qualifies when strength,
 * form, route and release type are all recorded and identical on both sides, and a person confirmed
 * them. Everything else is listed as not a replacement, and nothing here substitutes into an invoice.
 */
class AlternativesMatchTest extends PharmacyBase
{
    /** Record and confirm the four specs, the way a pharmacist does from the drug screen. */
    private function spec(int $id, string $strength, string $form, string $route, string $release, bool $verified = true): array
    {
        return $this->api('drug_spec_save', ['id' => $id, 'strength' => $strength, 'form' => $form,
            'route' => $route, 'release_type' => $release, 'verified' => $verified ? 1 : 0]);
    }

    public function test_a_candidate_with_a_different_strength_is_never_a_match(): void
    {
        $this->admin();
        $a = $this->drug('PANADOL 20 TAB', 1000, ['active_ingredient' => 'Paracetamol']);
        $b = $this->drug('PANADOL EXTRA 20 TAB', 1200, ['active_ingredient' => 'Paracetamol']);
        $this->spec($a, '500mg', 'tab', 'oral', 'immediate');
        $this->spec($b, '1g', 'tab', 'oral', 'immediate');

        $r = $this->api('alternatives', ['id' => $a]);

        $this->assertSame([], array_column($r['rows'], 'id'), 'a different strength is not a replacement');
        $this->assertSame([$b], array_column($r['others'], 'id'));
        $this->assertContains('التركيز مختلف', $r['others'][0]['differs']);
        $this->assertSame('مطابقات من الكتالوج لمراجعة الصيدلي', $r['label']);
    }

    public function test_a_candidate_with_a_different_form_is_never_a_match(): void
    {
        $this->admin();
        $a = $this->drug('PANADOL 20 TAB', 1000, ['active_ingredient' => 'Paracetamol']);
        $b = $this->drug('PANADOL SYRUP 100ML', 900, ['active_ingredient' => 'Paracetamol']);
        $this->spec($a, '500mg', 'tab', 'oral', 'immediate');
        $this->spec($b, '500mg', 'syrup', 'oral', 'immediate');

        $r = $this->api('alternatives', ['id' => $a]);

        $this->assertSame([], array_column($r['rows'], 'id'));
        $this->assertContains('الشكل مختلف', $r['others'][0]['differs']);
    }

    public function test_a_candidate_with_a_different_release_type_is_never_a_match(): void
    {
        $this->admin();
        $a = $this->drug('DICLO 50 TAB', 1000, ['active_ingredient' => 'Diclofenac']);
        $b = $this->drug('DICLO SR 50 TAB', 1400, ['active_ingredient' => 'Diclofenac']);
        $this->spec($a, '50mg', 'tab', 'oral', 'immediate');
        $this->spec($b, '50mg', 'tab', 'oral', 'extended');

        $r = $this->api('alternatives', ['id' => $a]);

        $this->assertSame([], array_column($r['rows'], 'id'));
        $this->assertContains('نوع الإطلاق مختلف', $r['others'][0]['differs']);
    }

    public function test_a_candidate_with_unknown_fields_does_not_qualify(): void
    {
        $this->admin();
        $a = $this->drug('PANADOL 20 TAB', 1000, ['active_ingredient' => 'Paracetamol']);
        $b = $this->drug('ADOL 20 TAB', 800, ['active_ingredient' => 'Paracetamol']);
        $this->spec($a, '500mg', 'tab', 'oral', 'immediate');
        $this->api('drug_spec_save', ['id' => $b, 'strength' => '', 'form' => 'tab', 'route' => 'oral',
            'release_type' => 'immediate', 'verified' => 1]);

        $r = $this->api('alternatives', ['id' => $a]);

        $this->assertSame([], array_column($r['rows'], 'id'), 'a blank strength cannot qualify');
        $this->assertContains('التركيز مش مسجل', $r['others'][0]['differs']);
        $this->assertFalse($this->api('drug_get', ['id' => $b])['spec_verified'], 'a blank field cannot be confirmed');
    }

    public function test_a_candidate_whose_specs_were_never_confirmed_does_not_qualify(): void
    {
        $this->admin();
        $a = $this->drug('PANADOL 20 TAB', 1000, ['active_ingredient' => 'Paracetamol']);
        $b = $this->drug('ADOL 20 TAB', 800, ['active_ingredient' => 'Paracetamol']);
        $this->spec($a, '500mg', 'tab', 'oral', 'immediate');
        $this->spec($b, '500mg', 'tab', 'oral', 'immediate', false);

        $r = $this->api('alternatives', ['id' => $a]);

        $this->assertSame([], array_column($r['rows'], 'id'));
        $this->assertContains('المواصفات مش مؤكدة', $r['others'][0]['differs']);
    }

    public function test_an_unconfirmed_source_qualifies_nothing(): void
    {
        $this->admin();
        $a = $this->drug('PANADOL 20 TAB', 1000, ['active_ingredient' => 'Paracetamol']);
        $b = $this->drug('ADOL 20 TAB', 800, ['active_ingredient' => 'Paracetamol']);
        $this->spec($a, '500mg', 'tab', 'oral', 'immediate', false);
        $this->spec($b, '500mg', 'tab', 'oral', 'immediate');

        $r = $this->api('alternatives', ['id' => $a]);

        $this->assertSame('source_not_verified', $r['basis']);
        $this->assertSame([], array_column($r['rows'], 'id'));
    }

    public function test_the_same_specs_on_both_sides_do_match_cheapest_first(): void
    {
        $this->admin();
        $a = $this->drug('PANADOL 20 TAB', 1000, ['active_ingredient' => 'Paracetamol']);
        $b = $this->drug('ADOL 20 TAB', 800, ['active_ingredient' => 'paracetamol']);
        $c = $this->drug('PANADOL JUNIOR 20 TAB', 600, ['active_ingredient' => 'Paracetamol']);
        $this->spec($a, '500mg', 'tab', 'oral', 'immediate');
        $this->spec($b, '500 MG', 'tab', 'oral', 'immediate');
        $this->spec($c, '250mg', 'tab', 'oral', 'immediate');

        $r = $this->api('alternatives', ['id' => $a]);

        $this->assertSame([$b], array_column($r['rows'], 'id'), 'spacing and case do not make a different strength');
        $this->assertSame([$c], array_column($r['others'], 'id'));
        $this->assertSame('same_ingredient_same_specs', $r['basis']);
        $this->assertTrue($r['source']['verified']);
        $this->assertArrayNotHasKey('differs', $r['rows'][0], 'a qualified row carries no difference');
    }

    public function test_a_cashier_sees_the_same_matches_without_cost(): void
    {
        $this->admin();
        $a = $this->drug('PANADOL 20 TAB', 1000, ['active_ingredient' => 'Paracetamol']);
        $b = $this->drug('ADOL 20 TAB', 800, ['active_ingredient' => 'Paracetamol']);
        $this->spec($a, '500mg', 'tab', 'oral', 'immediate');
        $this->spec($b, '500mg', 'tab', 'oral', 'immediate');

        $this->cashier();
        $r = $this->api('alternatives', ['id' => $a]);

        $this->assertCount(1, $r['rows']);
        $this->assertArrayNotHasKey('cost', $r['rows'][0]);
        $this->assertArrayNotHasKey('unit_cost', $r['rows'][0]);
    }
}
