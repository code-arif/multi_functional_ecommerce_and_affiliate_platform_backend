<?php

namespace Modules\Orders\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Modules\Notifications\Notifications\OrderSlaBreachNotification;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use Throwable;

class OrderSlaService
{
    public function __construct(private OrderService $orderService) {}

    /**
     * Evaluate SLA breaches across open orders and optionally auto-cancel expired pending orders.
     *
     * @return array{flagged_count: int, auto_cancelled_count: int, notified_count: int}
     */
    public function evaluate(bool $autoCancelExpiredPending = false, int $autoCancelGraceHours = 48): array
    {
        $now = now();
        $flagged = 0;
        $autoCancelled = 0;
        $notified = 0;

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
            $notified += $this->notifyBreach($order, OrderSlaBreachNotification::BREACH_CONFIRM);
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
            $notified += $this->notifyBreach($order, OrderSlaBreachNotification::BREACH_SHIP);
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
            'notified_count'       => $notified,
        ];
    }

    /**
     * Tell the seller, and the escalation inbox, that an order missed its
     * deadline. Never let a mail failure abort the sweep that flagged it.
     */
    private function notifyBreach(Order $order, string $breach): int
    {
        if (! config('ecommerce.features.sla_notifications', true)) {
            return 0;
        }

        $sent = 0;
        $order->loadMissing('vendor.user');

        if ($owner = $order->vendor?->user) {
            try {
                $owner->notify(new OrderSlaBreachNotification($order, $breach));
                $sent++;
            } catch (Throwable $e) {
                Log::warning('Failed to notify vendor of SLA breach', [
                    'order_id' => $order->id,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        $escalation = config('ecommerce.features.sla_escalation_email') ?: config('ecommerce.store_email');

        if ($escalation) {
            try {
                Notification::route('mail', $escalation)
                    ->notify(new OrderSlaBreachNotification($order, $breach, true));
                $sent++;
            } catch (Throwable $e) {
                Log::warning('Failed to notify escalation inbox of SLA breach', [
                    'order_id' => $order->id,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        return $sent;
    }
}
