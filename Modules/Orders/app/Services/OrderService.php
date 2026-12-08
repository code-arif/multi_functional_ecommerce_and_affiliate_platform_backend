<?php

namespace Modules\Orders\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Core\Models\ActivityLog;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\WarehouseStockService;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Enums\PaymentStatus;
use Modules\Orders\Events\OrderPlaced;
use Modules\Orders\Events\OrderStatusUpdated;
use Modules\Orders\Exceptions\InvalidOrderTransitionException;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Orders\Models\OrderPackage;
use Modules\Orders\Models\OrderStatusHistory;
use Modules\Promotions\Services\FlashSaleService;

class OrderService
{
    /**
     * Guards against infinite recursion when ShippingService syncs status changes back to Order.
     */
    public static bool $syncingWithShipment = false;

    public static function withoutShipmentSync(callable $callback): mixed
    {
        $previous = self::$syncingWithShipment;
        self::$syncingWithShipment = true;

        try {
            return $callback();
        } finally {
            self::$syncingWithShipment = $previous;
        }
    }

    public function __construct(
        private InvoiceService $invoiceService,
        private WarehouseStockService $warehouseStockService
    ) {
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Order placement
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Create an order from a structured payload (used by the Checkout module,
     * which splits a single cart into one order per vendor).
     *
     * @param array{
     *     user_id?: int|null,
     *     vendor_id?: int|null,
     *     group_id?: string|null,
     *     order_number?: string|null,
     *     status?: string,
     *     subtotal: float,
     *     shipping_charge?: float,
     *     discount_amount?: float,
     *     coupon_discount?: float,
     *     tax_amount?: float,
     *     total_amount: float,
     *     coupon_code?: string|null,
     *     payment_method?: string,
     *     payment_status?: string,
     *     shipping_method?: string|null,
     *     shipping_name?: string,
     *     shipping_phone?: string,
     *     shipping_email?: string|null,
     *     shipping_address_line1?: string,
     *     shipping_address_line2?: string|null,
     *     shipping_city?: string,
     *     shipping_state?: string|null,
     *     shipping_postal_code?: string|null,
     *     shipping_country?: string,
     *     shipping_address?: string|null,
     *     billing_address?: string|null,
     *     customer_note?: string|null,
     *     tracking_token?: string|null,
     *     guest_email?: string|null,
     *     guest_token?: string|null,
     *     actor_type?: string,
     *     actor_name?: string|null,
     *     items?: array<int, array<string, mixed>>,
     * } $payload
     */
    public function placeOrder(array $payload): Order
    {
        $items = $payload['items'] ?? [];
        unset($payload['items']);

        $actorType = $payload['actor_type'] ?? 'system';
        $actorName = $payload['actor_name'] ?? null;
        unset($payload['actor_type'], $payload['actor_name']);

        $initialStatus = $payload['status'] ?? OrderStatus::Pending->value;
        if (! isset($payload['confirm_deadline_at']) && $initialStatus === OrderStatus::Pending->value) {
            $payload['confirm_deadline_at'] = now()->addHours((int) config('orders.sla_confirm_hours', 24));
        }
        if (! isset($payload['ship_deadline_at'])) {
            $payload['ship_deadline_at'] = now()->addHours((int) config('orders.sla_ship_hours', 48));
        }

        $order = Order::create($payload);

        $createdItems = collect();
        foreach ($items as $item) {
            $createdItems->push($order->items()->create($item));
        }

        // Initial status history entry
        $history = OrderStatusHistory::create([
            'order_id'         => $order->id,
            'old_status'       => null,
            'new_status'       => $order->status,
            'actor_type'       => $actorType,
            'changed_by'       => $order->user_id,
            'changed_by_name'  => $actorName,
            'notes'            => 'Order placed.',
            'notify_customer'  => true,
        ]);

        // Generate the invoice
        $invoice = $this->invoiceService->generateFor($order);

        // Audit trail (Super Admin monitoring)
        $this->logActivity($order, 'created', [], ['status' => $order->status], $order->user_id);

        $order->setRelation('items', $createdItems);
        $order->setRelation('statusHistories', collect([$history]));
        $order->setRelation('invoice', $invoice);

        event(new OrderPlaced($order));

        Log::channel('orders')->info('Order placed', [
            'order_id'     => $order->id,
            'order_number' => $order->order_number,
            'total'        => $order->total_amount,
        ]);

        return $order;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Status machine
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Transition an order to a new status, validating the state machine,
     * recording history, syncing the invoice and firing events.
     */
    public function updateStatus(
        Order $order,
        string $toStatus,
        ?string $note = null,
        ?User $actor = null,
        string $actorType = 'system',
        bool $notifyCustomer = true,
    ): Order {
        $oldStatus = $order->status;
        $from = OrderStatus::fromValue($oldStatus);
        $to = OrderStatus::fromValue($toStatus);

        if (!$to) {
            throw InvalidOrderTransitionException::invalidTarget($toStatus);
        }

        if ($from && $from !== $to && !$from->canTransitionTo($to)) {
            throw InvalidOrderTransitionException::fromTo($from->label(), $to->label());
        }

        // P4.2: an order cannot be marked delivered (which releases commission)
        // without proof of delivery, when that gate is enabled. The proof is written
        // by DeliveryProofService for the customer code or an admin override.
        if (
            $to === OrderStatus::Delivered
            && config('ecommerce.features.delivery_require_proof', false)
            && ! Order::whereKey($order->id)->value('delivery_proof')
        ) {
            abort(422, \Modules\Shipping\Services\DeliveryProofService::BLOCKED_MESSAGE);
        }

        $updates = ['status' => $to->value];

        // Apply status timestamps
        $updates += match ($to) {
            OrderStatus::Confirmed      => ['confirmed_at' => now()],
            OrderStatus::Processing     => ['processed_at' => now(), 'packed_at' => now()],
            OrderStatus::ReadyToShip    => ['ready_to_ship_at' => now(), 'packed_at' => $order->packed_at ?? now()],
            OrderStatus::Shipped        => ['shipped_at' => now()],
            OrderStatus::OutForDelivery => ['out_for_delivery_at' => now()],
            OrderStatus::Delivered      => ['delivered_at' => now()],
            OrderStatus::FailedDelivery => ['failed_delivery_at' => now()],
            OrderStatus::Returned       => ['returned_at' => now()],
            OrderStatus::Cancelled      => [
                'cancelled_at'        => now(),
                'cancel_reason'       => $note,
                'cancellation_source' => $order->cancellation_source ?: $actorType,
            ],
            OrderStatus::Refunded       => ['refunded_at' => now()],
            default                     => [],
        };

        // COD orders are paid once delivered
        if ($to === OrderStatus::Delivered && $order->payment_method === 'cod') {
            $updates['payment_status'] = PaymentStatus::Paid->value;
            $updates['paid_at'] = now();
        }

        // Commit reserved warehouse stock on packing/ready-to-ship/shipment; restore on cancel
        if (in_array($to, [OrderStatus::Processing, OrderStatus::ReadyToShip, OrderStatus::Shipped], true)) {
            $this->warehouseStockService->commitReservationForOrder($order, $actor);
        }

        if ($to === OrderStatus::Cancelled) {
            $this->restoreStock($order, $actor, $note);
            // P6: the units this order took from a flash-sale pool go back too.
            app(FlashSaleService::class)->releaseForOrder($order);
        }

        $order->update($updates);
        $this->syncItemsAndPackagesOnStatus($order, $to);

        OrderStatusHistory::create([
            'order_id'        => $order->id,
            'old_status'      => $oldStatus,
            'new_status'      => $to->value,
            'actor_type'      => $actorType,
            'changed_by'      => $actor?->id,
            'changed_by_name' => $actor?->name,
            'notes'           => $note,
            'notify_customer' => $notifyCustomer,
        ]);

        $this->invoiceService->syncWithOrder($order->fresh());
        if ($to === OrderStatus::Delivered && $order->payment_method === 'cod' && class_exists(\Modules\Finance\Services\FinanceService::class)) {
            try {
                app(\Modules\Finance\Services\FinanceService::class)->recordCodDelivery($order->fresh());
            } catch (\Throwable) {
                // Never block order delivery if COD ledger record fails
            }
        }
        if (! self::$syncingWithShipment) {
            $this->syncShipmentsOnOrderStatus($order->fresh(), $to, $note);
        }
        $this->logActivity($order, 'status_updated', ['status' => $oldStatus], ['status' => $to->value], $actor?->id);

        if ($notifyCustomer) {
            event(new OrderStatusUpdated($order, $oldStatus, $to->value, $actorType));
        }

        Log::channel('orders')->info('Order status updated', [
            'order_id'   => $order->id,
            'old_status' => $oldStatus,
            'new_status' => $to->value,
            'actor'      => $actor?->email,
            'actor_type' => $actorType,
        ]);

        return $order->fresh()->load([
            'items.warehouse',
            'packages.warehouse',
            'shipments.courier',
            'shipments.warehouse',
            'shipments.trackingHistories',
            'statusHistories',
            'payment',
            'invoice',
        ]);
    }

    /**
     * Bulk transition multiple orders safely with per-order validation summary.
     *
     * @return array{updated_count: int, skipped_count: int, errors: array<int, array{uuid: string, reason: string}>}
     */
    public function bulkUpdateStatus(
        array $orderUuids,
        string $toStatus,
        ?string $note = null,
        ?User $actor = null,
        ?int $vendorId = null,
        string $actorType = 'vendor'
    ): array {
        $orders = Order::query()
            ->whereIn('uuid', $orderUuids)
            ->when($vendorId !== null, fn ($q) => $q->forVendor($vendorId))
            ->get();

        $updated = 0;
        $skipped = 0;
        $errors = [];

        foreach ($orders as $order) {
            try {
                $this->updateStatus($order, $toStatus, $note, $actor, $actorType);
                $updated++;
            } catch (\Throwable $e) {
                $skipped++;
                $errors[] = [
                    'uuid'   => $order->uuid,
                    'reason' => $e->getMessage(),
                ];
            }
        }

        return [
            'updated_count' => $updated,
            'skipped_count' => $skipped,
            'errors'        => $errors,
        ];
    }

    /**
     * Pack an order into 1 or more fulfillment packages (grouped by warehouse or explicit split),
     * commit warehouse stock reservation, and optionally mark ready_to_ship.
     */
    public function packOrder(Order $order, array $data, ?User $actor = null, string $actorType = 'vendor'): Order
    {
        return DB::transaction(function () use ($order, $data, $actor, $actorType) {
            $lockedOrder = Order::whereKey($order->id)
                ->with(['items.warehouse', 'packages'])
                ->lockForUpdate()
                ->firstOrFail();

            $from = OrderStatus::fromValue($lockedOrder->status);
            $markReady = (bool) ($data['mark_ready_to_ship'] ?? false);
            $targetStatus = $markReady ? OrderStatus::ReadyToShip->value : OrderStatus::Processing->value;
            $targetEnum = OrderStatus::fromValue($targetStatus);

            if ($from && ! $from->canTransitionTo($targetEnum)) {
                throw InvalidOrderTransitionException::fromTo($from->label(), $targetEnum->label());
            }

            // Commit reserved warehouse stock immediately upon packing
            $this->warehouseStockService->commitReservationForOrder($lockedOrder, $actor);

            $packagesInput = $data['packages'] ?? [];
            $existingPackages = $lockedOrder->packages()->count();

            if (empty($packagesInput)) {
                // Auto-create packages grouped by item warehouse_id when none exist yet
                if ($existingPackages === 0) {
                    $groupedByWh = $lockedOrder->items->groupBy(fn (OrderItem $i) => $i->warehouse_id ?: ($lockedOrder->warehouse_id ?: 0));
                    foreach ($groupedByWh as $whId => $items) {
                        $pkg = OrderPackage::create([
                            'order_id'         => $lockedOrder->id,
                            'vendor_id'        => $lockedOrder->vendor_id,
                            'warehouse_id'     => $whId > 0 ? $whId : null,
                            'package_number'   => OrderPackage::generatePackageNumber(),
                            'status'           => $markReady ? 'ready_to_ship' : 'packed',
                            'courier_name'     => $data['shipping_carrier'] ?? $lockedOrder->shipping_carrier,
                            'tracking_number'  => $data['tracking_number'] ?? $lockedOrder->tracking_number,
                            'weight'           => $data['weight'] ?? null,
                            'notes'            => $data['note'] ?? null,
                            'packed_at'        => now(),
                            'ready_to_ship_at' => $markReady ? now() : null,
                        ]);

                        foreach ($items as $item) {
                            $item->update([
                                'package_id'         => $pkg->id,
                                'fulfillment_status' => $markReady ? 'ready_to_ship' : 'packed',
                                'packed_quantity'    => $item->quantity,
                            ]);
                        }
                    }
                }
            } else {
                // Explicit split package instructions from vendor
                foreach ($packagesInput as $pkgSpec) {
                    $warehouseId = null;
                    if (! empty($pkgSpec['warehouse_uuid'])) {
                        $warehouseId = Warehouse::where('uuid', $pkgSpec['warehouse_uuid'])->value('id');
                    }

                    $pkg = OrderPackage::create([
                        'order_id'         => $lockedOrder->id,
                        'vendor_id'        => $lockedOrder->vendor_id,
                        'warehouse_id'     => $warehouseId ?? $lockedOrder->warehouse_id,
                        'package_number'   => OrderPackage::generatePackageNumber(),
                        'status'           => $markReady ? 'ready_to_ship' : 'packed',
                        'courier_name'     => $pkgSpec['courier_name'] ?? $data['shipping_carrier'] ?? null,
                        'tracking_number'  => $pkgSpec['tracking_number'] ?? $data['tracking_number'] ?? null,
                        'weight'           => $pkgSpec['weight'] ?? null,
                        'dimensions'       => $pkgSpec['dimensions'] ?? null,
                        'notes'            => $pkgSpec['notes'] ?? null,
                        'packed_at'        => now(),
                        'ready_to_ship_at' => $markReady ? now() : null,
                    ]);

                    $itemUuids = $pkgSpec['item_uuids'] ?? [];
                    $matchedItems = ! empty($itemUuids)
                        ? $lockedOrder->items->whereIn('uuid', $itemUuids)
                        : $lockedOrder->items;

                    foreach ($matchedItems as $item) {
                        $item->update([
                            'package_id'         => $pkg->id,
                            'warehouse_id'       => $warehouseId ?? $item->warehouse_id,
                            'fulfillment_status' => $markReady ? 'ready_to_ship' : 'packed',
                            'packed_quantity'    => $item->quantity,
                        ]);
                    }
                }
            }

            if (! empty($data['tracking_number']) || ! empty($data['shipping_carrier'])) {
                $lockedOrder->update([
                    'tracking_number'  => $data['tracking_number'] ?? $lockedOrder->tracking_number,
                    'shipping_carrier' => $data['shipping_carrier'] ?? $lockedOrder->shipping_carrier,
                ]);
            }

            return $this->updateStatus(
                $lockedOrder->fresh(),
                $targetStatus,
                $data['note'] ?? ($markReady ? 'Order packed and marked ready to ship.' : 'Order packed at warehouse.'),
                $actor,
                $actorType
            );
        }, 3);
    }

    /**
     * Build printable Packing Slip + Shipping AWB Label payload.
     */
    public function getPackingSlipData(Order $order): array
    {
        $order->loadMissing(['vendor', 'warehouse', 'items.warehouse', 'packages.warehouse', 'packages.items']);

        OrderPackage::where('order_id', $order->id)
            ->whereNull('label_printed_at')
            ->update(['label_printed_at' => now()]);

        return [
            'order_uuid'       => $order->uuid,
            'order_number'     => $order->order_number,
            'tracking_token'   => $order->tracking_token,
            'tracking_number'  => $order->tracking_number,
            'shipping_carrier' => $order->shipping_carrier,
            'status'           => $order->status,
            'payment_method'   => $order->payment_method,
            'payment_status'   => $order->payment_status,
            'cod_collectible'  => ($order->payment_method === 'cod' && $order->payment_status !== 'paid')
                ? (float) $order->total_amount
                : 0.0,
            'total_amount'     => (float) $order->total_amount,
            'placed_at'        => $order->created_at?->toDateTimeString(),
            'ship_deadline_at' => $order->ship_deadline_at?->toDateTimeString(),
            'sender'           => [
                'shop_name' => $order->vendor?->shop_name ?? config('ecommerce.store_name'),
                'warehouse' => $order->warehouse?->name ?? 'Main Warehouse',
                'address'   => $order->warehouse?->full_address ?? '',
                'phone'     => $order->warehouse?->contact_phone ?? $order->vendor?->phone ?? '',
            ],
            'recipient'        => [
                'name'          => $order->shipping_name,
                'phone'         => $order->shipping_phone,
                'email'         => $order->shipping_email,
                'address_line1' => $order->shipping_address_line1,
                'address_line2' => $order->shipping_address_line2,
                'city'          => $order->shipping_city,
                'state'         => $order->shipping_state,
                'postal_code'   => $order->shipping_postal_code,
                'country'       => $order->shipping_country,
            ],
            'items'            => $order->items->map(fn (OrderItem $i) => [
                'uuid'               => $i->uuid,
                'product_name'       => $i->product_name,
                'product_sku'        => $i->product_sku,
                'variant_attributes' => $i->variant_attributes,
                'quantity'           => (int) $i->quantity,
                'unit_price'         => (float) $i->unit_price,
                'subtotal'           => (float) $i->subtotal,
                'warehouse_name'     => $i->warehouse?->name,
                'package_id'         => $i->package_id,
            ])->values()->all(),
            'packages'         => $order->packages->map(fn (OrderPackage $p) => [
                'uuid'           => $p->uuid,
                'package_number' => $p->package_number,
                'warehouse_name' => $p->warehouse?->name,
                'courier_name'   => $p->courier_name ?? $order->shipping_carrier,
                'tracking_number'=> $p->tracking_number ?? $order->tracking_number,
                'status'         => $p->status,
                'weight'         => $p->weight ? (float) $p->weight : null,
                'items_count'    => $p->items->count(),
            ])->values()->all(),
        ];
    }

    private function syncItemsAndPackagesOnStatus(Order $order, OrderStatus $to): void
    {
        $itemStatus = match ($to) {
            OrderStatus::Confirmed      => 'confirmed',
            OrderStatus::Processing     => 'packed',
            OrderStatus::ReadyToShip    => 'ready_to_ship',
            OrderStatus::Shipped        => 'shipped',
            OrderStatus::OutForDelivery => 'out_for_delivery',
            OrderStatus::Delivered      => 'delivered',
            OrderStatus::FailedDelivery => 'failed_delivery',
            OrderStatus::Returned       => 'returned',
            OrderStatus::Cancelled      => 'cancelled',
            OrderStatus::Refunded       => 'refunded',
            default                     => null,
        };

        if ($itemStatus) {
            foreach ($order->items()->get() as $item) {
                $updates = ['fulfillment_status' => $itemStatus];
                if (in_array($to, [OrderStatus::Processing, OrderStatus::ReadyToShip], true)) {
                    $updates['packed_quantity'] = $item->quantity;
                } elseif (in_array($to, [OrderStatus::Shipped, OrderStatus::OutForDelivery, OrderStatus::Delivered], true)) {
                    $updates['packed_quantity'] = $item->quantity;
                    $updates['shipped_quantity'] = $item->quantity;
                } elseif ($to === OrderStatus::Cancelled) {
                    $updates['cancelled_quantity'] = $item->quantity;
                }
                $item->update($updates);
            }

            $pkgUpdates = ['status' => $itemStatus];
            if ($to === OrderStatus::Processing) {
                $pkgUpdates['packed_at'] = now();
            } elseif ($to === OrderStatus::ReadyToShip) {
                $pkgUpdates['ready_to_ship_at'] = now();
            } elseif ($to === OrderStatus::Shipped) {
                $pkgUpdates['shipped_at'] = now();
            } elseif ($to === OrderStatus::Delivered) {
                $pkgUpdates['delivered_at'] = now();
            }
            $order->packages()->update($pkgUpdates);
        }
    }

    /**
     * Direct cancellation (customer within the cancel window, or admin/vendor).
     */
    public function cancelOrder(Order $order, ?string $reason = null, ?User $actor = null, string $actorType = 'customer'): Order
    {
        if (!$order->can_be_cancelled) {
            throw new \DomainException('This order cannot be cancelled in its current state.');
        }

        return $this->updateStatus($order, OrderStatus::Cancelled->value, $reason ?: 'Cancelled.', $actor, $actorType);
    }

    public function refundOrder(Order $order, ?string $note = null, ?User $actor = null): Order
    {
        $refunded = $this->updateStatus($order, OrderStatus::Refunded->value, $note, $actor, 'admin');

        // P6: a refund puts the flash-sale units back on the shelf.
        app(FlashSaleService::class)->releaseForOrder($refunded);

        return $refunded;
    }

    public function markPaid(Order $order, ?User $actor = null): Order
    {
        $order->update([
            'payment_status' => PaymentStatus::Paid->value,
            'paid_at'        => now(),
        ]);

        $this->invoiceService->syncWithOrder($order->fresh());
        $this->logActivity($order, 'payment_marked_paid', ['payment_status' => 'pending'], ['payment_status' => 'paid'], $actor?->id);

        return $order->fresh()->load(['payment', 'invoice']);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Tracking & notes
    // ─────────────────────────────────────────────────────────────────────────

    public function updateTracking(Order $order, ?string $trackingNumber, ?string $carrier = null): Order
    {
        $order->update([
            'tracking_number'  => $trackingNumber,
            'shipping_carrier' => $carrier,
        ]);

        $this->logActivity($order, 'tracking_updated', [], [
            'tracking_number'  => $trackingNumber,
            'shipping_carrier' => $carrier,
        ]);

        return $order->fresh();
    }

    public function updateAdminNote(Order $order, ?string $note, User $actor): Order
    {
        $order->update(['admin_note' => $note]);

        $this->logActivity($order, 'note_updated', [], ['admin_note' => $note], $actor->id);

        return $order->fresh();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Query helpers
    // ─────────────────────────────────────────────────────────────────────────

    public function findForCustomer(int $userId, string $orderNumber): Order
    {
        $order = Order::with([
                'items',
                'packages.warehouse',
                'shipments.courier',
                'shipments.warehouse',
                'shipments.trackingHistories',
                'payment',
                'statusHistories',
                'cancelRequests',
                'returnRequests.items.orderItem',
                'invoice',
                'vendor',
            ])
            ->where('order_number', $orderNumber)
            ->where('user_id', $userId)
            ->first();

        if (!$order) {
            throw new ModelNotFoundException('No order found.');
        }

        return $order;
    }

    public function getCustomerOrders(int $userId, array $filters = []): LengthAwarePaginator
    {
        return Order::with(['items', 'payment', 'vendor'])
            ->forUser($userId)
            ->byStatus($filters['status'] ?? null)
            ->byPaymentStatus($filters['payment_status'] ?? null)
            ->betweenDates($filters['from'] ?? null, $filters['to'] ?? null)
            ->latest('id')
            ->paginate($filters['per_page'] ?? config('orders.default_per_page', 15));
    }

    public function getVendorOrders(int $vendorId, array $filters = []): LengthAwarePaginator
    {
        return Order::with(['items', 'packages', 'warehouse', 'payment', 'user', 'cancelRequests'])
            ->forVendor($vendorId)
            ->when(! empty($filters['status']), function ($q) use ($filters) {
                $statuses = array_filter(explode(',', (string) $filters['status']));
                count($statuses) > 1 ? $q->whereIn('status', $statuses) : $q->byStatus($statuses[0]);
            })
            ->when(! empty($filters['sla_breached']), function ($q) {
                $q->where(function ($sq) {
                    $sq->whereNotNull('sla_breached_at')
                        ->orWhere(function ($pq) {
                            $pq->where('status', 'pending')->where('confirm_deadline_at', '<', now());
                        })
                        ->orWhere(function ($pq) {
                            $pq->whereIn('status', ['confirmed', 'processing'])->where('ship_deadline_at', '<', now());
                        });
                });
            })
            ->when(! empty($filters['at_risk']), fn ($q) => $this->applyAtRiskFilter($q))
            ->search($filters['search'] ?? null)
            ->betweenDates($filters['from'] ?? null, $filters['to'] ?? null)
            ->latest('id')
            ->paginate($filters['per_page'] ?? config('orders.default_per_page', 15));
    }

    public function getAdminOrders(array $filters = []): LengthAwarePaginator
    {
        return Order::with(['user', 'vendor', 'warehouse', 'items', 'packages', 'payment'])
            ->when(! empty($filters['status']), function ($q) use ($filters) {
                $statuses = array_filter(explode(',', (string) $filters['status']));
                count($statuses) > 1 ? $q->whereIn('status', $statuses) : $q->byStatus($statuses[0]);
            })
            ->byPaymentStatus($filters['payment_status'] ?? null)
            ->when(
                ! empty($filters['vendor_id']),
                fn ($q) => $q->forVendor($filters['vendor_id'])
            )
            ->when(! empty($filters['sla_breached']), fn ($q) => $q->whereNotNull('sla_breached_at'))
            ->when(! empty($filters['at_risk']), fn ($q) => $this->applyAtRiskFilter($q))
            ->search($filters['search'] ?? null)
            ->betweenDates($filters['from'] ?? null, $filters['to'] ?? null)
            ->latest('id')
            ->paginate($filters['per_page'] ?? config('orders.admin_per_page', 20));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Internals
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * P4.4 — orders that are still inside their deadline but close to it, so a
     * seller/admin list can show them before they breach. Already-flagged orders
     * are excluded: they belong to the `sla_breached` filter instead.
     */
    private function applyAtRiskFilter($query): void
    {
        $hours = max(1, (int) config('ecommerce.features.sla_at_risk_hours', 12));
        $now = now();
        $until = now()->addHours($hours);

        $query->whereNull('sla_breached_at')->where(function ($q) use ($now, $until) {
            $q->where(function ($p) use ($now, $until) {
                $p->where('status', OrderStatus::Pending->value)
                    ->whereBetween('confirm_deadline_at', [$now, $until]);
            })->orWhere(function ($p) use ($now, $until) {
                $p->whereIn('status', [OrderStatus::Confirmed->value, OrderStatus::Processing->value])
                    ->whereBetween('ship_deadline_at', [$now, $until]);
            });
        });
    }

    /**
     * Return sold stock back to products/variants when an order is cancelled.
     */
    private function restoreStock(Order $order, ?User $actor = null, ?string $reason = null): void
    {
        $this->warehouseStockService->releaseOrRestoreForOrder($order, $actor, $reason);
    }

    /**
     * Write an entry into the global activity_logs table (module: orders)
     * so Super Admin can monitor every action on the platform.
     */
    private function logActivity(Order $order, string $action, array $old = [], array $new = [], ?int $actorId = null): void
    {
        try {
            ActivityLog::create([
                'user_id'      => $actorId,
                'module'       => 'orders',
                'action'       => $action,
                'subject_type' => Order::class,
                'subject_id'   => $order->id,
                'old_values'   => $old,
                'new_values'   => $new,
                'ip'           => request()->ip(),
                'user_agent'   => request()->userAgent(),
            ]);
        } catch (\Throwable $e) {
            Log::channel('orders')->warning('Failed to write activity log', [
                'order_id' => $order->id,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    /**
     * Propagate direct order status transitions down to linked Shipments cleanly without recursion.
     */
    private function syncShipmentsOnOrderStatus(Order $order, OrderStatus $to, ?string $note = null): void
    {
        if (! class_exists(\Modules\Shipping\Services\ShippingService::class) || ! class_exists(\Modules\Shipping\Models\Shipment::class)) {
            return;
        }

        $targetShipmentStatus = match ($to) {
            OrderStatus::ReadyToShip    => \Modules\Shipping\Models\Shipment::STATUS_PROCESSING,
            OrderStatus::Shipped        => \Modules\Shipping\Models\Shipment::STATUS_IN_TRANSIT,
            OrderStatus::OutForDelivery => \Modules\Shipping\Models\Shipment::STATUS_OUT_FOR_DELIVERY,
            OrderStatus::Delivered      => \Modules\Shipping\Models\Shipment::STATUS_DELIVERED,
            OrderStatus::FailedDelivery => \Modules\Shipping\Models\Shipment::STATUS_FAILED,
            OrderStatus::Returned       => \Modules\Shipping\Models\Shipment::STATUS_RETURNED,
            OrderStatus::Cancelled      => \Modules\Shipping\Models\Shipment::STATUS_CANCELLED,
            default                     => null,
        };

        if (! $targetShipmentStatus) {
            return;
        }

        try {
            $shippingService = app(\Modules\Shipping\Services\ShippingService::class);

            \Modules\Shipping\Services\ShippingService::withoutOrderSync(function () use ($order, $targetShipmentStatus, $note, $shippingService) {
                $shipments = \Modules\Shipping\Models\Shipment::where('order_id', $order->id)->get();

                if ($shipments->isEmpty()) {
                    return;
                }

                foreach ($shipments as $shipment) {
                    if ($shipment->status === $targetShipmentStatus) {
                        continue;
                    }
                    if ($shipment->canTransitionTo($targetShipmentStatus)) {
                        $shippingService->updateStatus(
                            $shipment->id,
                            $targetShipmentStatus,
                            $note ?: "Synced from Order #{$order->order_number} ({$targetShipmentStatus})."
                        );
                    }
                }
            });
        } catch (\Throwable $e) {
            Log::channel('orders')->warning('Shipment sync skipped for order status update', [
                'order_id' => $order->id,
                'status'   => $to->value,
                'error'    => $e->getMessage(),
            ]);
        }
    }
}
