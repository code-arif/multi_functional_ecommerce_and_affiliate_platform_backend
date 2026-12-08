<?php

namespace Modules\Promotions\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Product\Models\Product;
use Modules\Promotions\Exceptions\FlashSaleException;
use Modules\Promotions\Models\FlashSaleItem;
use Modules\Promotions\Models\FlashSaleReservation;
use Modules\Promotions\Models\Promotion;

/**
 * P6 — flash-sale stock pools.
 *
 * `reserve()` is the oversell barrier: the quantity is claimed by a single
 * conditional UPDATE (`sold_count + qty <= stock_pool`) so two concurrent
 * requests can never both take the last unit, whichever process wins the row
 * lock. A reservation row then tracks the claim for per-user limits and for
 * `release()`/`consume()`.
 */
class FlashSaleService
{
    public function __construct(private PromotionService $promotions)
    {
    }

    /**
     * Active flash sales with their pools and stock.
     */
    public function activeSales(): Collection
    {
        return Promotion::query()
            ->flashSales()
            ->with(['flashItems' => fn ($q) => $q->active()->with('product')])
            ->sortByDisplay()
            ->get()
            ->filter(fn (Promotion $promotion) => $promotion->flashItems->isNotEmpty())
            ->values();
    }

    public function itemsFor(Promotion $promotion): Collection
    {
        return $promotion->flashItems()->with('product')->orderBy('id')->get();
    }

    /**
     * Create or update pools for a promotion. Keyed on (promotion, product, variant).
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    public function configure(Promotion $promotion, array $items): Collection
    {
        return DB::transaction(function () use ($promotion, $items) {
            $items = collect($items);

            // Refuse to shrink a pool below what has already been sold.
            foreach ($items as $row) {
                $existing = $this->findItem($promotion, (int) $row['product_id'], $row['variant_id'] ?? null);
                $pool = (int) ($row['stock_pool'] ?? 0);

                if ($existing && $pool < $existing->sold_count) {
                    throw new \InvalidArgumentException(
                        "Pool for product {$existing->product_id} cannot be set below the {$existing->sold_count} units already sold."
                    );
                }
            }

            foreach ($items as $row) {
                $variantId = $row['variant_id'] ?? null;

                FlashSaleItem::query()->updateOrCreate(
                    [
                        'promotion_id' => $promotion->id,
                        'product_id' => (int) $row['product_id'],
                        'variant_id' => $variantId,
                    ],
                    [
                        'sale_price' => $row['sale_price'] ?? null,
                        'stock_pool' => (int) ($row['stock_pool'] ?? 0),
                        'per_user_limit' => (int) ($row['per_user_limit'] ?? 1),
                        'is_active' => (bool) ($row['is_active'] ?? true),
                    ],
                );
            }

            return $this->itemsFor($promotion);
        });
    }

    public function findItem(Promotion $promotion, int $productId, ?int $variantId = null): ?FlashSaleItem
    {
        return FlashSaleItem::query()
            ->where('promotion_id', $promotion->id)
            ->where('product_id', $productId)
            ->where('variant_id', $variantId)
            ->first();
    }

    /**
     * Units a customer can still buy from a pool, honouring their per-user limit.
     */
    public function availableFor(FlashSaleItem $item, ?int $userId = null): int
    {
        $remaining = $item->remaining;

        if (! $userId || ! $item->per_user_limit) {
            return $remaining;
        }

        $held = (int) FlashSaleReservation::query()
            ->where('flash_sale_item_id', $item->id)
            ->where('user_id', $userId)
            ->holding()
            ->sum('quantity');

        return max(0, min($remaining, $item->per_user_limit - $held));
    }

    /**
     * Claim `$quantity` units from the pool.
     *
     * @throws FlashSaleException when the pool or the per-user limit is exhausted
     */
    public function reserve(FlashSaleItem $item, int $quantity, ?int $userId = null, ?int $ttlMinutes = null): FlashSaleReservation
    {
        if ($quantity < 1) {
            throw new \InvalidArgumentException('A flash-sale reservation needs at least one unit.');
        }

        if (! $item->is_active) {
            throw FlashSaleException::poolExhausted($quantity, 0);
        }

        $promotion = $item->promotion;
        if ($promotion && ! $promotion->is_currently_active) {
            throw FlashSaleException::poolExhausted($quantity, 0);
        }

        return DB::transaction(function () use ($item, $quantity, $userId, $ttlMinutes) {
            if ($userId && $item->per_user_limit) {
                $held = (int) FlashSaleReservation::query()
                    ->where('flash_sale_item_id', $item->id)
                    ->where('user_id', $userId)
                    ->holding()
                    ->sum('quantity');

                if ($held + $quantity > $item->per_user_limit) {
                    throw FlashSaleException::userLimitReached($item->per_user_limit);
                }
            }

            // The oversell barrier: one statement, conditional on the pool.
            $claimed = DB::table('flash_sale_items')
                ->where('id', $item->id)
                ->whereRaw('sold_count + ? <= stock_pool', [$quantity])
                ->update(['sold_count' => DB::raw('sold_count + ' . (int) $quantity)]);

            if ($claimed === 0) {
                $item->refresh();
                throw FlashSaleException::poolExhausted($quantity, $item->remaining);
            }

            $reservation = FlashSaleReservation::create([
                'flash_sale_item_id' => $item->id,
                'user_id' => $userId,
                'quantity' => $quantity,
                'status' => FlashSaleReservation::STATUS_RESERVED,
                'expires_at' => $ttlMinutes ? now()->addMinutes($ttlMinutes) : null,
            ]);

            $item->refresh();

            return $reservation;
        });
    }

    /**
     * Give claimed units back to the pool.
     */
    public function release(FlashSaleReservation $reservation): FlashSaleReservation
    {
        return DB::transaction(function () use ($reservation) {
            if ($reservation->status === FlashSaleReservation::STATUS_RELEASED) {
                return $reservation;
            }

            $quantity = (int) $reservation->quantity;

            DB::table('flash_sale_items')
                ->where('id', $reservation->flash_sale_item_id)
                ->update(['sold_count' => DB::raw('CASE WHEN sold_count >= ' . $quantity
                    . ' THEN sold_count - ' . $quantity . ' ELSE 0 END')]);

            $reservation->update(['status' => FlashSaleReservation::STATUS_RELEASED]);

            return $reservation->refresh();
        });
    }

    /**
     * Mark a reservation as sold once its order exists.
     */
    public function consume(FlashSaleReservation $reservation, int $orderId): FlashSaleReservation
    {
        $reservation->update([
            'status' => FlashSaleReservation::STATUS_CONSUMED,
            'order_id' => $orderId,
            'expires_at' => null,
        ]);

        return $reservation->refresh();
    }

    /**
     * Active pool for a product, if any (the checkout hook reads this).
     */
    public function poolForProduct(Product $product, ?int $variantId = null): ?FlashSaleItem
    {
        return FlashSaleItem::query()
            ->active()
            ->where('product_id', $product->id)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId), fn ($q) => $q->whereNull('variant_id'))
            ->whereHas('promotion', fn ($q) => $q->active())
            ->orderByDesc('id')
            ->first();
    }
}
