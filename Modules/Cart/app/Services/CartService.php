<?php

namespace Modules\Cart\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Cart\Events\CartUpdated;
use Modules\Cart\Models\Cart;
use Modules\Cart\Models\CartItem;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;
use Modules\Promotions\Exceptions\FlashSaleException;
use Modules\Promotions\Models\Coupon;
use Modules\Promotions\Services\FlashSaleService;

class CartService
{
    public function __construct(private FlashSaleService $flashSales)
    {
    }

    public function loadCartRelations(Cart $cart): Cart
    {
        return $cart->load([
            'coupon:id,code,type,value,minimum_order_amount,maximum_discount,is_active,starts_at,expires_at,usage_limit,used_count',
            'items' => fn ($q) => $q->orderBy('created_at'),
            'items.product:id,uuid,vendor_id,name,slug,sku,price,sale_price,weight,manage_stock,stock_quantity,stock_status,status,thumbnail',
            'items.product.vendor:id,uuid,shop_name,slug,logo',
            'items.product.vendors:id,uuid,shop_name,slug,logo',
            'items.variant:id,uuid,product_id,sku,name,attributes,price,sale_price,stock_quantity,image,is_active',
        ]);
    }

    public function getCart(?User $user, ?string $sessionId): Cart
    {
        $cleanSessionId = $this->sanitizeSessionId($sessionId);

        if ($user) {
            $cart = Cart::firstOrCreate(
                ['user_id' => $user->id],
                [
                    'session_id'       => $cleanSessionId ?: Str::random(40),
                    'last_activity_at' => now(),
                ]
            );
        } elseif ($cleanSessionId) {
            $cart = Cart::firstOrCreate(
                ['session_id' => $cleanSessionId, 'user_id' => null],
                ['last_activity_at' => now()]
            );
        } else {
            $cart = Cart::create([
                'session_id'       => Str::random(40),
                'last_activity_at' => now(),
            ]);
        }

        return $this->loadCartRelations($cart);
    }

    /**
     * Add an item to the cart with server-side pricing and stock validation (supports simple + variable products).
     */
    public function addItem(Cart $cart, array $data): CartItem
    {
        $product = Product::findByUuidOrFail($data['product_uuid']);
        if ($product->status !== 'active') {
            abort(400, 'This product is not available for purchase.');
        }

        $variant = !empty($data['variant_uuid']) ? ProductVariant::findByUuidOrFail($data['variant_uuid']) : null;
        if ($variant && ($variant->product_id !== $product->id || !$variant->is_active)) {
            abort(400, 'Invalid product variant selected.');
        }

        $requestedQty = max(1, (int) ($data['quantity'] ?? 1));
        $maxQty = (int) config('ecommerce.cart.max_quantity', 100);

        if ($requestedQty > $maxQty) {
            abort(400, "Maximum quantity per item is {$maxQty}.");
        }

        $item = DB::transaction(function () use ($cart, $product, $variant, $requestedQty, $maxQty) {
            $existing = $cart->items()
                ->where('product_id', $product->id)
                ->where('variant_id', $variant?->id)
                ->lockForUpdate()
                ->first();

            $currentQty = $existing ? (int) $existing->quantity : 0;
            $newQty = $currentQty + $requestedQty;

            if ($newQty > $maxQty) {
                abort(400, "Maximum quantity per item is {$maxQty}.");
            }

            $this->assertStockAvailable($product, $variant, $newQty);

            $unitPrice = $this->resolveUnitPrice($product, $variant);

            if ($existing) {
                $existing->update([
                    'quantity'    => $newQty,
                    'unit_price'  => $unitPrice,
                    'total_price' => round($unitPrice * $newQty, 2),
                ]);
                $savedItem = $existing->fresh();
            } else {
                $savedItem = $cart->items()->create([
                    'product_id'  => $product->id,
                    'variant_id'  => $variant?->id,
                    'quantity'    => $requestedQty,
                    'unit_price'  => $unitPrice,
                    'total_price' => round($unitPrice * $requestedQty, 2),
                ]);
            }

            // P6: a cart line that hits a flash-sale pool claims its units now,
            // so the pool — not just warehouse stock — bounds the order.
            $this->syncFlashReservation($savedItem, $newQty, $cart->user_id);

            $this->touchAndRecalculate($cart);

            return $savedItem;
        });

        CartUpdated::dispatch($cart);

        return $item;
    }

