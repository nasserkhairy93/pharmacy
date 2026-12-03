<?php

namespace Tests\Feature;

/** What to order: the drugs at or under their minimum, with a quantity from real sales. */
class ReorderTest extends PharmacyBase
{
    public function test_a_short_item_gets_a_quantity_from_what_it_sold(): void
    {
        $this->admin();
        $d = $this->drug('PANADOL 20 TAB', 1000, ['min_stock' => 10]);
        $this->buy($d, 12, '2027-01', '5.00');
        $this->sell([['drug_id' => $d, 'qty' => 6]]);   // 6 left, minimum 10

        $rows = $this->api('reorder')['rows'];

        $this->assertCount(1, $rows);
        $this->assertSame($d, $rows[0]['id']);
        $this->assertSame(6, $rows[0]['qty']);
        $this->assertSame(6, $rows[0]['sold']);
        $this->assertSame(10, $rows[0]['min_stock']);
        // 6 sold in 30 days = 0.2 a day, 14 days cover = 2.8 -> 3, plus the minimum 10, minus the 6 on hand
        $this->assertSame(7, $rows[0]['suggest']);
    }

    public function test_a_drug_with_enough_stock_is_not_in_the_list(): void
    {
        $this->admin();
        $full = $this->drug('AUGMENTIN 20 TAB', 2000, ['min_stock' => 5]);
        $this->buy($full, 40, '2027-01', '10.00');

        $this->assertSame([], $this->api('reorder')['rows']);
    }

    public function test_a_short_item_that_never_sold_is_suggested_up_to_its_minimum(): void
    {
        $this->admin();
        $d = $this->drug('VENTOLIN INHALER', 4500, ['min_stock' => 4]);
        $this->buy($d, 1, '2027-01', '30.00');

        $rows = $this->api('reorder')['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame(0, $rows[0]['sold']);
        $this->assertSame(3, $rows[0]['suggest'], 'minimum 4 minus the 1 on the shelf');
    }

    public function test_a_catalog_drug_that_was_never_stocked_is_not_suggested(): void
    {
        $this->admin();
        // the catalog loads 25,000 drugs at a default minimum of 5; none of them is stocked yet
        $this->drug('AMOXIL 500 CAPS', 3000, ['min_stock' => 5]);
        $this->drug('ZINNAT 250 TAB', 4000, ['min_stock' => 5]);

        $this->assertSame([], $this->api('reorder')['rows'], 'nothing carried, nothing to order');
    }

    public function test_a_cashier_can_see_the_order_suggestion(): void
    {
        $this->admin();
        $d = $this->drug('CONGESTAL 20 TAB', 1000, ['min_stock' => 5]);
        $this->buy($d, 2, '2027-01', '5.00');

        $this->cashier();
        $rows = $this->api('reorder')['rows'];
        $this->assertCount(1, $rows);
        $this->assertArrayNotHasKey('cost', $rows[0]);
    }
}
