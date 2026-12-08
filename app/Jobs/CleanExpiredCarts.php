<?php

namespace App\Jobs;

use Modules\Cart\Models\Cart;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Modules\Promotions\Services\FlashSaleService;

class CleanExpiredCarts implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(FlashSaleService $flashSales): void
    {
        // Delete expired guest carts (no user_id, past expiry)
        $expiredCartIds = Cart::whereNull('user_id')
            ->where('expires_at', '<', now())
            ->pluck('id')
            ->all();

        // P6: an abandoned cart must not keep flash-sale units out of the pool.
        $released = $flashSales->releaseForCarts($expiredCartIds);

        $deleted = Cart::whereIn('id', $expiredCartIds)->delete();

        // Delete empty authenticated carts older than 30 days
        $emptyDeleted = Cart::whereNotNull('user_id')
                            ->where('updated_at', '<', now()->subDays(30))
                            ->whereDoesntHave('items')
                            ->delete();

        // Holds that outlived their TTL are returned even if the cart still exists.
        $expiredHolds = $flashSales->releaseExpiredReservations();

        Log::info('Cart cleanup complete', [
            'guest_carts_deleted' => $deleted,
            'empty_carts_deleted' => $emptyDeleted,
            'flash_reservations_released' => $released + $expiredHolds,
        ]);
    }

    public function queue(): string { return 'default'; }
}
