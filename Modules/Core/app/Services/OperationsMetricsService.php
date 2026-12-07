<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\Cache;
use Modules\Core\Models\OperationsSnapshot;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Refund;
use Modules\Product\Models\Product;
use Modules\Vendor\Models\Vendor;

/**
 * The operations dashboard's numbers.
 *
 * They are aggregate reads over big tables, so nobody may hit them per request:
 * `current()` serves a 60-second cache, and `metrics:snapshot` freezes the same
 * payload once a day into `operations_snapshots` for trend queries.
 */
class OperationsMetricsService
{
    private const CACHE_KEY = 'admin:operations:summary';

    private const CACHE_SECONDS = 60;

    /**
     * @return array<string, mixed>
     */
    public function current(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget(self::CACHE_KEY);
        }

        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => $this->build());
    }

    /**
     * @return array<string, mixed>
     */
    public function build(): array
    {
        $since = now()->subDays(30);

        $paid = Order::query()->whereNotNull('paid_at');

        // Query builder, not Eloquent: `Order` casts `status` to an enum, which
        // cannot be an array key.
        $ordersByStatus = \Illuminate\Support\Facades\DB::table('orders')
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($count) => (int) $count)
            ->all();

        // Every status the enum knows, so a quiet state shows 0 instead of vanishing.
        foreach (OrderStatus::cases() as $case) {
            $ordersByStatus[$case->value] ??= 0;
        }

        $paidOrders = (clone $paid)->count();
        $refunds = Refund::query()->whereIn('status', ['completed', 'processed', 'succeeded'])->count();

        return [
            'generated_at' => now()->toIso8601String(),
            'window_days'  => 30,

            'gmv'              => round((float) (clone $paid)->where('paid_at', '>=', $since)->sum('total_amount'), 2),
            'gmv_all_time'     => round((float) (clone $paid)->sum('total_amount'), 2),
            'total_orders'     => Order::query()->count(),
            'orders_30d'       => Order::query()->where('created_at', '>=', $since)->count(),
            'orders_by_status' => $ordersByStatus,

            'sla_breaches' => Order::query()
                ->whereNotNull('sla_breached_at')
                ->whereNotIn('status', [
                    OrderStatus::Delivered->value,
                    OrderStatus::Cancelled->value,
                    OrderStatus::Refunded->value,
                    OrderStatus::Returned->value,
                ])
                ->count(),

            'refund_rate' => $paidOrders > 0 ? round($refunds / $paidOrders * 100, 2) : 0.0,
            'refunds'     => $refunds,
            'paid_orders' => $paidOrders,

            'vendor_health' => [
                'active'    => Vendor::query()->where('status', 'active')->count(),
                'pending'   => Vendor::query()->where('status', 'pending')->count(),
                'suspended' => Vendor::query()->whereIn('status', ['suspended', 'rejected'])->count(),
            ],

            'low_stock' => Product::query()
                ->where('stock_quantity', '>', 0)
                ->whereColumn('stock_quantity', '<=', 'low_stock_threshold')
                ->count(),
            'out_of_stock' => Product::query()->where('stock_quantity', '<=', 0)->count(),

            'failed_payments' => Payment::query()
                ->where('payment_status', 'failed')
                ->where('created_at', '>=', $since)
                ->count(),
        ];
    }

    public function snapshot(): OperationsSnapshot
    {
        // `whereDate`, because the date cast stores midnight timestamps and an
        // equality match on "Y-m-d" would insert a second row for the same day.
        $snapshot = OperationsSnapshot::query()->whereDate('captured_on', today())->first()
            ?? new OperationsSnapshot();

        $snapshot->captured_on = today();
        $snapshot->metrics = $this->build();
        $snapshot->save();

        return $snapshot;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recentSnapshots(int $limit = 7): array
    {
        return OperationsSnapshot::query()
            ->orderByDesc('captured_on')
            ->limit($limit)
            ->get()
            ->map(fn (OperationsSnapshot $snapshot) => [
                'captured_on' => $snapshot->captured_on->toDateString(),
                'metrics'     => $snapshot->metrics,
            ])
            ->all();
    }
}
