<?php

namespace Tests\Feature;

/** Barcodes on items: scan or type one, no duplicates, labels, and a distributor file with a preview. */
class BarcodeTest extends PharmacyBase
{
    public function test_a_barcode_can_be_put_on_an_item_without_moving_its_price(): void
    {
        $this->admin();
        $id = $this->drug('PANADOL 500 MG 20 TABS', 2500);

        $r = $this->api('barcode_save', ['drug_id' => $id, 'code' => '6221001234567']);
        $this->assertSame('6221001234567', $r['code']);

        $d = $this->api('drug_get', ['id' => $id]);
        $this->assertSame('6221001234567', $d['barcode']);
        $this->assertSame(2500, $d['price'], 'saving a barcode must not move the price');

        $found = $this->api('barcode_lookup', ['code' => '6221001234567']);
        $this->assertTrue($found['found']);
        $this->assertSame($id, $found['drug']['id']);
    }

    public function test_the_same_barcode_cannot_sit_on_two_items(): void
    {
        $this->admin();
        $a = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $b = $this->drug('PANADOL 500 MG 48 TABS', 5000);
        $this->api('barcode_save', ['drug_id' => $a, 'code' => '6221001234567']);

        $r = $this->postJson('/api/barcode_save', ['drug_id' => $b, 'code' => '6221001234567']);
        $r->assertStatus(409);
        $this->assertStringContainsString('PANADOL 500 MG 20 TABS', (string) $r->json('error'));
    }

    public function test_an_item_without_a_barcode_gets_an_internal_one(): void
    {
        $this->admin();
        $id = $this->drug('VENTOLIN INHALER', 4500);

        $r = $this->api('barcode_internal', ['drug_id' => $id]);
        $this->assertSame('P000001', $r['code']);
        $this->assertSame($id, $this->api('barcode_lookup', ['code' => 'P000001'])['drug']['id']);
        $this->assertArrayNotHasKey('already', $r);
    }

    public function test_the_label_carries_the_bars_and_the_price(): void
    {
        $this->admin();
        $id = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->api('barcode_save', ['drug_id' => $id, 'code' => '6221001234567']);

        $l = $this->api('barcode_label', ['id' => $id]);
        $this->assertSame(2500, $l['price']);
        $this->assertSame('6221001234567', $l['code']);
        $this->assertStringContainsString('<svg', $l['svg']);
        $this->assertGreaterThan(20, substr_count($l['svg'], '<rect'));
    }

    public function test_a_label_is_refused_when_the_item_has_no_barcode(): void
    {
        $this->admin();
        $id = $this->drug('VENTOLIN INHALER', 4500);

        $this->api('barcode_label', ['id' => $id], 422);
    }

    public function test_a_cashier_can_look_up_but_cannot_change_a_barcode(): void
    {
        $this->admin();
        $id = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->api('barcode_save', ['drug_id' => $id, 'code' => '6221001234567']);

        $this->cashier();
        $this->assertSame($id, $this->api('barcode_lookup', ['code' => '6221001234567'])['drug']['id']);
        $this->api('barcode_save', ['drug_id' => $id, 'code' => '6221009999999'], 403);
        $this->api('barcode_internal', ['drug_id' => $id], 403);
        $this->api('barcode_import_preview', ['csv' => "6221009999999,PANADOL 500 MG 20 TABS"], 403);
        $this->api('barcode_import_commit', ['csv' => "6221009999999,PANADOL 500 MG 20 TABS"], 403);
    }

    public function test_a_distributor_file_is_previewed_before_anything_is_written(): void
    {
        $this->admin();
        $a = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $b = $this->drug('PANADOL 500 MG 48 TABS', 5000);
        $this->drug('VENTOLIN INHALER', 4500);
        $csv = "barcode,name\n"
            . "6221001234567,PANADOL 500 MG 20 TABS\n"
            . "6221001234568," . $b . "\n"
            . "6221001234569,NOT IN THE CATALOG\n"
            . "6221001234567,VENTOLIN INHALER\n";

        $p = $this->api('barcode_import_preview', ['csv' => $csv]);
        $this->assertSame(4, $p['rows']);
        $this->assertSame(2, $p['ready']);
        $this->assertSame(1, $p['unmatched']);
        $this->assertSame(1, $p['conflicts']);
        $this->assertSame('', (string) ($this->api('drug_get', ['id' => $a])['barcode'] ?? ''), 'the preview writes nothing');

        $c = $this->api('barcode_import_commit', ['csv' => $csv]);
        $this->assertSame(2, $c['updated']);
        $this->assertSame('6221001234567', $this->api('drug_get', ['id' => $a])['barcode']);
        $this->assertSame('6221001234568', $this->api('drug_get', ['id' => $b])['barcode']);
    }
}
