<?php

namespace Modules\Reviews\Observers;

use Illuminate\Support\Facades\Log;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use Modules\Reviews\Models\Review;

/**
 * A review written before its order was delivered would otherwise stay "unverified"
 * for good: the badge used to be computed once, at creation.
 *
 * Watching the model (rather than the status event) means every delivery path is
 * covered — admin status change, shipment sync, courier webhook — including paths
 * that deliberately suppress customer notifications.
 */
class OrderReviewVerificationObserver
{
    public function updated(Order $order): void
    {
        if (! $order->wasChanged('status') || $order->status !== OrderStatus::Delivered->value) {
            return;
        }

        try {
            Review::where('order_id', $order->id)
                ->where('is_verified_purchase', false)
                ->update(['is_verified_purchase' => true]);
        } catch (\Throwable $e) {
            // A badge refresh must never break the delivery transition itself.
            Log::warning('Failed to mark reviews verified on delivery', [
                'order_id' => $order->id,
                'error'    => $e->getMessage(),
            ]);
        }
    }
}
