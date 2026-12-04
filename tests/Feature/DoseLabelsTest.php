<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;

/** The Arabic dosing sticker: what to take, how often, when, and for how long. */
class DoseLabelsTest extends PharmacyBase
{
    private function sale(): array
    {
        $d = $this->drug('AUGMENTIN 625 MG 14 TABS', 9500);
        $this->buy($d, 10, '2027-01', '70.00');

        return $this->sell([['drug_id' => $d, 'qty' => 1]]) + ['drug_id' => $d];
    }

    public function test_instructions_are_saved_against_the_item_and_come_back_on_the_invoice(): void
    {
        $this->admin();
        $sale = $this->sale();

        $r = $this->api('dose_save', ['sale_id' => $sale['id'], 'drug_id' => $sale['drug_id'],
            'dose' => 'قرص', 'times' => 3, 'timing' => 'بعد الأكل', 'days' => 7, 'note' => 'للالتهاب']);

        $this->assertCount(1, $r['rows']);
        $this->assertSame('قرص', $r['rows'][0]['dose']);
        $this->assertSame(3, $r['rows'][0]['times']);
        $this->assertSame('بعد الأكل', $r['rows'][0]['timing']);
        $this->assertSame(7, $r['rows'][0]['days']);
        $this->assertSame('AUGMENTIN 625 MG 14 TABS', $r['rows'][0]['name_en']);

        $inv = $this->api('sale_get', ['id' => $sale['id']]);
        $this->assertCount(1, $inv['labels'], 'the invoice carries the sticker');
        $this->assertNotNull(DB::selectOne("SELECT id FROM audit_log WHERE action='dose_label' AND detail LIKE ?", [$sale['ref'] . '%']));
    }

    public function test_saving_again_changes_the_same_sticker_instead_of_adding_one(): void
    {
        $this->admin();
        $sale = $this->sale();
        $this->api('dose_save', ['sale_id' => $sale['id'], 'drug_id' => $sale['drug_id'], 'dose' => 'قرص', 'times' => 3, 'timing' => 'بعد الأكل', 'days' => 7]);
        $r = $this->api('dose_save', ['sale_id' => $sale['id'], 'drug_id' => $sale['drug_id'], 'dose' => 'قرصين', 'times' => 2, 'timing' => 'قبل النوم', 'days' => 5]);

        $this->assertCount(1, $r['rows']);
        $this->assertSame('قرصين', $r['rows'][0]['dose']);
        $this->assertSame(2, $r['rows'][0]['times']);
    }

    public function test_an_item_that_is_not_on_the_invoice_is_refused(): void
    {
        $this->admin();
        $sale = $this->sale();
        $other = $this->drug('PANADOL 500 MG 20 TABS', 2500);

        $this->api('dose_save', ['sale_id' => $sale['id'], 'drug_id' => $other, 'dose' => 'قرص', 'times' => 1], 422);
    }

    public function test_the_numbers_stay_inside_their_range(): void
    {
        $this->admin();
        $sale = $this->sale();
        $this->api('dose_save', ['sale_id' => $sale['id'], 'drug_id' => $sale['drug_id'], 'dose' => 'قرص', 'times' => 7], 422);
        $this->api('dose_save', ['sale_id' => $sale['id'], 'drug_id' => $sale['drug_id'], 'dose' => 'قرص', 'times' => -1], 422);
        $this->api('dose_save', ['sale_id' => $sale['id'], 'drug_id' => $sale['drug_id'], 'dose' => 'قرص', 'times' => 2, 'days' => 400], 422);
        $this->assertSame(0, (int) DB::selectOne('SELECT COUNT(*) c FROM dose_labels')->c);
    }

    public function test_a_sticker_can_be_removed(): void
    {
        $this->admin();
        $sale = $this->sale();
        $row = $this->api('dose_save', ['sale_id' => $sale['id'], 'drug_id' => $sale['drug_id'], 'dose' => 'قرص', 'times' => 2])['rows'][0];

        $this->api('dose_delete', ['id' => $row['id']]);
        $this->assertSame([], $this->api('sale_get', ['id' => $sale['id']])['labels']);
    }

    public function test_a_cashier_writes_the_instructions_too(): void
    {
        $this->admin();
        $sale = $this->sale();
        $this->cashier();
        $r = $this->api('dose_save', ['sale_id' => $sale['id'], 'drug_id' => $sale['drug_id'], 'dose' => '5 مل', 'times' => 3, 'timing' => 'بعد الأكل', 'days' => 5]);
        $this->assertSame('5 مل', $r['rows'][0]['dose']);
    }
}
