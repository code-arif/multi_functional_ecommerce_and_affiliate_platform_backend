<?php

namespace Modules\Finance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Finance\Database\Seeders\TaxSeeder;
use Modules\Finance\Models\TaxClass;
use Modules\Finance\Models\TaxRate;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Tests\TestCase;

/**
 * Guards T1: the rates that used to be hardcoded are now data, and the backfill that
 * froze them onto existing lines must add up to the order it belongs to — exactly, not
 * approximately. The backfill allocates in integer cents, so the interesting case is a
 * per-line share that is fractional: the last line absorbs the remainder and the order
 * total still matches to the cent.
 */
class TaxSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_tax_seeder_publishes_todays_rates_and_is_idempotent(): void
    {
        $this->seed(TaxSeeder::class);

        $this->assertSame(1, TaxClass::count(), 'One tax class: Standard.');
        $this->assertSame(4, TaxRate::count(), 'BD, IN, GB and US.');

        $expected = [
            'BD' => 0.0500, // Bangladesh
            'IN' => 0.1800, // India
            'GB' => 0.2000, // United Kingdom
            'US' => 0.0000, // United States
        ];

        foreach ($expected as $country => $rate) {
            $row = TaxRate::where('country', $country)->first();

            $this->assertNotNull($row, "No tax rate seeded for {$country}.");
            $this->assertEqualsWithDelta($rate, (float) $row->rate, 0.00005, "{$country} rate is wrong.");
            $this->assertTrue($row->is_active, "{$country} rate must be active.");
            $this->assertFalse($row->is_inclusive, 'Rates are added on top, never inclusive.');
            $this->assertSame('standard', $row->taxClass->code);
            $this->assertTrue($row->taxClass->is_default);
        }

        // Seeding again — twice — must update, never duplicate.
        $this->seed(TaxSeeder::class);
        $this->seed(TaxSeeder::class);

        $this->assertSame(1, TaxClass::count(), 'Re-seeding duplicated the tax class.');
        $this->assertSame(4, TaxRate::count(), 'Re-seeding duplicated the tax rates.');
        $this->assertEqualsWithDelta(0.05, (float) TaxRate::where('country', 'BD')->value('rate'), 0.00005);
        $this->assertEqualsWithDelta(0.20, (float) TaxRate::where('country', 'GB')->value('rate'), 0.00005);
    }

    public function test_a_fresh_migration_publishes_the_reference_rates_without_db_seed(): void
    {
        // RefreshDatabase has replayed every migration; nothing has been seeded here.
        $this->assertSame(1, TaxClass::count(), 'The migration must create exactly one tax class.');
        $this->assertSame(4, TaxRate::count(), 'The migration must insert the four reference rates.');

        $class = TaxClass::sole();
        $this->assertSame('standard', $class->code);
        $this->assertTrue($class->is_default, 'The resolver reads the default class.');

        foreach (['BD' => 0.0500, 'IN' => 0.1800, 'GB' => 0.2000, 'US' => 0.0000] as $country => $rate) {
            $row = TaxRate::where('country', $country)->sole();

            $this->assertEqualsWithDelta($rate, (float) $row->rate, 0.00005, "{$country} rate is wrong.");
            $this->assertSame($class->id, $row->tax_class_id, "{$country} must hang off the default class.");
            $this->assertTrue($row->is_active, "{$country} must be active on a fresh deploy.");
            $this->assertFalse($row->is_inclusive);
            $this->assertNull($row->state);
            $this->assertNull($row->city);
            $this->assertNull($row->category_id, "{$country} must be country-wide.");
        }
    }

    public function test_the_reference_rate_migration_never_overwrites_or_duplicates(): void
    {
        // An operator edits one rate and deletes another.
        TaxRate::where('country', 'BD')->update(['rate' => 0.2500, 'is_active' => false, 'priority' => 7]);
        TaxRate::where('country', 'IN')->delete();

        $this->runReferenceRateMigration();

        $bd = TaxRate::where('country', 'BD')->sole();
        $this->assertEqualsWithDelta(0.25, (float) $bd->rate, 0.00005, 'An existing rate must never be rewritten.');
        $this->assertFalse($bd->is_active, 'An existing row keeps its own flags.');
        $this->assertSame(7, (int) $bd->priority);

        $in = TaxRate::where('country', 'IN')->sole();
        $this->assertEqualsWithDelta(0.18, (float) $in->rate, 0.00005, 'A missing reference rate comes back.');

        $this->assertSame(4, TaxRate::count(), 'Re-running must not duplicate a rate.');
        $this->assertSame(1, TaxClass::count());

        // Running it a third time still adds nothing.
        $this->runReferenceRateMigration();
        $this->assertSame(4, TaxRate::count());
    }

    public function test_backfill_splits_tax_across_lines_and_puts_the_remainder_on_the_last(): void
    {
        // 100.00 of merchandise taxed at 5% = 5.00. Each line's exact share is 1.6665,
        // which no cent value can express, so the split must be 1.66 / 1.66 / 1.68.
        [$order, $items] = $this->orderWithLines(5.00, [33.33, 33.33, 33.34]);

        $this->assertSame(0.0, (float) $items[0]->fresh()->tax_amount, 'Precondition: snapshots start empty.');

        $this->runBackfill();

        $lines = OrderItem::where('order_id', $order->id)->orderBy('id')->get();

        foreach ($lines as $line) {
            $this->assertSame((float) $line->subtotal, (float) $line->taxable_amount, 'Taxable base must be the line subtotal.');
            $this->assertEqualsWithDelta(0.05, (float) $line->tax_rate, 0.00005);
        }

        $this->assertEqualsWithDelta(1.66, (float) $lines[0]->tax_amount, 0.0001);
        $this->assertEqualsWithDelta(1.66, (float) $lines[1]->tax_amount, 0.0001);
        $this->assertEqualsWithDelta(1.68, (float) $lines[2]->tax_amount, 0.0001, 'The remainder belongs to the last line.');
        $this->assertGreaterThan((float) $lines[0]->tax_amount, (float) $lines[2]->tax_amount);

        $this->assertEqualsWithDelta(0.05, (float) $order->fresh()->tax_rate, 0.00005, 'orders.tax_rate holds the effective rate.');
        $this->assertSame(
            500,
            $this->centSum($lines),
            'SUM(order_items.tax_amount) must equal orders.tax_amount exactly.'
        );
        $this->assertSame(500, (int) round(((float) $order->fresh()->tax_amount) * 100));

        // Re-running must not shift a single cent.
        $this->runBackfill();

        $again = OrderItem::where('order_id', $order->id)->orderBy('id')->get();
        $this->assertSame(500, $this->centSum($again), 'A second backfill changed the allocation.');
        $this->assertEqualsWithDelta(1.68, (float) $again[2]->tax_amount, 0.0001);
    }

    public function test_backfill_stays_exact_across_many_awkward_lines(): void
    {
        // Seven lines, every share fractional (500 cents across 99.99). Rounding drift
        // would surface here as a one- or two-cent gap against the order.
        [$order] = $this->orderWithLines(5.00, [14.29, 14.29, 14.29, 14.29, 14.29, 14.29, 14.25]);

        $this->runBackfill();

        $lines = OrderItem::where('order_id', $order->id)->orderBy('id')->get();

        $this->assertCount(7, $lines);
        $this->assertSame(500, $this->centSum($lines));
        $this->assertSame(500, (int) round(((float) $order->fresh()->tax_amount) * 100));
        $this->assertSame(9999, (int) round($lines->sum(fn ($line) => (float) $line->taxable_amount) * 100));
    }

    /**
     * @param  array<int, float>  $subtotals
     * @return array{0: Order, 1: array<int, OrderItem>}
     */
    private function orderWithLines(float $taxAmount, array $subtotals): array
    {
        $subtotal = round(array_sum($subtotals), 2);

        $order = Order::factory()->create([
            'subtotal'        => $subtotal,
            'shipping_charge' => 10.00,
            'discount_amount' => 0,
            'tax_amount'      => $taxAmount,
            'total_amount'    => round($subtotal + 10.00 + $taxAmount, 2),
        ]);

        $items = [];

        foreach ($subtotals as $lineSubtotal) {
            $items[] = OrderItem::factory()->create([
                'order_id'   => $order->id,
                'product_id' => null,
                'unit_price' => $lineSubtotal,
                'quantity'   => 1,
                'subtotal'   => $lineSubtotal,
            ]);
        }

        return [$order, $items];
    }

    /** The insert-only reference-rate migration, exactly as a deploy would run it. */
    private function runReferenceRateMigration(): void
    {
        $migration = require base_path(
            'Modules/Finance/database/migrations/2026_12_04_000300_seed_reference_tax_rates.php'
        );

        $migration->up();
    }

    /** The exact entry point the migration runs on deploy. */
    private function runBackfill(): void
    {
        $migration = require base_path(
            'Modules/Finance/database/migrations/2026_12_04_000200_add_tax_snapshot_to_order_items_and_orders.php'
        );

        $migration->backfill();
    }

    /** @param  \Illuminate\Support\Collection<int, OrderItem>  $lines */
    private function centSum($lines): int
    {
        return (int) round($lines->sum(fn ($line) => (float) $line->tax_amount) * 100);
    }
}
