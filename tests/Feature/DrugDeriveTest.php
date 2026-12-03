<?php

namespace Tests\Feature;

/** Filling form, pack and strength from the item names, with a preview before anything is written. */
class DrugDeriveTest extends PharmacyBase
{
    public function test_the_preview_says_what_will_change_and_writes_nothing(): void
    {
        $this->admin();
        $id = $this->drug('PANADOL ADVANCE 500 MG 24 F.C.TABS.', 4600);

        $r = $this->api('catalog_review');

        $this->assertSame(1, $r['scanned']);
        $this->assertSame(1, $r['changed']);
        $this->assertSame(1, $r['by_field']['dosage_form']);
        $this->assertSame('tab', $r['rows'][0]['after']['dosage_form']);
        $this->assertSame(24, $r['rows'][0]['after']['pack_size']);
        $this->assertSame('500 MG', $r['rows'][0]['after']['strength']);

        $d = $this->api('drug_get', ['id' => $id]);
        $this->assertNull($d['form'], 'the preview must not write');
        $this->assertNull($d['pack_size']);
    }

    public function test_applying_fills_the_fields_and_leaves_stock_alone(): void
    {
        $this->admin();
        $id = $this->drug('AUGMENTIN 457 MG 70 ML SUSP', 5000);
        $this->buy($id, 12, '2027-01', '20.00');

        $r = $this->api('catalog_apply');
        $this->assertSame(1, $r['updated']);

        $d = $this->api('drug_get', ['id' => $id]);
        $this->assertSame('susp', $d['form']);
        $this->assertSame(70, $d['pack_size']);
        $this->assertSame('ML', $d['pack_unit']);
        $this->assertSame('457 MG', $d['strength']);

        $this->assertSame(12, $this->onHand($id), 'stock must not move');

        $this->assertSame(0, $this->api('catalog_apply')['updated'], 'a second run has nothing left to do');
    }

    public function test_a_name_without_a_form_is_reported_not_guessed(): void
    {
        $this->admin();
        $this->drug('9999999999RR', 1200);

        $r = $this->api('catalog_review');
        $this->assertSame(1, $r['no_form']);
        $this->assertSame(0, $r['changed']);
        $this->assertSame(0, $this->api('catalog_apply')['updated']);
    }

    public function test_the_search_filter_limits_the_preview(): void
    {
        $this->admin();
        $this->drug('PANADOL 500 MG 20 TABS', 2000);
        $this->drug('VENTOLIN INHALER', 4500);

        $r = $this->api('catalog_review', ['q' => 'PANADOL']);
        $this->assertSame(1, $r['scanned']);
        $this->assertSame(1, $r['changed']);
    }

    public function test_a_cashier_cannot_fill_the_catalog(): void
    {
        $this->admin();
        $this->drug('PANADOL 500 MG 20 TABS', 2000);

        $this->cashier();
        $this->api('catalog_review', [], 403);
        $this->api('catalog_apply', [], 403);
    }
}