    public function updateItem(CartItem $item, array $data): CartItem
    {
        $quantity = (int) ($data['quantity'] ?? 1);

        if ($quantity <= 0) {
            $cart = $item->cart;
            $this->flashSales->releaseForCartItem($item);
            $item->delete();
            $this->touchAndRecalculate($cart);
            CartUpdated::dispatch($cart);
            return $item;
        }

        $maxQty = (int) config('ecommerce.cart.max_quantity', 100);
        if ($quantity > $maxQty) {
            abort(400, "Maximum quantity per item is {$maxQty}.");
        }

        $updated = DB::transaction(function () use ($item, $quantity) {
            $lockedItem = CartItem::with(['product', 'variant'])->whereKey($item->id)->lockForUpdate()->firstOrFail();
            if (!$lockedItem->product || $lockedItem->product->status !== 'active') {
                abort(400, 'This product is no longer available.');
            }

            $this->assertStockAvailable($lockedItem->product, $lockedItem->variant, $quantity);
            $unitPrice = $this->resolveUnitPrice($lockedItem->product, $lockedItem->variant);

            $lockedItem->update([
                'quantity'    => $quantity,
                'unit_price'  => $unitPrice,
                'total_price' => round($unitPrice * $quantity, 2),
            ]);

            $this->syncFlashReservation($lockedItem->fresh(), $quantity, $lockedItem->cart?->user_id);

            $this->touchAndRecalculate($lockedItem->cart);

            return $lockedItem->fresh();
        });

        CartUpdated::dispatch($item->cart);

        return $updated;
    }

    public function removeItem(CartItem $item): Cart
    {
        $cart = $item->cart;
        $this->flashSales->releaseForCartItem($item);
        $item->delete();
        $this->touchAndRecalculate($cart);
        CartUpdated::dispatch($cart);

        return $this->loadCartRelations($cart->fresh());
    }

    public function clearCart(Cart $cart): Cart
    {
        $this->flashSales->releaseForCart($cart);
        $cart->items()->delete();
        $cart->update([
            'coupon_id'        => null,
            'coupon_code'      => null,
            'discount_amount'  => 0,
            'last_activity_at' => now(),
        ]);
        CartUpdated::dispatch($cart);

        return $this->loadCartRelations($cart->fresh());
    }

    public function applyCoupon(Cart $cart, string $couponCode): Cart
    {
        $cleanCode = strtoupper(trim($couponCode));

        $coupon = Coupon::whereRaw('UPPER(code) = ?', [$cleanCode])
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', now()))
            ->first();

        if (!$coupon) {
            abort(422, 'Invalid or expired coupon code.');
        }

        if ($coupon->usage_limit && $coupon->used_count >= $coupon->usage_limit) {
            abort(422, 'This coupon has reached its usage limit.');
        }

        $cart->loadMissing('items');
        $subtotal = $cart->subtotal;
        if ($subtotal <= 0) {
            abort(422, 'Add at least one item to your cart before applying a coupon.');
        }

        if ($coupon->minimum_order_amount && $subtotal < (float) $coupon->minimum_order_amount) {
            abort(422, "Minimum order amount of {$coupon->minimum_order_amount} is required for this coupon.");
        }

        $discount = $this->calculateCouponDiscount($coupon, $subtotal);

        $cart->update([
            'coupon_id'        => $coupon->id,
            'coupon_code'      => $coupon->code,
            'discount_amount'  => $discount,
            'last_activity_at' => now(),
        ]);

        CartUpdated::dispatch($cart);

        return $this->loadCartRelations($cart->fresh());
    }

