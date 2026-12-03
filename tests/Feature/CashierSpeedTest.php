<?php

namespace Tests\Feature;

/**
 * Speed at the counter: an invoice can be parked while the next customer is served, and the
 * drugs sold last are one click away.
 */
class CashierSpeedTest extends PharmacyBase
{
    private function cart(int $drugId, int $qty = 1, string $price = '10.00'): array
    {
        return [['drug_id' => $drugId, 'qty' => $qty, 'price' => $price, 'name' => 'PANADOL 20 TAB']];
    }

    public function test_a_cashier_parks_an_invoice_and_takes_it_back(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 20 TAB', 1000);
        $this->buy($d, 10, '2027-01', '5.00');

        $this->cashier();
        $hold = $this->api('hold_save', ['name' => 'أبو محمد', 'customer' => 'محمود', 'lines' => $this->cart($d, 2)]);

        $this->assertGreaterThan(0, $hold['id']);
        $this->assertSame(2000, $hold['total']);
        $list = $this->api('holds')['rows'];
        $this->assertCount(1, $list);
        $this->assertSame('أبو محمد', $list[0]['name']);
        $this->assertSame(2000, $list[0]['total']);
        $this->assertSame(1, $list[0]['count']);

        $taken = $this->api('hold_take', ['id' => $hold['id']]);
        $this->assertCount(1, $taken['lines']);
        $this->assertSame($d, $taken['lines'][0]['drug_id']);
        $this->assertSame(2, $taken['lines'][0]['qty']);
        $this->assertSame('محمود', $taken['customer']);
        $this->assertCount(0, $this->api('holds')['rows'], 'a taken invoice is gone from the list');

        // and the invoice that comes back can be sold as it was
        $sale = $this->sell([['drug_id' => $d, 'qty' => 2]]);
        $this->assertSame(2000, $sale['net']);
    }

    public function test_an_empty_invoice_cannot_be_parked(): void
    {
        $this->cashier();
        $this->api('hold_save', ['lines' => []], 422);
        $this->api('hold_save', [], 422);
    }

    public function test_a_parked_invoice_belongs_to_the_person_who_parked_it(): void
    {
        $this->admin();
        $d = $this->drug('CONGESTAL 20 TAB', 1000);
        $this->cashier();
        $hold = $this->api('hold_save', ['lines' => $this->cart($d)]);

        $this->pharmacist();
        $this->api('hold_take', ['id' => $hold['id']], 403);
        $this->api('hold_delete', ['id' => $hold['id']], 403);
        $this->assertCount(0, $this->api('holds')['rows'], 'and it is not even listed for someone else');

        $this->admin();
        $this->assertCount(1, $this->api('holds')['rows'], 'an admin sees every parked invoice');
        $this->api('hold_take', ['id' => $hold['id']]);
    }

    public function test_a_parked_invoice_can_be_thrown_away(): void
    {
        $this->admin();
        $d = $this->drug('AUGMENTIN 20 TAB', 2000);
        $this->cashier();
        $hold = $this->api('hold_save', ['lines' => $this->cart($d, 1, '20.00')]);

        $this->api('hold_delete', ['id' => $hold['id']]);
        $this->assertCount(0, $this->api('holds')['rows']);
        $this->api('hold_take', ['id' => $hold['id']], 404);
    }

    public function test_the_drugs_sold_last_come_back_first(): void
    {
        $this->admin();
        $a = $this->drug('PANADOL 20 TAB', 1000);
        $b = $this->drug('CONGESTAL 20 TAB', 2000);
        $this->buy($a, 5, '2027-01', '5.00');
        $this->buy($b, 5, '2027-01', '10.00');
        $this->sell([['drug_id' => $a, 'qty' => 1]]);
        $this->sell([['drug_id' => $b, 'qty' => 1]]);

        $rows = $this->api('recent_items')['rows'];

        $this->assertSame('CONGESTAL 20 TAB', $rows[0]['name_en'], 'the last one sold is first');
        $this->assertSame(2000, $rows[0]['price']);
        $this->assertSame($b, $rows[0]['id']);
        $this->assertCount(2, $rows);
    }

    public function test_a_cashier_can_use_the_quick_items(): void
    {
        $this->admin();
        $d = $this->drug('VENTOLIN INHALER', 4500);
        $this->buy($d, 3, '2027-01', '30.00');
        $this->sell([['drug_id' => $d, 'qty' => 1]]);

        $this->cashier();
        $this->assertSame($d, $this->api('recent_items')['rows'][0]['id']);
        $this->api('hold_save', ['lines' => $this->cart($d, 1, '45.00')]);
        $this->assertCount(1, $this->api('holds')['rows'], 'a cashier may park and list invoices');
    }
}
