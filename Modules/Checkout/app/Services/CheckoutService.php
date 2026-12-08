<?php

namespace Modules\Checkout\Services;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Auth\Models\Address;
use Modules\Cart\Models\Cart;
use Modules\Cart\Services\CartService;
use Modules\Checkout\Events\CheckoutProcessed;
use Modules\Checkout\Models\CheckoutIdempotencyKey;
use Modules\Finance\Services\TaxCalculator;
use Modules\Inventory\Services\WarehouseAllocationService;
use Modules\Inventory\Services\WarehouseStockService;
use Modules\Inventory\Models\InventoryLog;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Enums\PaymentStatus;
use Modules\Orders\Models\Order;
use Modules\Orders\Services\OrderService;
use Modules\Payments\Services\PaymentGatewayService;
use Modules\Payments\Services\PaymentService;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;
use Modules\Promotions\Models\Coupon;
use Modules\Promotions\Models\CouponUsage;
use Modules\Promotions\Services\FlashSaleService;
use Modules\Shipping\Services\ShippingService;
use Symfony\Component\HttpKernel\Exception\HttpException;

class CheckoutService
{
    public function __construct(
        private CartService $cartService,
        private PaymentGatewayService $gatewayService,
        private PaymentService $paymentService,
        private ShippingService $shippingService,
        private WarehouseAllocationService $warehouseAllocationService,
        private WarehouseStockService $warehouseStockService,
        private TaxCalculator $taxCalculator,
        private FlashSaleService $flashSales
    ) {}

    /**
     * Get a full authoritative order preview (summary) before placing the order.
     */
    public function preview(Cart $cart, User $user, array $data): array
    {
        $this->ensureCartOwnership($cart, $user);

        $cart->loadMissing(['items.product.vendors', 'items.variant']);
        $itemsByVendor = $this->cartService->getItemsGroupedByVendor($cart);
        $shippingAddress = $this->resolveAddress($data, $user);
        $shippingMethod = $data['shipping_method'] ?? 'standard';
        $shippingRateUuid = $data['shipping_rate_uuid'] ?? null;
        $paymentCode = strtolower((string) ($data['payment_method'] ?? 'cod'));

        $authoritativeSubtotal = 0.0;
        foreach ($itemsByVendor as &$vendorGroup) {
            $groupSubtotal = 0.0;
            $groupWeight = 0.0;
            $groupItemCount = 0;

            foreach ($vendorGroup['items'] as $item) {
                $product = $item->product;
                $variant = $item->variant;
                $unitPrice = $variant
                    ? (float) ($variant->sale_price ?? $variant->price ?? $product?->current_price ?? $item->unit_price)
                    : (float) ($product?->current_price ?? $item->unit_price);

                $groupSubtotal += round($unitPrice * $item->quantity, 2);
                $groupWeight += (float) ($product?->weight ?? 0) * $item->quantity;
                $groupItemCount += (int) $item->quantity;
            }

            $vendorGroup['authoritative_subtotal'] = round($groupSubtotal, 2);
            $vendorGroup['total_weight'] = round($groupWeight, 2);
            $vendorGroup['item_count'] = $groupItemCount;
            $authoritativeSubtotal += $vendorGroup['authoritative_subtotal'];
        }
        unset($vendorGroup);
        $authoritativeSubtotal = round($authoritativeSubtotal, 2);

        $coupon = $this->resolveValidCoupon($cart->coupon_code, $authoritativeSubtotal, $user);
        $couponDiscount = $coupon ? $this->computeCouponDiscount($coupon, $authoritativeSubtotal) : 0.0;
        $taxRate = $this->taxCalculator->rateFor($shippingAddress);

        $groups = [];
        $preFeeTotal = 0.0;
        $remainingDiscount = $couponDiscount;
        $groupCount = count($itemsByVendor);

        foreach ($itemsByVendor as $index => $vendorGroup) {
            $vendorSubtotal = $vendorGroup['authoritative_subtotal'];
            $vendorShipping = $this->resolveShippingCost(
                $vendorSubtotal,
                $vendorGroup['vendor_id'],
                $shippingAddress,
                $shippingMethod,
                $shippingRateUuid,
                $vendorGroup['total_weight'],
                $vendorGroup['item_count']
            );
            $vendorDiscount = $this->allocateProportionalAmount(
                $couponDiscount,
                $remainingDiscount,
                $vendorSubtotal,
                $authoritativeSubtotal,
                $index,
                $groupCount
            );

            // D1: tax follows the money actually collected, so the taxable base is net of
            // the coupon (a coupon is capped at the subtotal, so this cannot go below 0).
            $vendorTaxable = round(max(0, $vendorSubtotal - $vendorDiscount), 2);
            $vendorTax = round($vendorTaxable * $taxRate, 2);
            $vendorTotal = round($vendorTaxable + $vendorShipping + $vendorTax, 2);

            $groups[] = [
                'vendor_id'      => $vendorGroup['vendor_id'],
                'vendor_name'    => $vendorGroup['vendor_name'],
                'items'          => $vendorGroup['items'],
                'subtotal'       => $vendorSubtotal,
                'taxable_amount' => $vendorTaxable,
                'shipping_cost'  => $vendorShipping,
                'tax_amount'     => $vendorTax,
                'discount'       => $vendorDiscount,
                'total'          => $vendorTotal,
            ];

            $preFeeTotal += $vendorTotal;
        }

        $preFeeTotal = round($preFeeTotal, 2);
        $availableGateways = $this->gatewayService->getPublicGateways($preFeeTotal);
        $selectedGateway = collect($availableGateways)->firstWhere('code', $paymentCode);
        $paymentFee = ($selectedGateway && ! empty($selectedGateway['eligible']))
            ? (float) ($selectedGateway['calculated_fee'] ?? 0)
            : 0.0;

        return [
            'items_by_vendor'           => $groups,
            'subtotal'                  => $authoritativeSubtotal,
            'shipping_total'            => round(collect($groups)->sum('shipping_cost'), 2),
            'tax_total'                 => round(collect($groups)->sum('tax_amount'), 2),
            'discount_total'            => round($couponDiscount, 2),
            'payment_fee'               => round($paymentFee, 2),
            'grand_total'               => round($preFeeTotal + $paymentFee, 2),
            'coupon_code'               => $cart->coupon_code,
            'shipping_address'          => $shippingAddress,
            'shipping_method'           => $shippingMethod,
            'tax_rate'                  => $taxRate,
            'item_count'                => $cart->item_count,
            'payment_method'            => $paymentCode,
            'available_payment_methods' => $availableGateways,
        ];
    }

