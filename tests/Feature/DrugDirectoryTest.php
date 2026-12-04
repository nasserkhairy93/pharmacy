<?php

namespace Tests\Feature;

/**
 * The drug directory: the same active ingredient gives the alternatives a pharmacist can offer,
 * and every price a drug has had is kept so a change can be explained.
 */
class DrugDirectoryTest extends PharmacyBase
{
    /** Record and confirm the specs a match needs, the way a pharmacist does from the drug screen. */
    private function spec(int $id, string $strength, string $form, string $route, string $release): void
    {
        $this->api('drug_spec_save', ['id' => $id, 'strength' => $strength, 'form' => $form,
            'route' => $route, 'release_type' => $release, 'verified' => 1]);
    }

    public function test_alternatives_are_the_other_products_with_the_same_ingredient(): void
    {
        $this->admin();
        $a = $this->drug('PANADOL 20 TAB', 1000, ['active_ingredient' => 'Paracetamol 500mg']);
        $b = $this->drug('ADOL 20 TAB', 800, ['active_ingredient' => 'paracetamol 500MG ']);
        $c = $this->drug('CONGESTAL 20 TAB', 1500, ['active_ingredient' => 'Paracetamol 500mg + Pseudoephedrine']);
        $this->drug('AUGMENTIN 20 TAB', 2000, ['active_ingredient' => 'Amoxicillin']);
        $this->spec($a, '500mg', 'tab', 'oral', 'immediate');
        $this->spec($b, '500MG', 'tab', 'oral', 'immediate');
        $this->spec($c, '500mg', 'tab', 'oral', 'immediate');
        $this->buy($b, 7, '2027-01', '4.00');

        $rows = $this->api('alternatives', ['id' => $a])['rows'];

        $ids = array_column($rows, 'id');
        $this->assertContains($b, $ids, 'the same ingredient in different case and spacing still matches');
        $this->assertNotContains($a, $ids, 'a drug is not its own alternative');
        $this->assertNotContains($c, $ids, 'a combination product is a different ingredient');
        $this->assertSame($b, $rows[0]['id'], 'cheapest first');
        $this->assertSame(800, $rows[0]['price']);
        $this->assertSame(7, $rows[0]['qty']);
        $this->assertTrue($rows[0]['in_stock']);
    }

    public function test_a_drug_with_no_ingredient_has_no_alternatives(): void
    {
        $this->admin();
        $a = $this->drug('NO INGREDIENT TAB', 1000);

        $this->assertSame([], $this->api('alternatives', ['id' => $a])['rows']);
    }

    public function test_a_cashier_can_see_alternatives_without_any_cost(): void
    {
        $this->admin();
        $a = $this->drug('PANADOL 20 TAB', 1000, ['active_ingredient' => 'Paracetamol 500mg']);
        $b = $this->drug('ADOL 20 TAB', 800, ['active_ingredient' => 'Paracetamol 500mg']);
        $this->spec($a, '500mg', 'tab', 'oral', 'immediate');
        $this->spec($b, '500mg', 'tab', 'oral', 'immediate');

        $this->cashier();
        $rows = $this->api('alternatives', ['id' => $a])['rows'];

        $this->assertCount(1, $rows);
        $this->assertArrayNotHasKey('cost', $rows[0]);
        $this->assertArrayNotHasKey('unit_cost', $rows[0]);
    }

    public function test_a_new_price_is_kept_in_the_history_and_an_unchanged_save_is_not(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 20 TAB', 1000);
        $this->assertCount(1, $this->api('price_history', ['id' => $d])['rows'], 'the first price is kept');

        $this->api('drug_save', ['id' => $d, 'name_en' => 'PANADOL 20 TAB', 'price' => '10.00']);
        $this->assertCount(1, $this->api('price_history', ['id' => $d])['rows'], 'saving the same price adds nothing');

        $this->api('drug_save', ['id' => $d, 'name_en' => 'PANADOL 20 TAB', 'price' => '12.50']);
        $history = $this->api('price_history', ['id' => $d])['rows'];
        $this->assertCount(2, $history);
        $this->assertSame(1250, $history[0]['price'], 'newest first');
        $this->assertSame(1000, $history[1]['price']);
        $this->assertNotNull(\Illuminate\Support\Facades\DB::selectOne("SELECT id FROM audit_log WHERE action='price_change' LIMIT 1"));
    }

    public function test_a_cashier_cannot_change_a_price_at_all(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 20 TAB', 1000);

        $this->cashier();
        $this->api('drug_save', ['id' => $d, 'name_en' => 'PANADOL 20 TAB', 'price' => '5.00'], 403);
        $this->assertCount(1, $this->api('price_history', ['id' => $d])['rows']);
    }
}
