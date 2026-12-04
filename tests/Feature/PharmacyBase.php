<?php

namespace Tests\Feature;

use App\Services\Pharmacy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Shared setup: a fresh in-memory database with one user per role. */
abstract class PharmacyBase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Pharmacy::resetTz();
        $ph = app(Pharmacy::class);
        $ph->createFirstAdmin('admin', 'admin1234');
        $ph->userSave(['username' => 'pharma', 'password' => 'pharma1234', 'role' => 'pharmacist'], ['id' => 1]);
        $ph->userSave(['username' => 'cash', 'password' => 'cash1234', 'role' => 'cashier'], ['id' => 1]);
    }

    protected function as(string $username, string $password): static
    {
        $this->flushSession();
        $this->postJson('/api/login', ['username' => $username, 'password' => $password])->assertOk();

        return $this;
    }

    protected function admin(): static { return $this->as('admin', 'admin1234'); }
    protected function pharmacist(): static { return $this->as('pharma', 'pharma1234'); }
    protected function cashier(): static { return $this->as('cash', 'cash1234'); }

    protected function api(string $action, array $body = [], int $status = 200)
    {
        $r = $this->postJson('/api/' . $action, $body);
        $r->assertStatus($status);

        return $r->json();
    }

    protected function drug(string $nameEn, int $price = 1000, array $extra = []): int
    {
        return (int) $this->api('drug_save', array_merge([
            'name_en' => $nameEn, 'name_ar' => '', 'manufacturer' => '', 'price' => number_format($price / 100, 2, '.', ''),
        ], $extra))['id'];
    }

    protected function buy(int $drugId, int $qty, string $expiry, string $cost = '5.00', string $batchNo = '-'): array
    {
        return $this->api('purchase_save', [
            // tests need stock that is already old on the shelf, which the app only lets an admin record
            'allow_expired' => true,
            'supplier' => 'مورد تجريبي', 'supplier_invoice_no' => 'INV-' . $batchNo, 'invoice_date' => '2026-12-01',
            'lines' => [['drug_id' => $drugId, 'qty' => $qty, 'batch_no' => $batchNo, 'expiry' => $expiry, 'cost' => $cost]],
        ]);
    }

    protected function sell(array $lines, float $discount = 0): array
    {
        return $this->api('sale_save', ['lines' => $lines, 'discount_pct' => $discount, 'customer' => '']);
    }

    protected function batchQty(int $drugId, string $expiry): int
    {
        return (int) (DB::selectOne('SELECT qty_on_hand q FROM batches WHERE drug_id=? AND expiry=?', [$drugId, $expiry])->q ?? 0);
    }

    protected function ledgerSum(int $drugId): int
    {
        return (int) DB::selectOne('SELECT COALESCE(SUM(qty),0) s FROM stock_movements WHERE drug_id=?', [$drugId])->s;
    }

    protected function onHand(int $drugId): int
    {
        return (int) DB::selectOne('SELECT COALESCE(SUM(qty_on_hand),0) s FROM batches WHERE drug_id=?', [$drugId])->s;
    }
}
