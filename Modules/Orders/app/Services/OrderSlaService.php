<?php

namespace Modules\Orders\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;

class OrderSlaService
{
    public function __construct(private OrderService $orderService) {}

    /**
     * Evaluate SLA breaches across open orders and optionally auto-cancel expired pending orders.
     *
     * @return array{flagged_count: int, auto_cancelled_count: int}
     */
    public function evaluate(bool $autoCancelExpiredPending = false, int $autoCancelGraceHours = 48): array
    {
        $now = now();
        $flagged = 0;
        $autoCancelled = 0;

        // 1. Flag unconfirmed pending orders past confirm_deadline_at
        $pendingBreaches = Order::query()
            ->where('status', OrderStatus::Pending->value)
            ->whereNull('sla_breached_at')
            ->whereNotNull('confirm_deadline_at')
            ->where('confirm_deadline_at', '<', $now)
            ->get();

        foreach ($pendingBreaches as $order) {
            $order->update(['sla_breached_at' => $now]);
            $flagged++;
        }

        // 2. Flag confirmed / packing orders past ship_deadline_at
        $shipBreaches = Order::query()
            ->whereIn('status', [OrderStatus::Confirmed->value, OrderStatus::Processing->value])
            ->whereNull('sla_breached_at')
            ->whereNotNull('ship_deadline_at')
            ->where('ship_deadline_at', '<', $now)
            ->get();

        foreach ($shipBreaches as $order) {
            $order->update(['sla_breached_at' => $now]);
            $flagged++;
        }

        // 3. Optionally auto-cancel stale pending orders beyond confirm deadline + grace window
        if ($autoCancelExpiredPending) {
            $cutoff = $now->copy()->subHours($autoCancelGraceHours);
            $stalePending = Order::query()
                ->where('status', OrderStatus::Pending->value)
                ->whereNotNull('confirm_deadline_at')
                ->where('confirm_deadline_at', '<', $cutoff)
                ->get();

            foreach ($stalePending as $order) {
                try {
                    DB::transaction(function () use ($order) {
                        $locked = Order::whereKey($order->id)->lockForUpdate()->first();
                        if (! $locked || $locked->status !== OrderStatus::Pending->value) {
                            return;
                        }
                        $locked->update(['cancellation_source' => 'sla_auto']);
                        $this->orderService->cancelOrder(
                            $locked,
                            'Auto-cancelled due to expired seller confirmation SLA.',
                            null,
                            'system'
                        );
                    }, 3);
                    $autoCancelled++;
                } catch (\Throwable $e) {
                    Log::warning('Failed to auto-cancel SLA-expired order', [
                        'order_id' => $order->id,
                        'error'    => $e->getMessage(),
                    ]);
                }
            }
        }

        return [
            'flagged_count'        => $flagged,
            'auto_cancelled_count' => $autoCancelled,
        ];
    }
}