    public function removeCoupon(Cart $cart): Cart
    {
        $cart->update([
            'coupon_id'        => null,
            'coupon_code'      => null,
            'discount_amount'  => 0,
            'last_activity_at' => now(),
        ]);

        CartUpdated::dispatch($cart);

        return $this->loadCartRelations($cart->fresh());
    }

    /**
     * Get cart items grouped by vendor for split checkout.
     * Supports both direct product.vendor_id ownership and multi-vendor pivot assignments.
     */
    public function getItemsGroupedByVendor(Cart $cart): array
    {
        $cart->loadMissing('items.product.vendor', 'items.product.vendors');

        $groups = [];
        foreach ($cart->items as $item) {
            $vendor = $item->product?->vendor ?? $item->product?->vendors?->first();
            $vendorId = $vendor?->id ?? 0;
            $vendorKey = $vendor?->uuid ?? 'platform';
            $vendorName = $vendor?->shop_name ?? 'Platform Catalog';

            if (!isset($groups[$vendorKey])) {
                $groups[$vendorKey] = [
                    'vendor_id'   => $vendorId,
                    'vendor_uuid' => $vendor?->uuid,
                    'vendor_name' => $vendorName,
                    'vendor_slug' => $vendor?->slug,
                    'items'       => [],
                    'subtotal'    => 0.0,
                ];
            }

            $lineTotal = (float) ($item->total_price ?? $item->total);
            $groups[$vendorKey]['items'][] = $item;
            $groups[$vendorKey]['subtotal'] = round($groups[$vendorKey]['subtotal'] + $lineTotal, 2);
        }

        return array_values($groups);
    }

    /**
     * Merge guest cart into authenticated user cart cleanly with stock enforcement.
     */
    public function mergeGuestCart(string $sessionId, User $user): Cart
    {
        return $this->mergeGuestCartWithReport($sessionId, $user)['cart'];
    }

    /**
     * @return array{cart: Cart, merged_count: int, warnings: array<int, string>}
     */
    public function mergeGuestCartWithReport(string $sessionId, User $user): array
    {
        $cleanSessionId = $this->sanitizeSessionId($sessionId);
        if (!$cleanSessionId) {
            $userCart = $this->getCart($user, null);
            return ['cart' => $userCart, 'merged_count' => 0, 'warnings' => []];
        }

        $warnings = [];
        $mergedCount = 0;

        $userCart = DB::transaction(function () use ($cleanSessionId, $user, &$warnings, &$mergedCount) {
            $guestCart = Cart::with('items.product', 'items.variant')
                ->where('session_id', $cleanSessionId)
                ->whereNull('user_id')
                ->lockForUpdate()
                ->first();

            $userCart = Cart::firstOrCreate(
                ['user_id' => $user->id],
                ['session_id' => Str::random(40), 'last_activity_at' => now()]
            );

            if (!$guestCart || $guestCart->id === $userCart->id) {
                return $userCart;
            }

            $maxQty = (int) config('ecommerce.cart.max_quantity', 100);

            foreach ($guestCart->items as $guestItem) {
                $product = $guestItem->product;
                $variant = $guestItem->variant;

                if (!$product || $product->status !== 'active' || ($variant && !$variant->is_active)) {
                    $warnings[] = ($product?->name ?? 'An unavailable item') . ' was removed during cart sync.';
                    $guestItem->delete();
                    continue;
                }

                $stockLimit = $this->resolveStockLimit($product, $variant, $maxQty);
                if ($stockLimit <= 0) {
                    $warnings[] = "{$product->name} is currently out of stock and was skipped.";
                    $guestItem->delete();
                    continue;
                }

                $unitPrice = $this->resolveUnitPrice($product, $variant);
                $existing = $userCart->items()
                    ->where('product_id', $guestItem->product_id)
                    ->where('variant_id', $guestItem->variant_id)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    $desiredQty = (int) $existing->quantity + (int) $guestItem->quantity;
                    $finalQty = min($stockLimit, $desiredQty);
                    if ($finalQty < $desiredQty) {
                        $warnings[] = "Quantity for {$product->name} was capped at {$finalQty} due to stock availability.";
                    }
                    $existing->update([
                        'quantity'    => $finalQty,
                        'unit_price'  => $unitPrice,
                        'total_price' => round($unitPrice * $finalQty, 2),
                    ]);
                    $guestItem->delete();
                    $mergedCount++;
                } else {
                    $finalQty = min($stockLimit, (int) $guestItem->quantity);
                    if ($finalQty < (int) $guestItem->quantity) {
                        $warnings[] = "Quantity for {$product->name} was adjusted to {$finalQty} due to stock availability.";
                    }
                    $guestItem->update([
                        'cart_id'     => $userCart->id,
                        'quantity'    => $finalQty,
                        'unit_price'  => $unitPrice,
                        'total_price' => round($unitPrice * $finalQty, 2),
                    ]);
                    $mergedCount++;
                }
            }

            if (!$userCart->coupon_id && $guestCart->coupon_id) {
                $userCart->update([
                    'coupon_id'   => $guestCart->coupon_id,
                    'coupon_code' => $guestCart->coupon_code,
                ]);
            }

            $guestCart->delete();
            $this->touchAndRecalculate($userCart);

            return $userCart->fresh();
        });

