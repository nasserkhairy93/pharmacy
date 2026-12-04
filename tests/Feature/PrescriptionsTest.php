<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** A photo of the prescription, kept with the invoice on this machine. */
class PrescriptionsTest extends PharmacyBase
{
    private function sale(): array
    {
        $d = $this->drug('PANADOL 500 MG 20 TABS', 2500);
        $this->buy($d, 10, '2027-01', '5.00');

        return $this->sell([['drug_id' => $d, 'qty' => 2]]);
    }

    private function upload(int $saleId, string $name = 'rx.jpg', string $mime = 'image/jpeg')
    {
        return $this->post('/api/prescription', ['sale_id' => $saleId, 'photo' => UploadedFile::fake()->image($name, 40, 60)],
            ['Accept' => 'application/json']);
    }

    public function test_a_photo_lands_on_the_invoice_and_the_file_is_kept(): void
    {
        $this->admin();
        $sale = $this->sale();

        $r = $this->upload($sale['id']);
        $r->assertOk();
        $rows = $r->json('rows');
        $this->assertCount(1, $rows);
        $this->assertStringStartsWith('/api/prescription/', $rows[0]['url']);
        $this->assertGreaterThan(0, $rows[0]['bytes']);

        $inv = $this->api('sale_get', ['id' => $sale['id']]);
        $this->assertCount(1, $inv['prescriptions'], 'the invoice hands the photo back');
        $this->assertNotNull(DB::selectOne("SELECT id FROM audit_log WHERE action='prescription' AND detail LIKE ?", [$sale['ref'] . '%']));

        // the file itself opens for a signed-in user, and only then
        $id = $rows[0]['id'];
        $this->get('/api/prescription/' . $id)->assertOk();
        $this->flushSession();
        $this->get('/api/prescription/' . $id)->assertStatus(401);
    }

    public function test_an_invoice_can_hold_more_than_one_photo(): void
    {
        $this->admin();
        $sale = $this->sale();
        $this->upload($sale['id'])->assertOk();
        $this->upload($sale['id'], 'rx2.png')->assertOk();

        $this->assertCount(2, $this->api('sale_get', ['id' => $sale['id']])['prescriptions']);
    }

    public function test_something_that_is_not_an_image_is_refused(): void
    {
        $this->admin();
        $sale = $this->sale();
        $r = $this->post('/api/prescription', ['sale_id' => $sale['id'],
            'photo' => UploadedFile::fake()->create('scan.pdf', 40, 'application/pdf')], ['Accept' => 'application/json']);
        $r->assertStatus(422);
        $this->assertSame(0, (int) DB::selectOne('SELECT COUNT(*) c FROM prescriptions')->c);
    }

    public function test_a_photo_without_an_invoice_is_refused(): void
    {
        $this->admin();
        $this->upload(99999)->assertStatus(404);
    }

    public function test_the_photo_can_be_removed_and_the_file_goes_with_it(): void
    {
        $this->admin();
        $sale = $this->sale();
        $row = $this->upload($sale['id'])->json('rows')[0];

        $this->api('prescription_delete', ['id' => $row['id']]);
        $this->assertSame([], $this->api('sale_get', ['id' => $sale['id']])['prescriptions']);
        $this->assertSame(0, (int) DB::selectOne('SELECT COUNT(*) c FROM prescriptions')->c);
        $this->get('/api/prescription/' . $row['id'])->assertStatus(404);
    }

    public function test_a_cashier_may_attach_the_photo(): void
    {
        $this->admin();
        $sale = $this->sale();
        $this->cashier();
        $this->upload($sale['id'])->assertOk();
    }
}
