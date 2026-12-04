<?php

namespace Tests\Feature;

/**
 * The alternatives screen was safe but useless: with no confirmed specs anywhere on a 25,000 item
 * catalog, every drug showed zero matches. The name now proposes the four specs and one screen
 * confirms them, so the pharmacist gets matches for the drugs actually on the shelf.
 */
class SpecProposalTest extends PharmacyBase
{
    public function test_the_name_proposes_the_four_specs(): void
    {
        $this->admin();
        $id = $this->drug('DICLOFENAC 50MG SR TABS 30', 2000);

        $p = $this->api('drug_get', ['id' => $id])['spec_proposal'];

        $this->assertSame('50 MG', $p['strength']);
        $this->assertSame('tab', $p['form']);
        $this->assertSame('oral', $p['route']);
        $this->assertSame('extended', $p['release_type'], 'SR in the name is a different release');
        $this->assertTrue($p['complete']);
    }

    public function test_an_enteric_coated_name_written_with_dots_is_still_delayed(): void
    {
        $this->admin();
        $id = $this->drug('EPIFENAC 50 MG 20 E.C. TABS.', 2000);

        $p = $this->api('drug_get', ['id' => $id])['spec_proposal'];

        $this->assertSame('delayed', $p['release_type'], 'E.C. is not the plain tablet');
    }

    public function test_a_name_that_does_not_say_enough_is_not_proposed_as_complete(): void
    {
        $this->admin();
        $id = $this->drug('SOMETHING UNKNOWN', 1000);

        $p = $this->api('drug_get', ['id' => $id])['spec_proposal'];

        $this->assertFalse($p['complete'], 'no strength and no form: a person has to fill it in');
    }

    public function test_the_review_lists_what_is_on_the_shelf_and_unconfirmed(): void
    {
        $this->admin();
        $onShelf = $this->drug('PANADOL 500MG 20 TABS', 4000);
        $this->buy($onShelf, 10, '2028-06', '30.00');
        $this->drug('NOT STOCKED 20 TABS', 4000);

        $r = $this->api('spec_review', ['limit' => 50]);
        $names = array_column($r['rows'], 'name_en');

        $this->assertContains('PANADOL 500MG 20 TABS', $names);
        $this->assertNotContains('NOT STOCKED 20 TABS', $names, 'nothing on the shelf, nothing to review yet');
        $this->assertGreaterThanOrEqual(1, $r['ready']);
    }

    public function test_confirming_the_proposal_makes_a_real_match_appear(): void
    {
        $this->admin();
        $a = $this->drug('PANADOL 500MG 20 TABS', 4000, ['active_ingredient' => 'PARACETAMOL']);
        $b = $this->drug('ADOL 500MG 20 TABS', 3000, ['active_ingredient' => 'PARACETAMOL']);
        $this->buy($a, 10, '2028-06', '30.00');
        $this->buy($b, 10, '2028-06', '20.00');

        $this->assertSame([], $this->api('alternatives', ['id' => $a])['rows'], 'nothing qualifies before a person confirms');

        $res = $this->api('spec_apply', ['ids' => [$a, $b]]);
        $this->assertSame(2, $res['confirmed']);

        $r = $this->api('alternatives', ['id' => $a]);
        $this->assertSame([$b], array_column($r['rows'], 'id'), 'same ingredient, same confirmed specs');
        $this->assertTrue($r['source']['verified']);
    }

    public function test_a_confirmed_spec_is_not_overwritten_by_a_later_bulk_confirm(): void
    {
        $this->admin();
        $id = $this->drug('PANADOL 500MG 20 TABS', 4000);
        $this->buy($id, 5, '2028-06', '30.00');
        $this->api('drug_spec_save', ['id' => $id, 'strength' => '500mg', 'form' => 'tab',
            'route' => 'oral', 'release_type' => 'immediate', 'verified' => 1]);

        $this->api('spec_apply', ['ids' => [$id]]);

        $d = $this->api('drug_get', ['id' => $id]);
        $this->assertSame('500mg', $d['strength'], 'the pharmacist spelling stays as they wrote it');
        $this->assertTrue($d['spec_verified']);
    }
}
