<?php

namespace Tests\Feature;

/**
 * The allergy and the pregnancy belong to the patient, not to one invoice. They come back on the next
 * visit, and the warning fires from the file even when nobody retyped them.
 */
class CustomerSafetyTest extends PharmacyBase
{
    public function test_the_allergy_and_the_pregnancy_are_kept_on_the_customer_file(): void
    {
        $this->admin();
        $id = (int) $this->api('customer_save', ['name' => 'أم أحمد', 'phone' => '01001234567',
            'credit_limit' => 0, 'allergies' => 'بنسلين', 'pregnant' => 1])['id'];

        $c = $this->api('customer_get', ['id' => $id]);

        $this->assertSame('بنسلين', $c['allergies']);
        $this->assertSame(1, $c['pregnant']);
    }

    public function test_a_sale_saves_what_the_counter_said_about_the_patient(): void
    {
        $this->admin();
        $id = (int) $this->api('customer_save', ['name' => 'أبو محمد', 'phone' => '01007654321', 'credit_limit' => 0])['id'];
        $d = $this->drug('AUGMENTIN 625 14 TABS', 6000, ['active_ingredient' => 'AMOXICILLIN']);
        $this->buy($d, 5, '2027-06', '50.00');

        $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'discount_pct' => 0,
            'customer_id' => $id, 'allergies' => 'بنسلين']);

        $this->assertSame('بنسلين', $this->api('customer_get', ['id' => $id])['allergies']);
    }

    public function test_the_next_visit_is_warned_from_the_file_without_retyping(): void
    {
        $this->admin();
        $id = (int) $this->api('customer_save', ['name' => 'أم محمد', 'phone' => '01001112223',
            'credit_limit' => 0, 'allergies' => 'بنسلين'])['id'];
        $d = $this->drug('AUGMENTIN 1 GM 14 TABS', 8000, ['active_ingredient' => 'AMOXICILLIN']);
        $this->buy($d, 5, '2027-06', '70.00');

        // nothing typed this time: the counter just picks the customer
        $sale = $this->api('sale_save', ['lines' => [['drug_id' => $d, 'qty' => 1]], 'discount_pct' => 0, 'customer_id' => $id]);

        $rx = $this->api('interaction_check', ['drug_ids' => [$d],
            'allergies' => $this->api('customer_get', ['id' => $id])['allergies']]);
        $this->assertSame('allergy', $rx['warnings'][0]['kind']);
        $this->assertNotEmpty($sale['ref']);
    }

    public function test_editing_a_customer_without_the_new_fields_keeps_the_allergy(): void
    {
        $this->admin();
        $id = (int) $this->api('customer_save', ['name' => 'سامي', 'phone' => '01005556667',
            'credit_limit' => 0, 'allergies' => 'سلفا'])[ 'id'];

        $this->api('customer_save', ['id' => $id, 'name' => 'سامي', 'phone' => '01005556667', 'credit_limit' => 0]);

        $this->assertSame('سلفا', $this->api('customer_get', ['id' => $id])['allergies'], 'an old form does not wipe it');
    }
}
