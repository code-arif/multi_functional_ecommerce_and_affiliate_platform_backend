<?php

namespace Modules\Orders\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Finance\Services\FinanceService;
use Modules\Inventory\Models\InventoryLog;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\WarehouseStockService;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Exceptions\InvalidOrderTransitionException;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderItem;
use Modules\Orders\Models\ReturnItem;
use Modules\Orders\Models\ReturnRequest;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Refund;
use Modules\Payments\Services\PaymentService;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;
use Modules\Promotions\Services\FlashSaleService;
use Modules\Shipping\Services\ShippingService;

class ReturnService
{
    public function __construct(
        private WarehouseStockService $warehouseStockService,
        private OrderService $orderService
    ) {
    }

    /**
     * Customer creates a Return Request (RMA) against delivered order items.
     */
    public function submitReturnRequest(Order $order, User $customer, array $data): ReturnRequest
    {
        if ((int) $order->user_id !== (int) $customer->id) {
            abort(403, 'You do not own this order.');
        }

        if (! in_array($order->status, [OrderStatus::Delivered->value, OrderStatus::Returned->value], true)) {
            throw new InvalidOrderTransitionException('Returns can only be requested for delivered orders.');
        }

        $windowDays = (int) config('orders.return_window_days', 14);
        $deliveredAt = $order->delivered_at ?? $order->updated_at;
        if ($deliveredAt && $deliveredAt->copy()->addDays($windowDays)->isPast()) {
            throw new InvalidOrderTransitionException("The {$windowDays}-day return window for this order has expired.");
        }

        return DB::transaction(function () use ($order, $customer, $data) {
            $order->loadMissing('items');
            $itemsByUuid = $order->items->keyBy('uuid');

            $requestedItems = $data['items'] ?? [];
            if (empty($requestedItems)) {
                abort(422, 'At least one order item must be selected for return.');
            }

            $existingReturnedQty = ReturnItem::whereHas('returnRequest', function ($q) use ($order) {
                    $q->where('order_id', $order->id)
                        ->whereNotIn('status', [ReturnRequest::STATUS_REJECTED, ReturnRequest::STATUS_CANCELLED]);
                })
                ->selectRaw('order_item_id, SUM(quantity) as qty')
                ->groupBy('order_item_id')
                ->pluck('qty', 'order_item_id');

            $preparedItems = [];
            $totalRefundAmount = 0.0;
            $requestedQtyByItem = [];

            foreach ($requestedItems as $reqItem) {
                /** @var OrderItem|null $orderItem */
                $orderItem = $itemsByUuid->get($reqItem['order_item_uuid'] ?? '');
                if (! $orderItem) {
                    abort(422, 'Selected item does not belong to this order.');
                }

                $qty = (int) ($reqItem['quantity'] ?? 1);
                $already = (int) ($existingReturnedQty[$orderItem->id] ?? 0);
                if ($qty <= 0 || ($qty + $already) > (int) $orderItem->quantity) {
                    abort(422, "Invalid return quantity for '{$orderItem->product_name}'.");
                }

                // Refund the line's frozen, tax-inclusive snapshot (discount already
                // applied) so a partial return refunds its proportional share of tax.
                $unitRefund = $this->unitRefundableAmount($orderItem, $order);
                $totalRefundAmount += round($unitRefund * $qty, 2);

                $preparedItems[] = [
                    'order_item_id'      => $orderItem->id,
                    'quantity'           => $qty,
                    'condition_reported' => $reqItem['condition_reported'] ?? 'damaged',
                    'qc_outcome'         => ReturnItem::QC_PENDING,
                    'restocked_quantity' => 0,
                    'unit_refund_amount' => $unitRefund,
                ];

                $requestedQtyByItem[$orderItem->id] = ($requestedQtyByItem[$orderItem->id] ?? 0)
                    + $qty + $already;
            }

            // Shipping is only refunded when the customer sends the whole order back,
            // otherwise the outbound delivery was still consumed.
            if ($this->isFullOrderReturn($order, $requestedQtyByItem)) {
                $totalRefundAmount += (float) $order->shipping_charge;
            }

            // Never refund more than the customer still has on the table.
            $totalRefundAmount = $this->capRefundAtRefundable($order, round($totalRefundAmount, 2));

            $rma = ReturnRequest::create([
                'rma_number'      => ReturnRequest::generateRmaNumber(),
                'order_id'        => $order->id,
                'user_id'         => $customer->id,
                'vendor_id'       => $order->vendor_id,
                'warehouse_id'    => $order->warehouse_id ?? $order->items->first()?->warehouse_id,
                'status'          => ReturnRequest::STATUS_REQUESTED,
                'reason_code'     => $data['reason_code'],
                'reason_details'  => $data['reason_details'] ?? null,
                'evidence_images' => $data['evidence_images'] ?? [],
                'resolution_type' => $data['resolution_type'] ?? 'refund',
                'refund_amount'   => $totalRefundAmount,
            ]);

            foreach ($preparedItems as $itemRow) {
                $rma->items()->create($itemRow);
            }

            return $rma->fresh(['order', 'vendor', 'warehouse', 'items.orderItem', 'user']);
        }, 3);
    }

