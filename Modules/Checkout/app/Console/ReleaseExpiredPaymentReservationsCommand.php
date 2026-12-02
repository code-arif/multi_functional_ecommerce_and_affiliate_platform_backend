<?php

namespace Modules\Checkout\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Enums\PaymentStatus;
use Modules\Orders\Models\Order;
use Modules\Orders\Services\OrderService;
use Modules\Payments\Models\PaymentGateway;

class ReleaseExpiredPaymentReservationsCommand extends Command
{
    protected $signature = 'checkout:release-unpaid-reservations
                            {--minutes=30 : Minutes before an unpaid online-gateway order reservation expires}
                            {--chunk=200 : Batch size per run}';

    protected $description = 'Cancel abandoned unpaid online-payment orders and release their reserved warehouse stock.';

    public function handle(OrderService $orderService): int
    {
        $minutes = max(5, (int) $this->option('minutes'));
        $chunkSize = max(10, (int) $this->option('chunk'));

        $onlineGatewayCodes = PaymentGateway::query()
            ->where('requires_online_action', true)
            ->pluck('code')
            ->all();

        if (empty($onlineGatewayCodes)) {
            $this->info('No online-action payment gateways configured; skipping.');

            return self::SUCCESS;
        }

        $cutoff = now()->subMinutes($minutes);
        $releasedCount = 0;

        Order::query()
            ->where('status', OrderStatus::Pending->value)
            ->where('payment_status', PaymentStatus::Pending->value)
            ->where('stock_reservation_status', 'reserved')
            ->whereIn('payment_method', $onlineGatewayCodes)
            ->where('created_at', '<', $cutoff)
            ->orderBy('id')
            ->chunkById($chunkSize, function ($orders) use ($orderService, &$releasedCount) {
                foreach ($orders as $order) {
                    try {
                        DB::transaction(function () use ($order, $orderService) {
                            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
                            if (
                                ! $locked
                                || $locked->status !== OrderStatus::Pending->value
                                || $locked->payment_status !== PaymentStatus::Pending->value
                                || $locked->stock_reservation_status !== 'reserved'
                            ) {
                                return;
                            }

                            $locked->update([
                                'cancellation_source' => 'payment_timeout',
                                'cancel_reason'       => 'Online payment was not completed within the reservation window.',
                            ]);

                            $orderService->updateStatus(
                                $locked,
                                OrderStatus::Cancelled->value,
                                'Auto-cancelled due to unpaid online payment reservation timeout.',
                                null,
                                'system',
                                true
                            );
                        }, 3);

                        $releasedCount++;
                    } catch (\Throwable $e) {
                        Log::warning('Failed releasing expired payment reservation', [
                            'order_id' => $order->id,
                            'error'    => $e->getMessage(),
                        ]);
                    }
                }
            });

        $this->info("Released {$releasedCount} expired unpaid checkout reservation(s).");

        return self::SUCCESS;
    }
}