    /**
     * Process checkout safely with an idempotency key so network retries or double-clicks
     * never create duplicate orders or double-deduct stock.
     *
     * @return array{orders: array, replayed: bool, payload: array}
     */
    public function processCheckoutWithIdempotency(
        Cart $cart,
        User $user,
        array $data,
        ?string $idempotencyKey = null
    ): array {
        $this->ensureCartOwnership($cart, $user);

        if (! $idempotencyKey) {
            $orders = $this->processCheckout($cart, $user, $data);

            return [
                'orders'   => $orders,
                'replayed' => false,
                'payload'  => $this->buildCheckoutResponsePayload($orders, false),
            ];
        }

        $idempotencyKey = trim($idempotencyKey);
        $requestHash = hash('sha256', json_encode([
            'user_id'            => $user->id,
            'cart_uuid'          => $cart->uuid,
            'coupon_code'        => $cart->coupon_code,
            'address_uuid'       => $data['address_uuid'] ?? null,
            'shipping_address'   => $data['shipping_address'] ?? null,
            'shipping_method'    => $data['shipping_method'] ?? 'standard',
            'shipping_rate_uuid' => $data['shipping_rate_uuid'] ?? null,
            'payment_method'     => $data['payment_method'] ?? 'cod',
            'notes'              => $data['notes'] ?? null,
        ]));

        // Fast replay check
        $existing = CheckoutIdempotencyKey::query()
            ->where('user_id', $user->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing) {
            if ($existing->status === 'completed' && ! empty($existing->response_payload)) {
                if ($existing->request_hash && $existing->request_hash !== $requestHash) {
                    throw new InvalidArgumentException('Idempotency key cannot be reused with different checkout parameters.');
                }

                $payload = $existing->response_payload;
                $payload['idempotent_replay'] = true;

                return [
                    'orders'   => [],
                    'replayed' => true,
                    'payload'  => $payload,
                ];
            }

            if ($existing->status === 'processing') {
                // Recover from crashed worker locks older than 5 minutes; otherwise reject in-flight duplicate
                if (! $existing->created_at || $existing->created_at->gte(now()->subMinutes(5))) {
                    throw new HttpException(409, 'Checkout is already in progress. Please wait a moment.');
                }
            }

            // Failed or stale processing record -> allow clean retry with the same key
            $existing->delete();
        }

        if ($cart->isEmpty) {
            abort(400, 'Your cart is empty.');
        }

        try {
            $record = CheckoutIdempotencyKey::create([
                'user_id'         => $user->id,
                'idempotency_key' => $idempotencyKey,
                'request_hash'    => $requestHash,
                'cart_uuid'       => $cart->uuid,
                'status'          => 'processing',
                'expires_at'      => now()->addHours(24),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new HttpException(409, 'Duplicate checkout submission detected. Please wait.');
        }

        try {
            $orders = $this->processCheckout($cart, $user, $data, $idempotencyKey);
            $payload = $this->buildCheckoutResponsePayload($orders, false);

            $record->update([
                'status'           => 'completed',
                'group_id'         => $orders[0]->group_id ?? null,
                'response_status'  => 201,
                'response_payload' => $payload,
            ]);

            return [
                'orders'   => $orders,
                'replayed' => false,
                'payload'  => $payload,
            ];
        } catch (\Throwable $e) {
            $record->update([
                'status'        => 'failed',
                'error_message' => Str::limit($e->getMessage(), 500),
            ]);
            throw $e;
        }
    }

    /**
     * Process checkout and create order(s) with deterministic lock ordering and deadlock retry.
     */
    public function processCheckout(Cart $cart, User $user, array $data, ?string $idempotencyKey = null): array
    {
        $this->ensureCartOwnership($cart, $user);

        return DB::transaction(function () use ($cart, $user, $data, $idempotencyKey) {
            // Lock cart to prevent concurrent double-checkout of the same cart
            $lockedCart = Cart::whereKey($cart->id)->lockForUpdate()->firstOrFail();
            $lockedCart->load(['items' => fn ($q) => $q->orderBy('product_id')->orderBy('variant_id'), 'items.product.vendors', 'items.variant']);

            if ($lockedCart->items->isEmpty()) {
                abort(400, 'Your cart is empty.');
            }

            // P6: the flash-sale pool is the second stock gate. A line can only
            // check out with the units its pool claim actually covers.
            try {
                $this->flashSales->assertCheckoutPools($lockedCart, $user->id);
            } catch (\Modules\Promotions\Exceptions\FlashSaleException $e) {
                abort(422, $e->getMessage());
            }

            $shippingAddress = $this->resolveAddress($data, $user);
            $shippingAddrJson = is_string($shippingAddress) ? $shippingAddress : json_encode($shippingAddress);
            $billingAddrJson = isset($data['billing_address'])
                ? (is_string($data['billing_address']) ? $data['billing_address'] : json_encode($data['billing_address']))
                : $shippingAddrJson;

            // Structured shipping snapshot (orders.shipping_* columns)
            $shipping = is_array($shippingAddress) ? $shippingAddress : [];
            $shippingName = trim((string) ($shipping['recipient_name'] ?? $shipping['name'] ?? $user->name));
            $shippingPhone = trim((string) ($shipping['phone'] ?? $user->phone ?? ''));
            $shippingEmail = $shipping['email'] ?? $user->email;
            $shippingMethod = $data['shipping_method'] ?? 'standard';
            $shippingRateUuid = $data['shipping_rate_uuid'] ?? null;

            $paymentMethod = strtolower((string) ($data['payment_method'] ?? 'cod'));
            $notes = $data['notes'] ?? null;

            // Acquire product & variant row locks in deterministic sorted order to prevent InnoDB deadlocks
            $sortedItems = $lockedCart->items->sortBy(fn ($i) => sprintf('%010d-%010d', $i->product_id, $i->variant_id ?? 0));
            $lockedProducts = [];
            $lockedVariants = [];

            foreach ($sortedItems as $item) {
                if (! isset($lockedProducts[$item->product_id])) {
                    $lockedProducts[$item->product_id] = Product::whereKey($item->product_id)->lockForUpdate()->firstOrFail();
                }
                if ($item->variant_id && ! isset($lockedVariants[$item->variant_id])) {
                    $lockedVariants[$item->variant_id] = ProductVariant::whereKey($item->variant_id)->lockForUpdate()->firstOrFail();
                }
            }

            $itemsByVendor = $this->cartService->getItemsGroupedByVendor($lockedCart);

            // Recompute cart subtotal from authoritative DB prices before discount & gateway calculation
            $authoritativeSubtotal = 0.0;
            foreach ($itemsByVendor as &$vendorGroup) {
                $groupSubtotal = 0.0;
                $groupWeight = 0.0;
                $groupItemCount = 0;

                foreach ($vendorGroup['items'] as $item) {
                    /** @var Product $product */
                    $product = $lockedProducts[$item->product_id];
                    /** @var ProductVariant|null $variant */
                    $variant = $item->variant_id ? $lockedVariants[$item->variant_id] : null;

                    if ($product->status !== 'active') {
                        abort(400, "Product '{$product->name}' is no longer available.");
                    }

                    if ($variant) {
                        if ($variant->stock_quantity < $item->quantity) {
                            abort(400, "Insufficient stock for '{$product->name}'. Only {$variant->stock_quantity} left.");
                        }
                        $unitPrice = (float) ($variant->sale_price ?? $variant->price ?? $product->current_price);
                    } else {
                        if ($product->manage_stock && $product->stock_quantity < $item->quantity) {
                            abort(400, "Insufficient stock for '{$product->name}'. Only {$product->stock_quantity} left.");
                        }
                        $unitPrice = (float) $product->current_price;
                    }

                    $lineTotal = round($unitPrice * $item->quantity, 2);
                    $item->setAttribute('locked_product', $product);
                    $item->setAttribute('locked_variant', $variant);
                    $item->setAttribute('authoritative_unit_price', $unitPrice);
                    $item->setAttribute('authoritative_total', $lineTotal);
                    $groupSubtotal += $lineTotal;
                    $groupWeight += (float) ($product->weight ?? 0) * $item->quantity;
                    $groupItemCount += (int) $item->quantity;
                }
                $vendorGroup['authoritative_subtotal'] = round($groupSubtotal, 2);
                $vendorGroup['total_weight'] = round($groupWeight, 2);
                $vendorGroup['item_count'] = $groupItemCount;
                $authoritativeSubtotal += $vendorGroup['authoritative_subtotal'];
            }
            unset($vendorGroup);
            $authoritativeSubtotal = round($authoritativeSubtotal, 2);

            $coupon = $this->resolveValidCoupon($lockedCart->coupon_code, $authoritativeSubtotal, $user);
            $couponDiscount = $coupon ? $this->computeCouponDiscount($coupon, $authoritativeSubtotal) : 0.0;

            // Same rate the preview quotes, plus the class it resolved from so every line
            // can record what it was taxed under (null when only the configured default applied).
            ['rate' => $taxRate, 'tax_class_id' => $taxClassId] = $this->taxCalculator->rateWithClassFor($shippingAddress);

            // First compute per-vendor shipping, tax, discount (without rounding drift) & pre-fee totals
            $preFeeGrandTotal = 0.0;
            $remainingDiscount = $couponDiscount;
            $groupCount = count($itemsByVendor);

            foreach ($itemsByVendor as $index => &$vendorGroup) {
                $vendorSubtotal = $vendorGroup['authoritative_subtotal'];
                $vendorShipping = $this->resolveShippingCost(
                    $vendorSubtotal,
                    $vendorGroup['vendor_id'],
                    $shippingAddress,
                    $shippingMethod,
                    $shippingRateUuid,
                    $vendorGroup['total_weight'],
                    $vendorGroup['item_count']
                );
                $vendorDiscount = $this->allocateProportionalAmount(
                    $couponDiscount,
                    $remainingDiscount,
                    $vendorSubtotal,
                    $authoritativeSubtotal,
                    $index,
                    $groupCount
                );

                // Same base as the preview (D1: post-discount), so quote and charge agree.
                $vendorTaxable = round(max(0, $vendorSubtotal - $vendorDiscount), 2);
                $vendorTax = round($vendorTaxable * $taxRate, 2);
                $vendorBaseTotal = round($vendorTaxable + $vendorShipping + $vendorTax, 2);

                $vendorGroup['computed_shipping'] = $vendorShipping;
                $vendorGroup['computed_taxable'] = $vendorTaxable;
                $vendorGroup['computed_tax'] = $vendorTax;
                $vendorGroup['computed_discount'] = $vendorDiscount;
                $vendorGroup['computed_base_total'] = $vendorBaseTotal;
                $preFeeGrandTotal += $vendorBaseTotal;
            }
            unset($vendorGroup);

            // Validate selected payment gateway dynamically against Admin Gateway Registry
            $gateway = $this->gatewayService->resolveActiveGatewayOrFail(
                $paymentMethod,
                round($preFeeGrandTotal, 2),
                config('ecommerce.currency', 'BDT')
            );

            // Check COD-specific phone policy if configured and explicit phone missing
            if ($gateway->code === 'cod' && ! empty($gateway->settings['require_phone']) && $shippingPhone === '') {
                // Only reject if user explicitly submitted structured object missing phone & user has no phone
                if (is_array($data['shipping_address'] ?? null)) {
                    throw new InvalidArgumentException('A valid phone number is required for Cash on Delivery orders.');
                }
            }

            $totalGatewayFee = $gateway->calculateFee(round($preFeeGrandTotal, 2));
            $initialOrderStatus = (! $gateway->requires_online_action && ! empty($gateway->settings['auto_confirm_order']))
                ? OrderStatus::Confirmed->value
                : OrderStatus::Pending->value;

            /** @var OrderService $orderService */
            $orderService = app(OrderService::class);
            $groupId = Order::generateGroupId();
            $orders = [];
            $remainingFee = $totalGatewayFee;
            $skusToSync = [];

            foreach ($itemsByVendor as $index => $vendorGroup) {
                $vendorSubtotal = $vendorGroup['authoritative_subtotal'];
                $vendorShipping = $vendorGroup['computed_shipping'];
                $vendorTax = $vendorGroup['computed_tax'];
                $vendorDiscount = $vendorGroup['computed_discount'];
                $vendorBaseTotal = $vendorGroup['computed_base_total'];

                // Distribute any payment gateway fee proportionally without rounding drift
                if ($index === $groupCount - 1) {
                    $vendorPaymentFee = round($remainingFee, 2);
                } else {
                    $share = $preFeeGrandTotal > 0 ? ($vendorBaseTotal / $preFeeGrandTotal) : (1 / $groupCount);
                    $vendorPaymentFee = round($totalGatewayFee * $share, 2);
                    $remainingFee = round($remainingFee - $vendorPaymentFee, 2);
                }

                $vendorTotal = round($vendorBaseTotal + $vendorPaymentFee, 2);

                // Allocate warehouse & reserve stock atomically + track total_sold
                $items = [];
                $reservedLogIds = [];
                $primaryWarehouseId = null;
                $vendorOwnerId = $vendorGroup['vendor_id'] > 0 ? $vendorGroup['vendor_id'] : null;

                // Distribute the order's discount and tax across its lines in integer cents
                // (remainder on the last line) so the line snapshots add up to the order exactly.
                $groupItems = array_values($vendorGroup['items']);
                $lineSubtotals = array_map(fn ($line) => (float) $line->getAttribute('authoritative_total'), $groupItems);
                $lineDiscounts = $this->allocateAcrossLines($vendorDiscount, $lineSubtotals);
                $lineTaxables = [];

                foreach ($lineSubtotals as $lineIndex => $lineSubtotal) {
                    $lineTaxables[$lineIndex] = round(max(0, $lineSubtotal - ($lineDiscounts[$lineIndex] ?? 0.0)), 2);
                }

                $lineTaxes = $this->allocateAcrossLines($vendorTax, $lineTaxables);

                foreach ($groupItems as $lineIndex => $item) {
                    /** @var Product $product */
                    $product = $item->getAttribute('locked_product');
                    /** @var ProductVariant|null $variant */
                    $variant = $item->getAttribute('locked_variant');
                    $unitPrice = $item->getAttribute('authoritative_unit_price');
                    $lineTotal = $item->getAttribute('authoritative_total');

                    $allocatedWarehouse = null;
                    if ($variant || $product->manage_stock) {
                        $allocatedWarehouse = $this->warehouseAllocationService->pickWarehouseForItem(
                            $vendorOwnerId ?? $product->vendor_id,
                            $product,
                            $variant,
                            $item->quantity,
                            $shipping
                        );
                        $primaryWarehouseId ??= $allocatedWarehouse->id;

                        $reservation = $this->warehouseStockService->reserveForCheckoutWithLog(
                            $allocatedWarehouse,
                            $product,
                            $variant,
                            $item->quantity,
                            $vendorOwnerId ?? $product->vendor_id,
                            null,
                            $user,
                            syncTotals: false
                        );
                        $reservedLogIds[] = $reservation['log']->id;

                        $skuKey = $product->id . ':' . ($variant?->id ?? 0);
                        $skusToSync[$skuKey] = [$product, $variant];
                    }

                    $items[] = [
                        'product_id'         => $product->id,
                        'product_variant_id' => $variant?->id,
                        'vendor_id'          => $vendorOwnerId,
                        'warehouse_id'       => $allocatedWarehouse?->id,
                        'product_name'       => $product->name,
                        'product_sku'        => $product->sku,
                        'variant_attributes' => $variant?->attributes ?? null,
                        'product_image'      => $product->thumbnail,
                        'unit_price'         => $unitPrice,
                        'quantity'           => $item->quantity,
                        'subtotal'           => $lineTotal,
                        'tax_class_id'       => $taxClassId,
                        'tax_rate'           => $taxRate,
                        'taxable_amount'     => $lineTaxables[$lineIndex] ?? 0.0,
                        'tax_amount'         => $lineTaxes[$lineIndex] ?? 0.0,
                    ];

                    $product->increment('total_sold', $item->quantity);
                }

                $order = $orderService->placeOrder([
                    'user_id'                  => $user->id,
                    'vendor_id'                => $vendorOwnerId,
                    'warehouse_id'             => $primaryWarehouseId,
                    'stock_reservation_status' => ! empty($reservedLogIds) ? 'reserved' : 'none',
                    'group_id'                 => $groupId,
                    'order_number'             => Order::generateOrderNumber(),
                    'status'                   => $initialOrderStatus,
                    'confirmed_at'             => $initialOrderStatus === OrderStatus::Confirmed->value ? now() : null,
                    'subtotal'                 => $vendorSubtotal,
                    'shipping_charge'          => $vendorShipping,
                    'discount_amount'          => $vendorDiscount,
                    'coupon_discount'          => $vendorDiscount,
                    'tax_amount'               => $vendorTax,
                    'tax_rate'                 => $taxRate,
                    'payment_fee'              => $vendorPaymentFee,
                    'total_amount'             => $vendorTotal,
                    'coupon_id'                => $coupon?->id,
                    'coupon_code'              => $coupon?->code,
                    'payment_method'           => $gateway->code,
                    'payment_status'           => PaymentStatus::Pending->value,
                    'shipping_method'          => $shippingMethod,
                    'shipping_name'            => $shippingName,
                    'shipping_phone'           => $shippingPhone,
                    'shipping_email'           => $shippingEmail,
                    'shipping_address_line1'   => $shipping['address_line1'] ?? $shipping['address_line'] ?? $shipping['full'] ?? '',
                    'shipping_address_line2'   => $shipping['address_line2'] ?? null,
                    'shipping_city'            => $shipping['city'] ?? '',
                    'shipping_state'           => $shipping['state'] ?? null,
                    'shipping_postal_code'     => $shipping['postal_code'] ?? null,
                    'shipping_country'         => $shipping['country'] ?? 'Bangladesh',
                    'shipping_address'         => $shippingAddrJson,
                    'billing_address'          => $billingAddrJson,
                    'customer_note'            => $notes,
                    'tracking_token'           => Str::random(32),
                    'idempotency_key'          => $idempotencyKey,
                    'items'                    => $items,
                    'actor_type'               => 'customer',
                    'actor_name'               => $user->name,
                ]);

                // Create initial Payment + Transaction record cleanly for COD / deferred gateways
                if (! $gateway->requires_online_action) {
                    $this->paymentService->initiateCheckoutPayment($order, $gateway, $vendorPaymentFee);
                }

                if (! empty($reservedLogIds)) {
                    InventoryLog::whereIn('id', $reservedLogIds)->update([
                        'reference_type' => Order::class,
                        'reference_id'   => $order->id,
                    ]);
                }

                $orders[] = $order;
            }

            // Sync catalog stock totals once per unique SKU after all reservations complete
            foreach ($skusToSync as [$syncProduct, $syncVariant]) {
                $this->warehouseStockService->syncCatalogTotals($syncProduct, $syncVariant);
            }

            // Atomic conditional coupon increment avoids holding a global row lock across the entire checkout
            if ($coupon && $couponDiscount > 0 && ! empty($orders)) {
                $affected = Coupon::query()
                    ->whereKey($coupon->id)
                    ->where('is_active', true)
                    ->where(fn ($q) => $q->whereNull('usage_limit')->orWhereColumn('used_count', '<', 'usage_limit'))
                    ->increment('used_count');

                if ($affected === 0) {
                    throw new InvalidArgumentException('This coupon has reached its usage limit.');
                }

                CouponUsage::create([
                    'coupon_id'       => $coupon->id,
                    'user_id'         => $user->id,
                    'order_id'        => $orders[0]->id,
                    'group_id'        => $groupId,
                    'discount_amount' => $couponDiscount,
                ]);
            }

            // Cart holds become order holds before the cart is emptied.
            $this->flashSales->consumeForCart($lockedCart, $orders);

            $lockedCart->items()->delete();
            $lockedCart->update([
                'coupon_id'       => null,
                'coupon_code'     => null,
                'discount_amount' => 0,
            ]);

            DB::afterCommit(function () use ($lockedCart, $orders, $user) {
                CheckoutProcessed::dispatch($lockedCart, $orders, $user);

                Log::info('Checkout completed', [
                    'user_id' => $user->id,
                    'orders'  => collect($orders)->pluck('order_number')->toArray(),
                    'total'   => collect($orders)->sum('total_amount'),
                ]);
            });

            return $orders;
        }, 3);
    }

    public function buildCheckoutResponsePayload(array $orders, bool $replayed = false): array
    {
        $first = $orders[0] ?? null;

        return [
            'group_id'          => $first?->group_id,
            'payment_method'    => $first?->payment_method ?? 'cod',
            'payment_status'    => $first?->payment_status ?? 'pending',
            'idempotent_replay' => $replayed,
            'orders'            => collect($orders)->map(fn (Order $o) => [
                'uuid'            => $o->uuid,
                'order_number'    => $o->order_number,
                'group_id'        => $o->group_id,
                'status'          => $o->status,
                'payment_method'  => $o->payment_method,
                'payment_status'  => $o->payment_status,
                'subtotal'        => (float) $o->subtotal,
                'shipping_charge' => (float) $o->shipping_charge,
                'tax_amount'      => (float) $o->tax_amount,
                'payment_fee'     => (float) ($o->payment_fee ?? 0),
                'discount_amount' => (float) $o->discount_amount,
                'total'           => (float) $o->total_amount,
                'tracking_token'  => $o->tracking_token,
                'created_at'      => $o->created_at?->toIso8601String(),
            ])->values()->all(),
            'message' => count($orders) > 1
                ? count($orders) . ' orders placed successfully.'
                : 'Order placed successfully.',
        ];
    }

    public function getShippingOptions(Cart $cart, ?array $shippingAddress = null): array
    {
        $cart->loadMissing(['items.product.vendors', 'items.variant']);
        $itemsByVendor = $this->cartService->getItemsGroupedByVendor($cart);
        $options = [];
        $freeOver = (float) config('ecommerce.shipping.free_over', 1000);
        $baseCharge = (float) config('ecommerce.shipping.default_charge', 60);

        foreach ($itemsByVendor as $vendorGroup) {
            $vendorSubtotal = collect($vendorGroup['items'])->sum(fn ($item) => (float) ($item->total_price ?? $item->total ?? 0));
            $vendorWeight = collect($vendorGroup['items'])->sum(fn ($item) => (float) ($item->product?->weight ?? 0) * $item->quantity);
            $vendorCount = max(1, (int) collect($vendorGroup['items'])->sum('quantity'));
            $methods = [];

            // Query dynamic shipping zones/rates when destination country/city exists
            if ($shippingAddress && (! empty($shippingAddress['country']) || ! empty($shippingAddress['city']))) {
                $zoneRates = $this->shippingService->findRatesForDestination(
                    $shippingAddress['country'] ?? 'Bangladesh',
                    $shippingAddress['state'] ?? null,
                    $shippingAddress['city'] ?? null,
                    $vendorWeight,
                    $vendorCount,
                    $shippingAddress['postal_code'] ?? null,
                    $vendorSubtotal
                );

                foreach ($zoneRates as $rate) {
                    $methods[] = [
                        'id'             => $rate['uuid'],
                        'rate_uuid'      => $rate['uuid'],
                        'name'           => $rate['name'],
                        'method'         => $rate['method'] ?? 'standard',
                        'cost'           => round((float) ($rate['cost'] ?? 0), 2),
                        'estimated_days' => $rate['estimated_days'] ?? '3-5 business days',
                        'courier'        => $rate['courier'] ?? null,
                    ];
                }
            }

            if (empty($methods)) {
                $methods = [
                    [
                        'id'             => 'standard',
                        'name'           => 'Standard Shipping',
                        'cost'           => $vendorSubtotal >= $freeOver ? 0 : $baseCharge,
                        'estimated_days' => '3-5 business days',
                    ],
                    [
                        'id'             => 'express',
                        'name'           => 'Express Shipping',
                        'cost'           => $vendorSubtotal >= $freeOver ? 5 : $baseCharge + 30,
                        'estimated_days' => '1-2 business days',
                    ],
                ];
            }

            $options[] = [
                'vendor_id'          => $vendorGroup['vendor_id'],
                'vendor_name'        => $vendorGroup['vendor_name'],
                'methods'            => $methods,
                'free_shipping_over' => $freeOver,
            ];
        }

        return $options;
    }

    /**
     * Split an order-level amount (discount or tax) across its lines without rounding drift.
     *
     * Every non-final line is floored to the cent and the last line absorbs the remainder,
     * so the shares sum to the order amount by construction — same rule the T1 backfill uses.
     *
     * @param  array<int, float>  $bases  line amounts to split in proportion to, in order
     * @return array<int, float> share per line, indexed like $bases
     */
    private function allocateAcrossLines(float $amount, array $bases): array
    {
        $count = count($bases);

        if ($count === 0) {
            return [];
        }

        $amountCents = (int) round($amount * 100);
        $baseCents = array_map(fn ($base) => (int) round(((float) $base) * 100), $bases);
        $baseCentsTotal = array_sum($baseCents);
        $lastIndex = $count - 1;
        $allocated = 0;
        $shares = [];

        foreach ($baseCents as $index => $cents) {
            $share = $index === $lastIndex
                ? $amountCents - $allocated
                : ($baseCentsTotal > 0 ? intdiv($amountCents * $cents, $baseCentsTotal) : 0);

            $allocated += $share;
            $shares[$index] = round($share / 100, 2);
        }

        return $shares;
    }

    private function allocateProportionalAmount(
        float $totalAmount,
        float &$remaining,
        float $partBase,
        float $totalBase,
        int $index,
        int $groupCount
    ): float {
        if ($totalAmount <= 0 || $groupCount <= 0) {
            return 0.0;
        }

        if ($index === $groupCount - 1) {
            $allocated = round(max(0.0, $remaining), 2);
            $remaining = 0.0;

            return $allocated;
        }

        $share = $totalBase > 0 ? ($partBase / $totalBase) : (1 / $groupCount);
        $allocated = round(min($remaining, $totalAmount * $share), 2);
        $remaining = round(max(0.0, $remaining - $allocated), 2);

        return $allocated;
    }

    private function ensureCartOwnership(Cart $cart, User $user): void
    {
        if ($cart->user_id !== $user->id) {
            abort(403, 'Unauthorized cart access.');
        }
    }

    private function resolveValidCoupon(?string $code, float $subtotal, User $user): ?Coupon
    {
        if (! $code) {
            return null;
        }

        $coupon = Coupon::where('code', $code)->first();

        if (! $coupon || ! $coupon->isValid) {
            return null;
        }

        if ($coupon->usage_limit_per_user) {
            $userUsages = CouponUsage::where('coupon_id', $coupon->id)
                ->where('user_id', $user->id)
                ->count();
            if ($userUsages >= $coupon->usage_limit_per_user) {
                return null;
            }
        }

        if ($coupon->minimum_order_amount && $subtotal < (float) $coupon->minimum_order_amount) {
            return null;
        }

        return $coupon;
    }

    private function computeCouponDiscount(Coupon $coupon, float $subtotal): float
    {
        if ($coupon->type === 'percentage') {
            $discount = $subtotal * ((float) $coupon->value / 100);
            if ($coupon->maximum_discount !== null) {
                $discount = min($discount, (float) $coupon->maximum_discount);
            }

            return round(min($discount, $subtotal), 2);
        }

        return round(min((float) $coupon->value, $subtotal), 2);
    }

    private function resolveShippingCost(
        float $subtotal,
        int $vendorId,
        array $address,
        string $shippingMethod = 'standard',
        ?string $shippingRateUuid = null,
        float $weight = 0.0,
        int $itemCount = 1
    ): float {
        if ($shippingRateUuid && (! empty($address['country']) || ! empty($address['city']))) {
            $rates = $this->shippingService->findRatesForDestination(
                $address['country'] ?? 'Bangladesh',
                $address['state'] ?? null,
                $address['city'] ?? null,
                $weight,
                max(1, $itemCount),
                $address['postal_code'] ?? null,
                $subtotal
            );
            $matched = $rates->firstWhere('uuid', $shippingRateUuid);
            if ($matched) {
                return round((float) ($matched['cost'] ?? 0), 2);
            }
        }

        $freeOver = (float) config('ecommerce.shipping.free_over', 1000);
        $baseRate = (float) config('ecommerce.shipping.default_charge', 60);

        if ($shippingMethod === 'express') {
            return $subtotal >= $freeOver ? 5.0 : ($baseRate + 30.0);
        }

        return $subtotal >= $freeOver ? 0.0 : $baseRate;
    }

    private function resolveAddress(array $data, User $user): array
    {
        if (isset($data['address_uuid'])) {
            $address = Address::where('uuid', $data['address_uuid'])
                ->where('user_id', $user->id)
                ->first();

            if ($address) {
                return [
                    'uuid'           => $address->uuid,
                    'label'          => $address->label,
                    'recipient_name' => $address->recipient_name,
                    'phone'          => $address->phone,
                    'email'          => $address->email ?? $user->email,
                    'address_line1'  => $address->address_line1 ?? '',
                    'address_line2'  => $address->address_line2 ?? '',
                    'address_line'   => $address->address_line1 ?? '',
                    'city'           => $address->city ?? '',
                    'state'          => $address->state ?? '',
                    'postal_code'    => $address->postal_code ?? '',
                    'country'        => $address->country ?? '',
                ];
            }
        }

        if (isset($data['shipping_address'])) {
            return is_array($data['shipping_address'])
                ? $data['shipping_address']
                : ['full' => $data['shipping_address'], 'address_line1' => $data['shipping_address']];
        }

        $default = $user->defaultAddress;
        if ($default) {
            return [
                'uuid'           => $default->uuid,
                'label'          => $default->label ?? 'Default',
                'recipient_name' => $default->recipient_name,
                'phone'          => $default->phone,
                'email'          => $default->email ?? $user->email,
                'address_line1'  => $default->address_line1 ?? '',
                'address_line2'  => $default->address_line2 ?? '',
                'address_line'   => $default->address_line1 ?? '',
                'city'           => $default->city ?? '',
                'state'          => $default->state ?? '',
                'postal_code'    => $default->postal_code ?? '',
                'country'        => $default->country ?? '',
            ];
        }

        return ['full' => 'No address provided'];
    }

}
