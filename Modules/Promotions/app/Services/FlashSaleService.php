<?php

namespace Modules\Promotions\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Cart\Models\Cart;
use Modules\Cart\Models\CartItem;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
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
 * lock. A reservation row then tracks the claim for per-user limits, cart
 * lifecycle (release on remove/abandon) and orders (consume at checkout,
 * release on cancel/refund).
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
    public function reserve(
        FlashSaleItem $item,
        int $quantity,
        ?int $userId = null,
        ?int $ttlMinutes = null,
        ?int $cartItemId = null,
    ): FlashSaleReservation {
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

        return DB::transaction(function () use ($item, $quantity, $userId, $ttlMinutes, $cartItemId) {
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

            $this->claim($item, $quantity);

            return FlashSaleReservation::create([
                'flash_sale_item_id' => $item->id,
                'user_id' => $userId,
                'cart_item_id' => $cartItemId,
                'quantity' => $quantity,
                'status' => FlashSaleReservation::STATUS_RESERVED,
                'expires_at' => $ttlMinutes ? now()->addMinutes($ttlMinutes) : null,
            ]);
        });
    }

    /**
     * The oversell barrier: one conditional statement per claim.
     *
     * @throws FlashSaleException
     */
    private function claim(FlashSaleItem $item, int $quantity): void
    {
        $claimed = DB::table('flash_sale_items')
            ->where('id', $item->id)
            ->whereRaw('sold_count + ? <= stock_pool', [$quantity])
            ->update(['sold_count' => DB::raw('sold_count + ' . (int) $quantity)]);

        if ($claimed === 0) {
            $item->refresh();
            throw FlashSaleException::poolExhausted($quantity, $item->remaining);
        }

        $item->refresh();
    }

    /**
     * Give claimed units back to the pool.
     *
     * Pass `$quantity` to give back only part of the claim (a partial refund or
     * return). The reservation stays `consumed` until every unit is back, and
     * `released_quantity` records how much has gone back so far, so a second
     * partial return can never return more than was claimed.
     */
    public function release(FlashSaleReservation $reservation, ?int $quantity = null): FlashSaleReservation
    {
        return DB::transaction(function () use ($reservation, $quantity) {
            $locked = FlashSaleReservation::whereKey($reservation->id)->lockForUpdate()->first();

            if (! $locked) {
                return $reservation;
            }

            if ($locked->status === FlashSaleReservation::STATUS_RELEASED) {
                return $locked;
            }

            $outstanding = $locked->outstandingQuantity();
            $giveBack = $quantity === null ? $outstanding : min(max($quantity, 0), $outstanding);

            if ($giveBack <= 0) {
                return $locked;
            }

            $this->giveBack($locked->flash_sale_item_id, $giveBack);

            $released = (int) $locked->released_quantity + $giveBack;

            $locked->update([
                'released_quantity' => $released,
                'status' => $released >= (int) $locked->quantity
                    ? FlashSaleReservation::STATUS_RELEASED
                    : $locked->status,
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Mark a reservation as sold once its order exists.
     *
     * `$orderItemId` ties the claim to the order line it paid for, which is what
     * lets a partial return give back only that line's units.
     */
    public function consume(FlashSaleReservation $reservation, int $orderId, ?int $orderItemId = null): FlashSaleReservation
    {
        $reservation->update([
            'status' => FlashSaleReservation::STATUS_CONSUMED,
            'order_id' => $orderId,
            'order_item_id' => $orderItemId ?? $reservation->order_item_id,
            'expires_at' => null,
        ]);

        return $reservation->refresh();
    }

    /**
     * Active pool for a product, if any.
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

    // ─── Cart lifecycle ──────────────────────────────────────────

    public function reservationForCartItem(CartItem $item): ?FlashSaleReservation
    {
        return FlashSaleReservation::query()
            ->where('cart_item_id', $item->id)
            ->holding()
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Make the reservation held for a cart line match its quantity.
     *
     * Called on add/update and again at checkout, so the pool is authoritative
     * even when a cart row was written by something other than the cart API.
     *
     * @throws FlashSaleException
     */
    public function syncCartLine(CartItem $item, int $quantity, ?int $userId = null): ?FlashSaleReservation
    {
        $item->loadMissing(['product', 'variant']);

        if (! $item->product) {
            return null;
        }

        $pool = $this->poolForProduct($item->product, $item->variant_id);
        $held = $this->reservationForCartItem($item);

        // No live pool (sale ended or never applied): holding units is wrong.
        if (! $pool) {
            if ($held) {
                $this->release($held);
            }

            return null;
        }

        if ($quantity <= 0) {
            if ($held) {
                $this->release($held);
            }

            return null;
        }

        return DB::transaction(function () use ($pool, $held, $quantity, $userId, $item) {
            if (! $held) {
                return $this->reserve($pool, $quantity, $userId, $this->ttlMinutes(), $item->id);
            }

            $heldQty = (int) $held->quantity;

            if ($quantity > $heldQty) {
                $extra = $quantity - $heldQty;

                if ($userId && $held->flash_sale_item_id && $pool->per_user_limit) {
                    $total = (int) FlashSaleReservation::query()
                        ->where('flash_sale_item_id', $pool->id)
                        ->where('user_id', $userId)
                        ->holding()
                        ->sum('quantity');

                    if ($total + $extra > $pool->per_user_limit) {
                        throw FlashSaleException::userLimitReached($pool->per_user_limit);
                    }
                }

                $this->claim($pool->fresh(), $extra);
            } elseif ($quantity < $heldQty) {
                $this->giveBack($held->flash_sale_item_id, $heldQty - $quantity);
            }

            $held->update([
                'quantity' => $quantity,
                'expires_at' => $this->expiry(),
            ]);

            return $held->refresh();
        });
    }

    /**
     * Release whatever a cart line is holding (remove / quantity zero).
     */
    public function releaseForCartItem(CartItem $item): void
    {
        if ($held = $this->reservationForCartItem($item)) {
            $this->release($held);
        }
    }

    /**
     * Release every reservation held by a cart (cleared / merged away).
     */
    public function releaseForCart(Cart $cart): int
    {
        $reservations = FlashSaleReservation::query()
            ->whereIn('cart_item_id', $cart->items()->select('id'))
            ->holding()
            ->get();

        $reservations->each(fn (FlashSaleReservation $reservation) => $this->release($reservation));

        return $reservations->count();
    }

    /**
     * Release reservations for carts that are about to be deleted.
     *
     * @param  array<int, int>  $cartIds
     */
    public function releaseForCarts(array $cartIds): int
    {
        if (empty($cartIds)) {
            return 0;
        }

        $reservations = FlashSaleReservation::query()
            ->whereIn('cart_item_id', CartItem::query()->whereIn('cart_id', $cartIds)->select('id'))
            ->holding()
            ->get();

        $reservations->each(fn (FlashSaleReservation $reservation) => $this->release($reservation));

        return $reservations->count();
    }

    /**
     * Abandoned-cart sweep: reservations whose hold expired are given back.
     */
    public function releaseExpiredReservations(): int
    {
        $reservations = FlashSaleReservation::query()
            ->where('status', FlashSaleReservation::STATUS_RESERVED)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->get();

        $reservations->each(fn (FlashSaleReservation $reservation) => $this->release($reservation));

        return $reservations->count();
    }

    // ─── Checkout & orders ───────────────────────────────────────

    /**
     * Checkout gate: no cart line may leave with more units than its pool
     * claim covers. Tops up when the pool still has stock, refuses otherwise.
     *
     * @throws FlashSaleException
     */
    public function assertCheckoutPools(Cart $cart, ?int $userId = null): void
    {
        foreach ($cart->items as $item) {
            $this->syncCartLine($item, (int) $item->quantity, $userId);
        }
    }

    /**
     * Turn cart holds into order holds once the order exists.
     *
     * @param  array<int, Order>  $orders
     */
    public function consumeForCart(Cart $cart, array $orders): int
    {
        $cartItemIds = $cart->items()->pluck('id');

        $reservations = FlashSaleReservation::query()
            ->whereIn('cart_item_id', $cartItemIds)
            ->holding()
            ->get();

        $consumed = 0;

        foreach ($reservations as $reservation) {
            $cartItem = CartItem::find($reservation->cart_item_id);

            [$order, $line] = $this->matchOrderLine($orders, $cartItem);

            $this->consume($reservation, $order?->id ?? $orders[0]->id ?? 0, $line?->id);
            $consumed++;
        }

        return $consumed;
    }

    /**
     * Cancellation/full refund: give back whatever the order still holds.
     *
     * Units already returned by a partial RMA are not given back twice, because
     * `release()` only ever returns the outstanding quantity.
     */
    public function releaseForOrder(Order $order): int
    {
        $reservations = FlashSaleReservation::query()
            ->where('order_id', $order->id)
            ->where('status', FlashSaleReservation::STATUS_CONSUMED)
            ->outstanding()
            ->get();

        $released = 0;

        foreach ($reservations as $reservation) {
            if ($this->release($reservation)->released_quantity > (int) $reservation->released_quantity) {
                $released++;
            }
        }

        return $released;
    }

    /**
     * Return `$quantity` units taken by one order line (partial return/refund).
     *
     * Returns how many units actually went back, which is capped by what that
     * line still holds, so a repeated or inflated RMA cannot inflate the pool.
     */
    public function releaseForOrderItem(Order $order, int $orderItemId, int $quantity): int
    {
        if ($quantity <= 0) {
            return 0;
        }

        $reservations = FlashSaleReservation::query()
            ->where('order_id', $order->id)
            ->where('order_item_id', $orderItemId)
            ->outstanding()
            ->orderByDesc('id')
            ->get();

        // Reservations consumed before order lines were recorded fall back to
        // matching on the order line's product/variant.
        if ($reservations->isEmpty()) {
            $reservations = $this->unlinkedReservationsFor($order, $orderItemId);
        }

        $remaining = $quantity;
        $released = 0;

        foreach ($reservations as $reservation) {
            if ($remaining <= 0) {
                break;
            }

            $take = min($remaining, $reservation->outstandingQuantity());
            if ($take <= 0) {
                continue;
            }

            $this->release($reservation, $take);

            $remaining -= $take;
            $released += $take;
        }

        return $released;
    }

    /**
     * @param  array<int, int>  $quantitiesByOrderItemId  order_item_id => units returned
     */
    public function releaseForOrderLines(Order $order, array $quantitiesByOrderItemId): int
    {
        $released = 0;

        foreach ($quantitiesByOrderItemId as $orderItemId => $quantity) {
            $released += $this->releaseForOrderItem($order, (int) $orderItemId, (int) $quantity);
        }

        return $released;
    }

    /**
     * Find the order and order line a consumed cart line became.
     *
     * @param  array<int, Order>  $orders
     * @return array{0: ?Order, 1: ?OrderItem}
     */
    private function matchOrderLine(array $orders, ?CartItem $cartItem): array
    {
        if (! $cartItem) {
            return [null, null];
        }

        foreach ($orders as $order) {
            $line = $order->items->first(fn (OrderItem $candidate) =>
                (int) $candidate->product_id === (int) $cartItem->product_id
                && (int) $candidate->variant_id === (int) $cartItem->variant_id);

            if ($line) {
                return [$order, $line];
            }
        }

        return [null, null];
    }

    /**
     * @return Collection<int, FlashSaleReservation>
     */
    private function unlinkedReservationsFor(Order $order, int $orderItemId): Collection
    {
        $orderItem = OrderItem::find($orderItemId);

        if (! $orderItem) {
            return collect();
        }

        return FlashSaleReservation::query()
            ->where('order_id', $order->id)
            ->whereNull('order_item_id')
            ->whereHas('item', fn ($query) => $query
                ->where('product_id', $orderItem->product_id)
                ->when(
                    $orderItem->variant_id,
                    fn ($q) => $q->where('variant_id', $orderItem->variant_id),
                    fn ($q) => $q->whereNull('variant_id'),
                ))
            ->outstanding()
            ->orderByDesc('id')
            ->get();
    }

    // ─── Internals ───────────────────────────────────────────────

    private function giveBack(int $flashSaleItemId, int $quantity): void
    {
        if ($quantity <= 0) {
            return;
        }

        DB::table('flash_sale_items')
            ->where('id', $flashSaleItemId)
            ->update(['sold_count' => DB::raw('CASE WHEN sold_count >= ' . (int) $quantity
                . ' THEN sold_count - ' . (int) $quantity . ' ELSE 0 END')]);
    }

    private function ttlMinutes(): int
    {
        return max(1, (int) config('ecommerce.cart.flash_reservation_minutes', 60));
    }

    private function expiry(): \Illuminate\Support\Carbon
    {
        return now()->addMinutes($this->ttlMinutes());
    }
}
