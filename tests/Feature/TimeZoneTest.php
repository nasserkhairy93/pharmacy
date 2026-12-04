<?php

namespace Tests\Feature;

use App\Services\Pharmacy;
use Illuminate\Support\Facades\DB;

/** Stored rows stay UTC; people read the clock on the wall, and the day ends when the pharmacy says it does. */
class TimeZoneTest extends PharmacyBase
{
    private function saleAtUtc(string $utc): array
    {
        $d = $this->drug('CLOCK DRUG 20 TABS', 5000);
        $this->buy($d, 20, '2028-01', '30.00');
        $sale = $this->sell([['drug_id' => $d, 'qty' => 2]]);
        DB::update('UPDATE stock_movements SET at=? WHERE sale_id=?', [$utc, $sale['id']]);
        DB::update('UPDATE sales SET at=? WHERE id=?', [$utc, $sale['id']]);

        return $sale;
    }

    private function localOf(string $utc): string
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone('Africa/Cairo'))->format('Y-m-d H:i:s');
    }

    public function test_the_default_clock_is_cairo_and_a_stored_time_reads_as_the_wall_clock(): void
    {
        $this->admin();
        $this->assertSame('Africa/Cairo', $this->api('settings')['timezone']);

        $sale = $this->saleAtUtc('2026-12-03 22:30:00');
        $this->assertSame($this->localOf('2026-12-03 22:30:00'), $this->api('sale_get', ['id' => $sale['id']])['at']);
        $this->assertSame('2026-12-04 00:30:00', $this->api('sale_get', ['id' => $sale['id']])['at']);
    }

    public function test_a_late_night_sale_lands_on_the_local_day_it_was_sold(): void
    {
        $this->admin();
        $this->saleAtUtc('2026-12-03 22:30:00');   // 00:30 on the 4th in Cairo

        $this->assertSame(1, $this->api('daily', ['day' => '2026-12-04'])['invoices']);
        $this->assertSame(0, $this->api('daily', ['day' => '2026-12-03'])['invoices']);
        $this->assertSame(10000, $this->api('daily', ['day' => '2026-12-04'])['revenue']);
    }

    public function test_a_report_for_a_local_day_uses_that_day_and_not_the_server_day(): void
    {
        $this->admin();
        $d = $this->drug('CLOCK DRUG 20 TABS', 5000);
        $this->buy($d, 20, '2028-01', '30.00');
        foreach (['2026-12-03 22:30:00', '2026-12-04 22:30:00'] as $utc) {
            $sale = $this->sell([['drug_id' => $d, 'qty' => 2]]);
            DB::update('UPDATE stock_movements SET at=? WHERE sale_id=?', [$utc, $sale['id']]);
            DB::update('UPDATE sales SET at=? WHERE id=?', [$utc, $sale['id']]);
        }

        $d4 = $this->api('report_sales', ['from' => '2026-12-04', 'to' => '2026-12-04']);
        $this->assertSame(1, $d4['invoices'], 'only the sale that happened on the local 4th');
        $this->assertSame(10000, $d4['revenue']);
        $this->assertSame('2026-12-04', $d4['from']);
    }

    public function test_the_setting_moves_the_clock_and_the_day_boundary(): void
    {
        $this->admin();
        $this->saleAtUtc('2026-12-03 22:30:00');

        $this->api('settings_save', ['timezone' => 'UTC']);
        $this->assertSame(1, $this->api('daily', ['day' => '2026-12-03'])['invoices'], 'stored UTC day, read as UTC');
        $this->assertSame(0, $this->api('daily', ['day' => '2026-12-04'])['invoices']);
        $sale = DB::selectOne('SELECT id FROM sales ORDER BY id DESC LIMIT 1');
        $this->assertSame('2026-12-03 22:30:00', $this->api('sale_get', ['id' => (int) $sale->id])['at']);

        $this->api('settings_save', ['timezone' => 'Africa/Cairo']);
        $this->assertSame(1, $this->api('daily', ['day' => '2026-12-04'])['invoices'], 'back to the Cairo day');
    }

    public function test_a_timezone_that_does_not_exist_is_refused(): void
    {
        $this->admin();
        $this->api('settings_save', ['timezone' => 'Mars/Olympus'], 422);
        $this->assertSame('Africa/Cairo', $this->api('settings')['timezone']);
    }

    public function test_the_stored_rows_are_never_rewritten(): void
    {
        $this->admin();
        $this->saleAtUtc('2026-12-03 22:30:00');
        $this->api('settings_save', ['timezone' => 'Asia/Riyadh']);

        $this->assertSame('2026-12-03 22:30:00', DB::selectOne('SELECT at FROM sales ORDER BY id DESC LIMIT 1')->at);
        $this->assertSame('2026-12-04 01:30:00', $this->api('sale_get', ['id' => (int) DB::selectOne('SELECT id FROM sales ORDER BY id DESC LIMIT 1')->id])['at']);
    }

    public function test_the_shift_starts_at_local_midnight_when_no_shift_was_closed(): void
    {
        $this->admin();
        $ph = app(Pharmacy::class);
        [$midnightUtc] = Pharmacy::dayBounds(Pharmacy::today());
        $this->assertSame($midnightUtc, $ph->shiftStart());
    }
}
