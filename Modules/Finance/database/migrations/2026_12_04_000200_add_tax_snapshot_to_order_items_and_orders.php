<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Freeze what was charged on every line, and backfill the orders that already exist.
 *
 * The backfill derives everything from values already stored on the order — it never
 * re-runs a rate lookup — so no historical total can move. Allocation is done in
 * integer cents with the remainder landing on the last line, which makes
 * SUM(order_items.tax_amount) equal orders.tax_amount exactly, with no rounding drift.
 *
 * tax_class_id stays null for backfilled rows: no per-product class existed when those
 * orders were placed, and inventing one would claim a fact that was never recorded.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('order_items')) {
            Schema::table('order_items', function (Blueprint $table) {
                if (! Schema::hasColumn('order_items', 'tax_class_id')) {
                    $table->unsignedBigInteger('tax_class_id')->nullable();
                }
                if (! Schema::hasColumn('order_items', 'tax_rate')) {
                    $table->decimal('tax_rate', 8, 4)->default(0);
                }
                if (! Schema::hasColumn('order_items', 'taxable_amount')) {
                    $table->decimal('taxable_amount', 12, 2)->default(0);
                }
                if (! Schema::hasColumn('order_items', 'tax_amount')) {
                    $table->decimal('tax_amount', 12, 2)->default(0);
                }
            });

            Schema::table('order_items', function (Blueprint $table) {
                $table->index('tax_class_id');
            });

            // SQLite cannot add a foreign key to an existing table. The column and its
            // index are portable; the constraint is added only where the engine allows it.
            if (DB::getDriverName() !== 'sqlite') {
                try {
                    Schema::table('order_items', function (Blueprint $table) {
                        $table->foreign('tax_class_id')->references('id')->on('tax_classes')->nullOnDelete();
                    });
                } catch (\Throwable) {
                    // already constrained
                }
            }
        }

        if (Schema::hasTable('orders') && ! Schema::hasColumn('orders', 'tax_rate')) {
            Schema::table('orders', function (Blueprint $table) {
                // Nullable on purpose: null means "not snapshotted", which is different
                // from a genuine 0% rate (US, and any zero-rated class).
                $table->decimal('tax_rate', 8, 4)->nullable();
            });
        }

        $this->backfill();
    }

    public function down(): void
    {
        if (Schema::hasTable('order_items')) {
            Schema::table('order_items', function (Blueprint $table) {
                if (DB::getDriverName() !== 'sqlite') {
                    try {
                        $table->dropForeign(['tax_class_id']);
                    } catch (\Throwable) {
                        // constraint absent
                    }
                }
                $table->dropIndex(['tax_class_id']);
                $table->dropColumn(['tax_class_id', 'tax_rate', 'taxable_amount', 'tax_amount']);
            });
        }

        if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'tax_rate')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('tax_rate');
            });
        }
    }

    /**
     * Public so the regression test can drive exactly the code a deploy runs; the
     * migration itself is the only production caller. Re-running it is safe: it
     * recomputes from the stored order figures and rewrites the same values.
     */
    public function backfill(): void
    {
        if (! Schema::hasTable('orders') || ! Schema::hasTable('order_items')) {
            return;
        }

        DB::table('orders')->orderBy('id')->chunkById(200, function ($orders) {
            foreach ($orders as $order) {
                $items = DB::table('order_items')
                    ->where('order_id', $order->id)
                    ->orderBy('id')
                    ->get(['id', 'subtotal']);

                if ($items->isEmpty()) {
                    continue;
                }

                $orderTaxCents = (int) round(((float) $order->tax_amount) * 100);
                $itemCents = [];
                $itemsTotalCents = 0;

                foreach ($items as $item) {
                    $cents = (int) round(((float) $item->subtotal) * 100);
                    $itemCents[$item->id] = $cents;
                    $itemsTotalCents += $cents;
                }

                $rate = $this->rate((float) $order->tax_amount, (float) $order->subtotal);
                $lastId = $items->last()->id;
                $allocated = 0;

                foreach ($items as $item) {
                    $cents = $item->id === $lastId
                        ? $orderTaxCents - $allocated
                        : ($itemsTotalCents > 0
                            ? intdiv($orderTaxCents * $itemCents[$item->id], $itemsTotalCents)
                            : 0);

                    $allocated += $cents;

                    DB::table('order_items')->where('id', $item->id)->update([
                        'taxable_amount' => $this->money($itemCents[$item->id]),
                        'tax_amount'     => $this->money($cents),
                        'tax_rate'       => $rate,
                        'tax_class_id'   => null,
                    ]);
                }

                DB::table('orders')->where('id', $order->id)->update(['tax_rate' => $rate]);
            }
        });
    }

    /** The effective rate actually charged: derived from the stored figures, never looked up. */
    private function rate(float $taxAmount, float $subtotal): float
    {
        return $subtotal > 0 ? round($taxAmount / $subtotal, 4) : 0.0;
    }

    /** Cents to a decimal string, so no float ever reaches a decimal column. */
    private function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
};
