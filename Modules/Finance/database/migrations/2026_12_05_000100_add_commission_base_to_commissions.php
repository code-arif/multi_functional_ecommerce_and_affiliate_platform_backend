<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * T6 — commission is charged on net merchandise (D3), not on the tax-inclusive
 * order total. This adds the explainability snapshot the settlement path needs:
 * the base the rate was applied to, where the rate came from, and the vendor's
 * resulting net earning.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('commissions')) {
            return;
        }

        Schema::table('commissions', function (Blueprint $table) {
            if (! Schema::hasColumn('commissions', 'commission_base')) {
                $table->decimal('commission_base', 15, 2)->nullable()->after('order_total');
            }
            if (! Schema::hasColumn('commissions', 'commission_source')) {
                $table->string('commission_source', 20)->nullable()->after('commission_type');
            }
            if (! Schema::hasColumn('commissions', 'net_earning')) {
                $table->decimal('net_earning', 15, 2)->nullable()->after('commission_amount');
            }
        });

        $this->backfill();
    }

    public function down(): void
    {
        if (! Schema::hasTable('commissions')) {
            return;
        }

        Schema::table('commissions', function (Blueprint $table) {
            foreach (['net_earning', 'commission_source', 'commission_base'] as $column) {
                if (Schema::hasColumn('commissions', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    /**
     * Historical rows never recorded a base, so the only honest backfill is the
     * gross order total they were actually charged on. New rows are written with
     * the net merchandise base by FinanceService::calculateCommission().
     */
    private function backfill(): void
    {
        if (! Schema::hasColumn('commissions', 'commission_base')) {
            return;
        }

        DB::table('commissions')->orderBy('id')->chunkById(200, function ($commissions) {
            foreach ($commissions as $commission) {
                $orderTotal = round((float) $commission->order_total, 2);
                $amount = round((float) $commission->commission_amount, 2);

                $updates = [
                    'commission_base'   => $orderTotal,
                    'commission_source' => 'vendor',
                    'net_earning'       => round(max(0, $orderTotal - $amount), 2),
                ];

                DB::table('commissions')->where('id', $commission->id)->update($updates);
            }
        });
    }
};