        if ($mergedCount > 0) {
            CartUpdated::dispatch($userCart);
        }

        return [
            'cart'         => $this->loadCartRelations($userCart),
            'merged_count' => $mergedCount,
            'warnings'     => $warnings,
        ];
    }

    /**
     * Re-validate live product availability, prices, and stock caps before checkout.
     *
     * @return array{valid: bool, warnings: array<int, string>, cart: Cart}
     */
    public function validateCartForCheckout(Cart $cart): array
    {
        $warnings = [];
        $valid = true;
        $maxQty = (int) config('ecommerce.cart.max_quantity', 100);

        DB::transaction(function () use ($cart, $maxQty, &$warnings, &$valid) {
            $cart->load('items.product', 'items.variant');

            if ($cart->items->isEmpty()) {
                $valid = false;
                $warnings[] = 'Your shopping cart is empty.';
                return;
            }

            foreach ($cart->items as $item) {
                $product = $item->product;
                $variant = $item->variant;

                if (!$product || $product->status !== 'active' || ($variant && !$variant->is_active)) {
                    $valid = false;
                    $warnings[] = ($product?->name ?? 'An item') . ' is no longer available and was removed.';
                    $item->delete();
                    continue;
                }

                $stockLimit = $this->resolveStockLimit($product, $variant, $maxQty);
                if ($stockLimit <= 0) {
                    $valid = false;
                    $warnings[] = "{$product->name} is out of stock.";
                    continue;
                }

                $unitPrice = $this->resolveUnitPrice($product, $variant);
                $priceChanged = abs((float) $item->unit_price - $unitPrice) > 0.009;
                $newQty = (int) $item->quantity;

                if ($newQty > $stockLimit) {
                    $valid = false;
                    $newQty = $stockLimit;
                    $warnings[] = "{$product->name} quantity adjusted to {$stockLimit} (remaining stock).";
                }

                if ($priceChanged) {
                    $warnings[] = "Price updated for {$product->name}.";
                }

                // P6: a line can only leave the cart with what its pool hold covers.
                try {
                    $this->flashSales->syncCartLine($item, $newQty, $cart->user_id);
                } catch (FlashSaleException $e) {
                    $held = $this->flashSales->reservationForCartItem($item);
                    $newQty = $held ? (int) $held->quantity : 0;
                    $valid = false;
                    $warnings[] = $e->getMessage();
                }

                if ($priceChanged || $newQty !== (int) $item->quantity) {
                    $item->update([
                        'quantity'    => $newQty,
                        'unit_price'  => $unitPrice,
                        'total_price' => round($unitPrice * $newQty, 2),
                    ]);
                }
            }

            $this->touchAndRecalculate($cart);
        });

        return [
            'valid'    => $valid,
            'warnings' => $warnings,
            'cart'     => $this->loadCartRelations($cart->fresh()),
        ];
    }

    /**
     * Align the cart line's flash-sale reservation with its quantity.
     *
     * @throws \Symfony\Component\HttpKernel\Exception\HttpException 422 when the pool cannot cover it
     */
    private function syncFlashReservation(CartItem $item, int $quantity, ?int $userId): void
    {
        try {
            $this->flashSales->syncCartLine($item, $quantity, $userId);
        } catch (FlashSaleException $e) {
            abort(422, $e->getMessage());
        }
    }

    private function assertStockAvailable(Product $product, ?ProductVariant $variant, int $quantity): void
    {
        if ($variant) {
            if ($quantity > (int) $variant->stock_quantity) {
                abort(400, "Only {$variant->stock_quantity} units available for this variant.");
            }
            return;
        }

        if ($product->manage_stock && $quantity > (int) $product->stock_quantity) {
            abort(400, "Only {$product->stock_quantity} units available.");
        }
    }

    private function resolveStockLimit(Product $product, ?ProductVariant $variant, int $maxQty): int
    {
        if ($variant) {
            return min($maxQty, max(0, (int) $variant->stock_quantity));
        }

        if ($product->manage_stock) {
            return min($maxQty, max(0, (int) $product->stock_quantity));
        }

        return $maxQty;
    }

    private function resolveUnitPrice(Product $product, ?ProductVariant $variant): float
    {
        return round((float) (
            $variant
                ? ($variant->sale_price ?? $variant->price ?? $product->current_price)
                : $product->current_price
        ), 2);
    }

    private function calculateCouponDiscount(Coupon $coupon, float $subtotal): float
    {
        $discount = $coupon->type === 'percentage'
            ? $subtotal * ((float) $coupon->value / 100)
            : (float) $coupon->value;

        if ($coupon->type === 'percentage' && $coupon->maximum_discount !== null) {
            $discount = min($discount, (float) $coupon->maximum_discount);
        }

        return round(min($discount, $subtotal), 2);
    }

    private function touchAndRecalculate(Cart $cart): void
    {
        $freshCart = $cart->fresh(['items', 'coupon']);
        if (!$freshCart) {
            return;
        }

        $subtotal = $freshCart->subtotal;
        $updates = ['last_activity_at' => now()];

        if ($freshCart->coupon_id && $freshCart->coupon) {
            $coupon = $freshCart->coupon;
            $valid = $coupon->is_active
                && $subtotal > 0
                && (!$coupon->starts_at || $coupon->starts_at->lte(now()))
                && (!$coupon->expires_at || $coupon->expires_at->gte(now()))
                && (!$coupon->usage_limit || $coupon->used_count < $coupon->usage_limit)
                && (!$coupon->minimum_order_amount || $subtotal >= (float) $coupon->minimum_order_amount);

            if ($valid) {
                $updates['coupon_code'] = $coupon->code;
                $updates['discount_amount'] = $this->calculateCouponDiscount($coupon, $subtotal);
            } else {
                $updates['coupon_id'] = null;
                $updates['coupon_code'] = null;
                $updates['discount_amount'] = 0;
            }
        } elseif ($subtotal <= 0) {
            $updates['coupon_id'] = null;
            $updates['coupon_code'] = null;
            $updates['discount_amount'] = 0;
        }

        $freshCart->update($updates);
    }

    private function sanitizeSessionId(?string $sessionId): ?string
    {
        if (!$sessionId) {
            return null;
        }
        $trimmed = trim($sessionId);
        return $trimmed !== '' ? Str::limit($trimmed, 100, '') : null;
    }
}