    /**
     * Vendor reviews RMA: approve (optionally creating a reverse Shipment to origin warehouse) or reject.
     */
    public function vendorReview(ReturnRequest $rma, array $data, ?User $actor = null): ReturnRequest
    {
        return DB::transaction(function () use ($rma, $data, $actor) {
            $locked = ReturnRequest::whereKey($rma->id)->with(['order', 'warehouse'])->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [ReturnRequest::STATUS_REQUESTED, ReturnRequest::STATUS_DISPUTED], true)) {
                abort(422, "Cannot review RMA in '{$locked->status}' state.");
            }

            $action = $data['action'] ?? 'approve';

            if ($action === 'reject') {
                $locked->update([
                    'status'       => ReturnRequest::STATUS_REJECTED,
                    'vendor_notes' => $data['note'] ?? $locked->vendor_notes,
                ]);

                return $locked->fresh(['order', 'vendor', 'warehouse', 'items.orderItem', 'user', 'returnShipment']);
            }

            $warehouseId = ! empty($data['warehouse_uuid'])
                ? Warehouse::where('uuid', $data['warehouse_uuid'])->value('id')
                : ($locked->warehouse_id ?? $locked->order?->warehouse_id);

            $updates = [
                'status'       => ReturnRequest::STATUS_VENDOR_APPROVED,
                'warehouse_id' => $warehouseId,
                'vendor_notes' => $data['note'] ?? $locked->vendor_notes,
                'approved_at'  => now(),
            ];

            if (! empty($data['courier_uuid']) && class_exists(ShippingService::class)) {
                $shipment = $this->createReverseShipment($locked, $data['courier_uuid'], $warehouseId, $data['tracking_number'] ?? null);
                $updates['status'] = ReturnRequest::STATUS_PICKUP_SCHEDULED;
                $updates['return_shipment_id'] = $shipment->id;
                $updates['return_tracking_number'] = $shipment->tracking_number;
            }

            $locked->update($updates);

            return $locked->fresh(['order', 'vendor', 'warehouse', 'items.orderItem', 'user', 'returnShipment']);
        }, 3);
    }

    /**
     * Customer escalates a rejected/qc_failed return request into an Admin dispute.
     */
    public function disputeByCustomer(ReturnRequest $rma, User $customer, string $reason): ReturnRequest
    {
        if ((int) $rma->user_id !== (int) $customer->id) {
            abort(403, 'You do not own this return request.');
        }

        if (! in_array($rma->status, [ReturnRequest::STATUS_REJECTED, ReturnRequest::STATUS_QC_FAILED], true)) {
            abort(422, 'Only rejected or failed-QC returns can be disputed.');
        }

        $rma->update([
            'status'      => ReturnRequest::STATUS_DISPUTED,
            'disputed_at' => now(),
            'admin_notes' => trim(($rma->admin_notes ? $rma->admin_notes . "\n" : '') . "Customer dispute: {$reason}"),
        ]);

        return $rma->fresh(['order', 'vendor', 'warehouse', 'items.orderItem', 'user', 'returnShipment']);
    }

    /**
     * Admin arbitrates a disputed/requested return request.
     */
    public function adminArbitrate(ReturnRequest $rma, array $data, User $admin): ReturnRequest
    {
        return DB::transaction(function () use ($rma, $data) {
            $locked = ReturnRequest::whereKey($rma->id)->lockForUpdate()->firstOrFail();
            $decision = $data['decision'] ?? 'approve_return';

            if ($decision === 'reject') {
                $locked->update([
                    'status'      => ReturnRequest::STATUS_REJECTED,
                    'admin_notes' => $data['note'] ?? $locked->admin_notes,
                ]);

                return $locked->fresh(['order', 'vendor', 'warehouse', 'items.orderItem', 'user', 'returnShipment']);
            }

            if ($decision === 'force_refund') {
                $locked->update([
                    'status'       => ReturnRequest::STATUS_QC_PASSED,
                    'admin_notes'  => $data['note'] ?? 'Admin approved direct refund override',
                    'inspected_at' => now(),
                ]);

                return $this->completeRefundForReturn($locked);
            }

            $warehouseId = ! empty($data['warehouse_uuid'])
                ? Warehouse::where('uuid', $data['warehouse_uuid'])->value('id')
                : $locked->warehouse_id;

            $updates = [
                'status'       => ReturnRequest::STATUS_VENDOR_APPROVED,
                'warehouse_id' => $warehouseId,
                'admin_notes'  => $data['note'] ?? $locked->admin_notes,
                'approved_at'  => $locked->approved_at ?? now(),
            ];

            if (! empty($data['courier_uuid']) && class_exists(ShippingService::class)) {
                $shipment = $this->createReverseShipment($locked, $data['courier_uuid'], $warehouseId, $data['tracking_number'] ?? null);
                $updates['status'] = ReturnRequest::STATUS_PICKUP_SCHEDULED;
                $updates['return_shipment_id'] = $shipment->id;
                $updates['return_tracking_number'] = $shipment->tracking_number;
            }

            $locked->update($updates);

            return $locked->fresh(['order', 'vendor', 'warehouse', 'items.orderItem', 'user', 'returnShipment']);
        }, 3);
    }

    /**
     * Mark RMA as received at Warehouse and inspect each return item (`restockable` vs `damaged`/`missing`).
     * Restockable quantities increment WarehouseStock + write `return_restock` InventoryLog;
     * Damaged items write `return_damaged` InventoryLog without inflating sellable stock.
     */
    public function submitWarehouseQc(ReturnRequest $rma, array $data, User $inspector): ReturnRequest
    {
        return DB::transaction(function () use ($rma, $data, $inspector) {
            $locked = ReturnRequest::whereKey($rma->id)
                ->with(['order', 'items.orderItem', 'warehouse'])
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($locked->status, [
                ReturnRequest::STATUS_VENDOR_APPROVED,
                ReturnRequest::STATUS_PICKUP_SCHEDULED,
                ReturnRequest::STATUS_IN_TRANSIT,
                ReturnRequest::STATUS_RECEIVED_AT_WAREHOUSE,
            ], true)) {
                abort(422, "Cannot perform QC on RMA in '{$locked->status}' state.");
            }

            $warehouseId = ! empty($data['warehouse_uuid'])
                ? Warehouse::where('uuid', $data['warehouse_uuid'])->value('id')
                : ($locked->warehouse_id ?? $locked->order?->warehouse_id);

            $warehouse = $warehouseId
                ? Warehouse::find($warehouseId)
                : ($locked->vendor_id ? Warehouse::where('vendor_id', $locked->vendor_id)->orderByDesc('is_default')->first() : null);

            $qcItems = collect($data['items'] ?? [])->keyBy('return_item_uuid');
            $anyApprovedRefund = false;
            $computedRefundTotal = 0.0;
            $approvedQtyByItem = [];

            foreach ($locked->items as $returnItem) {
                $spec = $qcItems->get($returnItem->uuid);
                $outcome = $spec['qc_outcome'] ?? ReturnItem::QC_RESTOCKABLE;
                $restockQty = $outcome === ReturnItem::QC_RESTOCKABLE
                    ? min((int) $returnItem->quantity, (int) ($spec['restocked_quantity'] ?? $returnItem->quantity))
                    : 0;

                $orderItem = $returnItem->orderItem;
                $product = $orderItem ? Product::find($orderItem->product_id) : null;
                $variant = ($orderItem && $orderItem->variant_id) ? ProductVariant::find($orderItem->variant_id) : null;

                if ($warehouse && $product) {
                    if ($outcome === ReturnItem::QC_RESTOCKABLE && $restockQty > 0) {
                        $this->warehouseStockService->adjustStock(
                            $warehouse,
                            $product,
                            $variant,
                            $restockQty,
                            'return_restock',
                            "RMA #{$locked->rma_number} QC passed restock",
                            $inspector,
                            'return_request',
                            $locked->id
                        );
                    } elseif (in_array($outcome, [ReturnItem::QC_DAMAGED, ReturnItem::QC_MISSING], true)) {
                        $stockRow = $this->warehouseStockService->lockOrCreateStockRow($warehouse, $product, $variant, $warehouse->vendor_id);
                        InventoryLog::create([
                            'product_id'     => $product->id,
                            'variant_id'     => $variant?->id,
                            'vendor_id'      => $warehouse->vendor_id ?? $product->vendor_id,
                            'warehouse_id'   => $warehouse->id,
                            'type'           => $outcome === ReturnItem::QC_DAMAGED ? 'return_damaged' : 'return_missing',
                            'quantity'       => 0,
                            'stock_before'   => (int) $stockRow->on_hand_quantity,
                            'stock_after'    => (int) $stockRow->on_hand_quantity,
                            'reference_type' => 'return_request',
                            'reference_id'   => $locked->id,
                            'notes'          => "RMA #{$locked->rma_number} QC flagged {$outcome} ({$returnItem->quantity} unit(s)) - excluded from sellable stock",
                            'created_by'     => $inspector->id,
                        ]);
                    }
                }

                $returnItem->update([
                    'qc_outcome'         => $outcome,
                    'restocked_quantity' => $restockQty,
                ]);

                if (in_array($outcome, [ReturnItem::QC_RESTOCKABLE, ReturnItem::QC_DAMAGED], true)) {
                    $anyApprovedRefund = true;
                    $computedRefundTotal += round((float) $returnItem->unit_refund_amount * (int) $returnItem->quantity, 2);
                    $approvedQtyByItem[$returnItem->order_item_id] = ($approvedQtyByItem[$returnItem->order_item_id] ?? 0)
                        + (int) $returnItem->quantity;
                }
            }

            $passed = ($data['qc_result'] ?? null) === 'passed'
                || (($data['qc_result'] ?? null) !== 'failed' && $anyApprovedRefund);

            // Refund shipping only when every unit of the order is being returned,
            // counting units already covered by other live RMAs on this order.
            if ($passed && $locked->order) {
                $returnedQtyByItem = $this->returnedQuantitiesByItem($locked->order, $locked->id);

                foreach ($approvedQtyByItem as $orderItemId => $qty) {
                    $returnedQtyByItem[$orderItemId] = ($returnedQtyByItem[$orderItemId] ?? 0) + $qty;
                }

                if ($this->isFullOrderReturn($locked->order, $returnedQtyByItem)) {
                    $computedRefundTotal += (float) $locked->order->shipping_charge;
                }
            }

            $resolvedRefund = isset($data['refund_amount'])
                ? (float) $data['refund_amount']
                : ($computedRefundTotal > 0 ? $computedRefundTotal : (float) $locked->refund_amount);

            $locked->update([
                'warehouse_id'  => $warehouse?->id ?? $locked->warehouse_id,
                'status'        => $passed ? ReturnRequest::STATUS_QC_PASSED : ReturnRequest::STATUS_QC_FAILED,
                'qc_notes'      => $data['qc_notes'] ?? null,
                'inspected_by'  => $inspector->id,
                'received_at'   => $locked->received_at ?? now(),
                'inspected_at'  => now(),
                'refund_amount' => $this->capRefundAtRefundable($locked->order, round($resolvedRefund, 2)),
            ]);

            if ($passed && ($data['auto_refund'] ?? true)) {
                return $this->completeRefundForReturn($locked->fresh(), $inspector);
            }

            return $locked->fresh(['order', 'vendor', 'warehouse', 'items.orderItem', 'user', 'returnShipment']);
        }, 3);
    }

    /**
     * Execute refund + finance commission clawback once QC is passed.
     */
    public function completeRefundForReturn(ReturnRequest $rma, ?User $actor = null): ReturnRequest
    {
        return DB::transaction(function () use ($rma, $actor) {
            $locked = ReturnRequest::whereKey($rma->id)->with('order')->lockForUpdate()->firstOrFail();

            if ($locked->status === ReturnRequest::STATUS_REFUNDED) {
                return $locked->fresh(['order', 'vendor', 'warehouse', 'items.orderItem', 'user', 'returnShipment']);
            }

            $order = $locked->order;
            $refundAmount = $order
                ? $this->capRefundAtRefundable($order, (float) $locked->refund_amount)
                : (float) $locked->refund_amount;

            if ($order && round((float) $locked->refund_amount, 2) !== $refundAmount) {
                $locked->update(['refund_amount' => $refundAmount]);
            }

            if ($order && $refundAmount > 0) {
                $locked->loadMissing('items.orderItem');
                $commissionBaseRefund = $this->commissionBaseRefundForRma($locked, $order);

                if (class_exists(PaymentService::class)) {
                    app(PaymentService::class)->refundForOrder(
                        $order,
                        $refundAmount,
                        "RMA #{$locked->rma_number} verified return refund",
                        $actor,
                        $locked->resolution_type
                    );
                }

                if (class_exists(FinanceService::class)) {
                    app(FinanceService::class)->reverseCommissionForReturn(
                        $order,
                        $refundAmount,
                        $locked,
                        "RMA #{$locked->rma_number}",
                        $commissionBaseRefund
                    );
                }

                // Transition order state cleanly (Returned -> Refunded) when return is completed
                if (in_array($order->status, [OrderStatus::Delivered->value, OrderStatus::Returned->value], true)) {
                    $targetOrderStatus = $refundAmount >= (float) $order->total_amount
                        ? OrderStatus::Refunded->value
                        : OrderStatus::Returned->value;

                    try {
                        $this->orderService->updateStatus(
                            $order->fresh(),
                            $targetOrderStatus,
                            "RMA #{$locked->rma_number} refunded (৳{$refundAmount})",
                            $actor,
                            $actor ? 'admin' : 'system'
                        );
                    } catch (\Throwable $e) {
                        Log::channel('orders')->warning('Could not advance order status on RMA refund', [
                            'rma'   => $locked->rma_number,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            // P6: only the units this RMA actually took back go to the pools again.
            $this->releaseFlashSaleUnits($locked);

            $locked->update([
                'status'          => ReturnRequest::STATUS_REFUNDED,
                'refunded_amount' => $refundAmount,
                'refunded_at'     => now(),
            ]);

            return $locked->fresh(['order', 'vendor', 'warehouse', 'items.orderItem', 'user', 'returnShipment']);
        }, 3);
    }

    public function listForCustomer(int $userId, array $filters = []): LengthAwarePaginator
    {
        return ReturnRequest::with(['order:id,uuid,order_number,total_amount,status', 'vendor:id,uuid,shop_name', 'warehouse:id,uuid,name,code', 'items.orderItem', 'returnShipment'])
            ->where('user_id', $userId)
            ->when(! empty($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->latest('id')
            ->paginate(min(max((int) ($filters['per_page'] ?? 15), 1), 100));
    }

    public function listForVendor(int $vendorId, array $filters = []): LengthAwarePaginator
    {
        return ReturnRequest::with(['order:id,uuid,order_number,total_amount,status,payment_method', 'user:id,uuid,name,email,phone', 'warehouse:id,uuid,name,code', 'items.orderItem', 'returnShipment'])
            ->where('vendor_id', $vendorId)
            ->when(! empty($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(! empty($filters['search']), fn ($q) => $q->where('rma_number', 'like', trim($filters['search']) . '%'))
            ->latest('id')
            ->paginate(min(max((int) ($filters['per_page'] ?? 20), 1), 100));
    }

    public function listForAdmin(array $filters = []): LengthAwarePaginator
    {
        return ReturnRequest::with(['order:id,uuid,order_number,total_amount,status,payment_method', 'vendor:id,uuid,shop_name', 'user:id,uuid,name,email,phone', 'warehouse:id,uuid,name,code', 'items.orderItem', 'returnShipment'])
            ->when(! empty($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(! empty($filters['vendor_id']), fn ($q) => $q->where('vendor_id', $filters['vendor_id']))
            ->when(! empty($filters['search']), fn ($q) => $q->where('rma_number', 'like', trim($filters['search']) . '%'))
            ->latest('id')
            ->paginate(min(max((int) ($filters['per_page'] ?? 20), 1), 100));
    }

    /**
     * Give the flash-sale pool back only the units this RMA returned.
     *
     * Restockable units (or units an admin refunded before QC arrived) go back
     * on sale; damaged and missing units were refunded but cannot be resold, so
     * their flash-pool slots stay spent. Returns how many units went back.
     */
    private function releaseFlashSaleUnits(ReturnRequest $rma): int
    {
        if (! class_exists(FlashSaleService::class) || ! $rma->order) {
            return 0;
        }

        $rma->loadMissing('items');

        $quantitiesByOrderItem = [];

        foreach ($rma->items as $returnItem) {
            $quantity = match ($returnItem->qc_outcome) {
                ReturnItem::QC_RESTOCKABLE => (int) $returnItem->restocked_quantity,
                ReturnItem::QC_PENDING => (int) $returnItem->quantity,
                default => 0,
            };

            if ($quantity > 0) {
                $orderItemId = (int) $returnItem->order_item_id;
                $quantitiesByOrderItem[$orderItemId] = ($quantitiesByOrderItem[$orderItemId] ?? 0) + $quantity;
            }
        }

        if ($quantitiesByOrderItem === []) {
            return 0;
        }

        return app(FlashSaleService::class)->releaseForOrderLines($rma->order, $quantitiesByOrderItem);
    }

    /**
     * Gross (tax-inclusive) amount the customer paid for one order line.
     *
     * New orders freeze the post-discount taxable base and its tax per line. Orders
     * written before the snapshot existed only have the gross unit price, so they
     * fall back to that. `orders.tax_rate` distinguishes the two: it is null only
     * when the order predates snapshots (a genuine 0% order still stores 0.0000).
     */
    private function lineRefundableAmount(OrderItem $item, Order $order): float
    {
        if ($order->tax_rate !== null) {
            return round((float) $item->taxable_amount + (float) $item->tax_amount, 2);
        }

        return round((float) $item->unit_price * max(1, (int) $item->quantity), 2);
    }

    private function unitRefundableAmount(OrderItem $item, Order $order): float
    {
        return round(
            $this->lineRefundableAmount($item, $order) / max(1, (int) $item->quantity),
            2
        );
    }

    /**
     * @param array<int,int> $returnedQtyByItem order_item_id => units returned
     */
    private function isFullOrderReturn(Order $order, array $returnedQtyByItem): bool
    {
        $items = $order->relationLoaded('items') ? $order->items : $order->items()->get();

        if ($items->isEmpty()) {
            return false;
        }

        foreach ($items as $item) {
            if ((int) ($returnedQtyByItem[$item->id] ?? 0) < (int) $item->quantity) {
                return false;
            }
        }

        return true;
    }

    /**
     * Units covered by every live (non-rejected, non-cancelled) RMA on an order.
     *
     * @return array<int,int> order_item_id => units
     */
    private function returnedQuantitiesByItem(Order $order, ?int $exceptRmaId = null): array
    {
        return ReturnRequest::query()
            ->where('order_id', $order->id)
            ->whereNotIn('status', [ReturnRequest::STATUS_REJECTED, ReturnRequest::STATUS_CANCELLED])
            ->when($exceptRmaId, fn ($query) => $query->whereKeyNot($exceptRmaId))
            ->with('items')
            ->get()
            ->flatMap(fn (ReturnRequest $rma) => $rma->items)
            ->groupBy('order_item_id')
            ->map(fn ($items) => (int) $items->sum('quantity'))
            ->all();
    }

    /**
     * The most we may still refund on this order: what was paid, minus refunds
     * already completed. COD orders have no payment row until the first refund, so
     * fall back to the order total, which is what the customer owes for the goods.
     */
    private function capRefundAtRefundable(Order $order, float $amount): float
    {
        $payment = Payment::where('order_id', $order->id)->latest('id')->first();
        $paid = $payment ? (float) $payment->amount : (float) $order->total_amount;

        $alreadyRefunded = (float) Refund::where('order_id', $order->id)
            ->where('status', 'completed')
            ->sum('amount');

        $ceiling = round(max(0, $paid - $alreadyRefunded), 2);

        return round(max(0, min($amount, $ceiling)), 2);
    }

    /**
     * Net merchandise (subtotal − discount) being refunded by this RMA.
     *
     * Commission is charged on that base after T6, so the clawback must be measured
     * on the same base. Tax and shipping are excluded even though the customer
     * refund includes them.
     */
    private function commissionBaseRefundForRma(ReturnRequest $rma, Order $order): float
    {
        $items = $order->relationLoaded('items') ? $order->items : $order->items()->get();
        $itemsSubtotal = (float) $items->sum('subtotal');

        if ($itemsSubtotal <= 0) {
            $itemsSubtotal = (float) $order->subtotal;
        }

        $discount = min((float) $order->discount_amount, $itemsSubtotal);
        $total = 0.0;

        foreach ($rma->items as $returnItem) {
            if ($returnItem->qc_outcome === ReturnItem::QC_MISSING) {
                continue;
            }

            $orderItem = $returnItem->orderItem;
            if (! $orderItem) {
                continue;
            }

            $lineSubtotal = (float) $orderItem->subtotal;
            $lineDiscount = $itemsSubtotal > 0 ? $discount * $lineSubtotal / $itemsSubtotal : 0.0;
            $lineBase = max(0, $lineSubtotal - $lineDiscount);
            $qty = max(1, (int) $orderItem->quantity);

            $total += round(($lineBase / $qty) * (int) $returnItem->quantity, 2);
        }

        return round($total, 2);
    }

    private function createReverseShipment(ReturnRequest $rma, string $courierUuid, ?int $warehouseId, ?string $trackingNumber)
    {
        $order = $rma->order;
        $warehouse = $warehouseId ? Warehouse::find($warehouseId) : null;
        $courier = \Modules\Shipping\Models\Courier::findByUuidOrFail($courierUuid);

        $whAddress = $warehouse
            ? implode(', ', array_filter([$warehouse->address_line_1, $warehouse->city, $warehouse->country]))
            : ($order->vendor?->shop_name ?? 'Origin Warehouse');

        return app(ShippingService::class)->createShipmentFromOrder($order, [
            'vendor_id'                => $rma->vendor_id,
            'warehouse_id'             => $warehouse?->id,
            'courier_id'               => $courier->id,
            'tracking_number'          => $trackingNumber ?: ('RMA-' . strtoupper(substr(md5($rma->rma_number . microtime()), 0, 8))),
            'skip_order_tracking_sync' => true,
            'sender_name'       => $order->shipping_name,
            'sender_phone'      => $order->shipping_phone,
            'sender_address'    => implode(', ', array_filter([$order->shipping_address_line1, $order->shipping_city, $order->shipping_country])),
            'recipient_name'    => $warehouse?->contact_name ?? $warehouse?->name ?? 'Warehouse Returns Desk',
            'recipient_phone'   => $warehouse?->contact_phone ?? '',
            'recipient_address' => $whAddress,
            'notes'             => "Reverse pickup for RMA #{$rma->rma_number}",
        ]);
    }
}
