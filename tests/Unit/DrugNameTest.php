<?php

namespace Tests\Unit;

use App\Services\DrugName;
use PHPUnit\Framework\TestCase;

/** Reading form, pack and strength out of the Egyptian trade names. */
class DrugNameTest extends TestCase
{
    public function test_a_film_coated_tablet_with_strength_and_pack(): void
    {
        $d = DrugName::parse('PANADOL ADVANCE 500 MG 24 F.C.TABS.');
        $this->assertSame('tab', $d['dosage_form']);
        $this->assertSame(24, $d['pack_size']);
        $this->assertSame('TAB', $d['pack_unit']);
        $this->assertSame('500 MG', $d['strength']);
    }

    public function test_a_suspension_keeps_the_bottle_volume_as_the_pack(): void
    {
        $d = DrugName::parse('AUGMENTIN 457 MG 70 ML SUSP');
        $this->assertSame('susp', $d['dosage_form']);
        $this->assertSame('457 MG', $d['strength']);
        $this->assertSame(70, $d['pack_size']);
        $this->assertSame('ML', $d['pack_unit']);
    }

    public function test_an_inhaler_has_a_form_and_no_pack(): void
    {
        $d = DrugName::parse('VENTOLIN INHALER');
        $this->assertSame('inhaler', $d['dosage_form']);
        $this->assertNull($d['pack_size']);
    }

    public function test_a_solution_with_only_a_volume_is_a_pack_not_a_strength(): void
    {
        $d = DrugName::parse('RINGER 500 ML');
        $this->assertSame(500, $d['pack_size']);
        $this->assertSame('ML', $d['pack_unit']);
        $this->assertNull($d['strength']);
    }

    public function test_a_percentage_strength(): void
    {
        $d = DrugName::parse('BETADINE 10 % 30 ML SOL');
        $this->assertSame('sol', $d['dosage_form']);
        $this->assertSame('10 %', $d['strength']);
        $this->assertSame(30, $d['pack_size']);
    }

    public function test_units_per_ml_strength(): void
    {
        $d = DrugName::parse('LANTUS 100 IU/ML 10 ML VIAL');
        $this->assertSame('vial', $d['dosage_form']);
        $this->assertSame('100 IU/ML', $d['strength']);
        $this->assertSame(10, $d['pack_size']);
    }

    public function test_capsules_and_sachets(): void
    {
        $c = DrugName::parse('AUGMENTIN 1 GM 16 CAPS');
        $this->assertSame('cap', $c['dosage_form']);
        $this->assertSame(16, $c['pack_size']);
        $this->assertSame('1 GM', $c['strength']);

        $s = DrugName::parse('PANADOL COLD & FLU 10 SACHETS');
        $this->assertSame('sachet', $s['dosage_form']);
        $this->assertSame(10, $s['pack_size']);
    }

    public function test_a_name_with_nothing_readable_stays_empty(): void
    {
        $d = DrugName::parse('9999999999RR');
        $this->assertNull($d['dosage_form']);
        $this->assertNull($d['pack_size']);
        $this->assertNull($d['pack_unit']);
        $this->assertNull($d['strength']);
    }
}
