<?php

namespace Modules\Inventory\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Inventory\Events\StockAdjusted;
use Modules\Inventory\Models\InventoryLog;
use Modules\Inventory\Models\StockTransfer;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Models\WarehouseStock;
use Modules\Orders\Models\Order;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;
use Modules\Product\Models\VendorProductPrice;

class WarehouseStockService
{
    public function __construct(private WarehouseAllocationService $allocationService) {}

    /**
     * Lock or initialize a WarehouseStock record cleanly inside a transaction.
     */
    public function lockOrCreateStockRow(
        Warehouse $warehouse,
        Product $product,
        ?ProductVariant $variant = null,
        ?int $vendorId = null
    ): WarehouseStock {
        $variantKey = $variant?->id ?? 0;
        $resolvedVendorId = $vendorId ?? $warehouse->vendor_id ?? $product->vendor_id;

        $row = WarehouseStock::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)
            ->where('variant_key', $variantKey)
            ->lockForUpdate()
            ->first();

        if ($row) {
            return $row;
        }

        // Only inherit catalog stock onto the very first warehouse row for this SKU
        $anyExisting = WarehouseStock::query()
            ->where('product_id', $product->id)
            ->where('variant_key', $variantKey)
            ->exists();

        $seedQty = ! $anyExisting
            ? max(0, (int) ($variant ? $variant->stock_quantity : $product->stock_quantity))
            : 0;

        return WarehouseStock::create([
            'warehouse_id'        => $warehouse->id,
            'vendor_id'           => $resolvedVendorId,
            'product_id'          => $product->id,
            'variant_id'          => $variant?->id,
            'variant_key'         => $variantKey,
            'on_hand_quantity'    => $seedQty,
            'reserved_quantity'   => 0,
            'low_stock_threshold' => (int) ($product->low_stock_threshold ?? 5),
        ]);
    }

    /**
     * Adjust on-hand stock at a specific warehouse, write InventoryLog, and sync catalog totals.
     */
    public function adjustStock(
        Warehouse $warehouse,
        Product $product,
        ?ProductVariant $variant,
        int $delta,
        string $type = 'adjustment',
        ?string $notes = null,
        ?User $actor = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $binLocation = null,
        ?int $lowStockThreshold = null
    ): WarehouseStock {
        return DB::transaction(function () use (
            $warehouse,
            $product,
            $variant,
            $delta,
            $type,
            $notes,
            $actor,
            $referenceType,
            $referenceId,
            $binLocation,
            $lowStockThreshold
        ) {
            $row = $this->lockOrCreateStockRow($warehouse, $product, $variant, $warehouse->vendor_id);
            $before = (int) $row->on_hand_quantity;
            $after = $before + $delta;

            if ($after < (int) $row->reserved_quantity) {
                throw new InvalidArgumentException(
                    "Cannot reduce on-hand stock below reserved quantity ({$row->reserved_quantity})."
                );
            }

            $updates = ['on_hand_quantity' => max(0, $after)];
            if ($binLocation !== null) {
                $updates['bin_location'] = $binLocation;
            }
            if ($lowStockThreshold !== null) {
                $updates['low_stock_threshold'] = max(0, $lowStockThreshold);
            }

            $row->update($updates);

            InventoryLog::create([
                'product_id'     => $product->id,
                'variant_id'     => $variant?->id,
                'vendor_id'      => $warehouse->vendor_id ?? $product->vendor_id,
                'warehouse_id'   => $warehouse->id,
                'type'           => $type,
                'quantity'       => $delta,
                'stock_before'   => $before,
                'stock_after'    => $row->on_hand_quantity,
                'reference_type' => $referenceType,
                'reference_id'   => $referenceId,
                'notes'          => $notes,
                'created_by'     => $actor?->id,
            ]);

            $this->syncCatalogTotals($product, $variant);

            StockAdjusted::dispatch($product->fresh(), $delta, $before, $row->on_hand_quantity, $type, $variant?->fresh());

            return $row->fresh();
        }, 3);
    }

    /**
     * Reserve inventory at checkout for a given warehouse + SKU.
     */
    public function reserveForCheckout(
        Warehouse $warehouse,
        Product $product,
        ?ProductVariant $variant,
        int $quantity,
        ?int $vendorId = null,
        ?int $orderId = null,
        ?User $actor = null
    ): WarehouseStock {
        return $this->reserveForCheckoutWithLog(
            $warehouse,
            $product,
            $variant,
            $quantity,
            $vendorId,
            $orderId,
            $actor,
            true
        )['stock'];
    }

    /**
     * Reserve inventory at checkout and return both the updated stock row and the created InventoryLog,
     * allowing multi-item checkouts to batch catalog total synchronization once per SKU.
     *
     * @return array{stock: WarehouseStock, log: InventoryLog}
     */
    public function reserveForCheckoutWithLog(
        Warehouse $warehouse,
        Product $product,
        ?ProductVariant $variant,
        int $quantity,
        ?int $vendorId = null,
        ?int $orderId = null,
        ?User $actor = null,
        bool $syncTotals = true
    ): array {
        $row = $this->lockOrCreateStockRow($warehouse, $product, $variant, $vendorId);
        $availableBefore = $row->available_quantity;

        if ($product->manage_stock && $availableBefore < $quantity) {
            abort(400, "Insufficient available stock in {$warehouse->name} for '{$product->name}'. Only {$availableBefore} left.");
        }

        $row->increment('reserved_quantity', $quantity);
        $availableAfter = max(0, $availableBefore - $quantity);

        $log = InventoryLog::create([
            'product_id'     => $product->id,
            'variant_id'     => $variant?->id,
            'vendor_id'      => $vendorId ?? $warehouse->vendor_id ?? $product->vendor_id,
            'warehouse_id'   => $warehouse->id,
            'type'           => 'reserved',
            'quantity'       => -$quantity,
            'stock_before'   => $availableBefore,
            'stock_after'    => $availableAfter,
            'reference_type' => $orderId ? Order::class : null,
            'reference_id'   => $orderId,
            'notes'          => "Reserved {$quantity} unit(s) at {$warehouse->name} during checkout.",
            'created_by'     => $actor?->id,
        ]);

        if ($syncTotals) {
            $this->syncCatalogTotals($product, $variant);
        }

        return [
            'stock' => $row->fresh(),
            'log'   => $log,
        ];
    }

    /**
     * Commit reserved stock to permanently deducted on-hand stock when order is packed/shipped.
     */
    public function commitReservationForOrder(Order $order, ?User $actor = null): void
    {
        if ($order->stock_reservation_status !== 'reserved') {
            return;
        }

        $order->loadMissing('items.product', 'items.variant');

        foreach ($order->items->sortBy('product_id') as $item) {
            if (! $item->product || ! $item->product->manage_stock) {
                continue;
            }

            $warehouseId = $item->warehouse_id ?? $order->warehouse_id;
            $warehouse = $warehouseId
                ? Warehouse::find($warehouseId)
                : $this->allocationService->ensureDefaultWarehouse($order->vendor_id);

            if (! $warehouse) {
                continue;
            }

            $row = $this->lockOrCreateStockRow($warehouse, $item->product, $item->variant, $order->vendor_id);
            $beforeOnHand = (int) $row->on_hand_quantity;
            $deductReserve = min((int) $row->reserved_quantity, (int) $item->quantity);
            $newOnHand = max(0, $beforeOnHand - (int) $item->quantity);
            $newReserved = max(0, (int) $row->reserved_quantity - $deductReserve);

            $row->update([
                'on_hand_quantity'  => $newOnHand,
                'reserved_quantity' => $newReserved,
            ]);

            InventoryLog::create([
                'product_id'     => $item->product_id,
                'variant_id'     => $item->product_variant_id,
                'vendor_id'      => $order->vendor_id,
                'warehouse_id'   => $warehouse->id,
                'type'           => 'order_placed',
                'quantity'       => -$item->quantity,
                'stock_before'   => $beforeOnHand,
                'stock_after'    => $newOnHand,
                'reference_type' => Order::class,
                'reference_id'   => $order->id,
                'notes'          => "Committed reserved stock for Order #{$order->order_number}.",
                'created_by'     => $actor?->id,
            ]);

            $this->syncCatalogTotals($item->product, $item->variant);
        }

        $order->update(['stock_reservation_status' => 'committed']);
    }

    /**
     * Release reserved stock OR return committed on-hand stock when an order is cancelled.
     */
    public function releaseOrRestoreForOrder(Order $order, ?User $actor = null, ?string $reason = null): void
    {
        if ($order->stock_reservation_status === 'released') {
            return;
        }

        $order->loadMissing('items.product', 'items.variant');
        $state = $order->stock_reservation_status ?? 'none';

        foreach ($order->items->sortBy('product_id') as $item) {
            $product = $item->product;
            if (! $product || ! $product->manage_stock) {
                continue;
            }

            $warehouseId = $item->warehouse_id ?? $order->warehouse_id;
            $warehouse = $warehouseId ? Warehouse::find($warehouseId) : null;

            if ($warehouse && in_array($state, ['reserved', 'committed'], true)) {
                $row = $this->lockOrCreateStockRow($warehouse, $product, $item->variant, $order->vendor_id);

                if ($state === 'reserved') {
                    $beforeAvailable = $row->available_quantity;
                    $releaseQty = min((int) $row->reserved_quantity, (int) $item->quantity);
                    $row->decrement('reserved_quantity', $releaseQty);
                    $afterAvailable = $row->fresh()->available_quantity;

                    InventoryLog::create([
                        'product_id'     => $product->id,
                        'variant_id'     => $item->product_variant_id,
                        'vendor_id'      => $order->vendor_id,
                        'warehouse_id'   => $warehouse->id,
                        'type'           => 'order_cancelled',
                        'quantity'       => $releaseQty,
                        'stock_before'   => $beforeAvailable,
                        'stock_after'    => $afterAvailable,
                        'reference_type' => Order::class,
                        'reference_id'   => $order->id,
                        'notes'          => $reason ?: "Released reservation for cancelled Order #{$order->order_number}.",
                        'created_by'     => $actor?->id,
                    ]);
                } else {
                    $beforeOnHand = (int) $row->on_hand_quantity;
                    $row->increment('on_hand_quantity', $item->quantity);
                    $afterOnHand = $beforeOnHand + (int) $item->quantity;

                    InventoryLog::create([
                        'product_id'     => $product->id,
                        'variant_id'     => $item->product_variant_id,
                        'vendor_id'      => $order->vendor_id,
                        'warehouse_id'   => $warehouse->id,
                        'type'           => 'order_cancelled',
                        'quantity'       => $item->quantity,
                        'stock_before'   => $beforeOnHand,
                        'stock_after'    => $afterOnHand,
                        'reference_type' => Order::class,
                        'reference_id'   => $order->id,
                        'notes'          => $reason ?: "Restored committed stock for cancelled Order #{$order->order_number}.",
                        'created_by'     => $actor?->id,
                    ]);
                }

                $this->syncCatalogTotals($product, $item->variant);
            } else {
                // Fallback for pre-WMS legacy orders
                $before = (int) $product->stock_quantity;
                $product->increment('stock_quantity', $item->quantity);
                if ($item->product_variant_id && $item->variant) {
                    $item->variant->increment('stock_quantity', $item->quantity);
                }
                if ($product->fresh()->stock_quantity > 0 && $product->stock_status === 'out_of_stock') {
                    $product->update(['stock_status' => 'in_stock']);
                }

                InventoryLog::create([
                    'product_id'     => $product->id,
                    'variant_id'     => $item->product_variant_id,
                    'vendor_id'      => $order->vendor_id,
                    'warehouse_id'   => $warehouse?->id,
                    'type'           => 'order_cancelled',
                    'quantity'       => $item->quantity,
                    'stock_before'   => $before,
                    'stock_after'    => $before + (int) $item->quantity,
                    'reference_type' => Order::class,
                    'reference_id'   => $order->id,
                    'notes'          => $reason ?: "Order #{$order->order_number} cancelled.",
                    'created_by'     => $actor?->id,
                ]);
            }

            if ((int) $product->total_sold > 0) {
                $decrementSold = min((int) $product->total_sold, (int) $item->quantity);
                if ($decrementSold > 0) {
                    $product->decrement('total_sold', $decrementSold);
                }
            }
        }

        if ($state !== 'none') {
            $order->update(['stock_reservation_status' => 'released']);
        }
    }

    /**
     * Create and optionally immediately dispatch an inter-warehouse stock transfer.
     */
    public function createTransfer(
        Warehouse $fromWarehouse,
        Warehouse $toWarehouse,
        array $items,
        ?User $actor = null,
        ?string $notes = null,
        bool $dispatchNow = true
    ): StockTransfer {
        if ($fromWarehouse->id === $toWarehouse->id) {
            throw new InvalidArgumentException('Source and destination warehouses must be different.');
        }

        return DB::transaction(function () use ($fromWarehouse, $toWarehouse, $items, $actor, $notes, $dispatchNow) {
            $transfer = StockTransfer::create([
                'transfer_number'   => StockTransfer::generateTransferNumber(),
                'vendor_id'         => $fromWarehouse->vendor_id ?? $toWarehouse->vendor_id,
                'from_warehouse_id' => $fromWarehouse->id,
                'to_warehouse_id'   => $toWarehouse->id,
                'status'            => StockTransfer::STATUS_DRAFT,
                'notes'             => $notes,
                'created_by'        => $actor?->id,
            ]);

            foreach ($items as $entry) {
                $qty = max(1, (int) $entry['quantity']);
                $product = Product::findOrFail($entry['product_id']);
                $variant = ! empty($entry['variant_id']) ? ProductVariant::findOrFail($entry['variant_id']) : null;

                $transfer->items()->create([
                    'product_id' => $product->id,
                    'variant_id' => $variant?->id,
                    'quantity'   => $qty,
                ]);
            }

            if ($dispatchNow) {
                $transfer = $this->dispatchTransfer($transfer, $actor);
            }

            return $transfer->fresh(['fromWarehouse', 'toWarehouse', 'items.product', 'items.variant']);
        }, 3);
    }

    /**
     * Deduct available stock from source warehouse and mark transfer in_transit.
     */
    public function dispatchTransfer(StockTransfer $transfer, ?User $actor = null): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $actor) {
            $locked = StockTransfer::whereKey($transfer->id)->with(['fromWarehouse', 'items.product', 'items.variant'])->lockForUpdate()->firstOrFail();

            if ($locked->status !== StockTransfer::STATUS_DRAFT) {
                throw new InvalidArgumentException("Only draft transfers can be dispatched (current: {$locked->status}).");
            }

            foreach ($locked->items as $item) {
                $row = $this->lockOrCreateStockRow($locked->fromWarehouse, $item->product, $item->variant, $locked->fromWarehouse->vendor_id);
                if ($row->available_quantity < $item->quantity) {
                    throw new InvalidArgumentException(
                        "Insufficient available stock in {$locked->fromWarehouse->name} for {$item->product->name}."
                    );
                }

                $before = (int) $row->on_hand_quantity;
                $row->decrement('on_hand_quantity', $item->quantity);

                InventoryLog::create([
                    'product_id'     => $item->product_id,
                    'variant_id'     => $item->variant_id,
                    'vendor_id'      => $locked->fromWarehouse->vendor_id,
                    'warehouse_id'   => $locked->fromWarehouse->id,
                    'type'           => 'transfer_out',
                    'quantity'       => -$item->quantity,
                    'stock_before'   => $before,
                    'stock_after'    => $before - $item->quantity,
                    'reference_type' => StockTransfer::class,
                    'reference_id'   => $locked->id,
                    'notes'          => "Transfer {$locked->transfer_number} dispatched to {$locked->toWarehouse?->name}.",
                    'created_by'     => $actor?->id,
                ]);

                $this->syncCatalogTotals($item->product, $item->variant);
            }

            $locked->update([
                'status'        => StockTransfer::STATUS_IN_TRANSIT,
                'dispatched_at' => now(),
            ]);

            return $locked->fresh(['fromWarehouse', 'toWarehouse', 'items.product', 'items.variant']);
        }, 3);
    }

    /**
     * Receive in-transit stock into destination warehouse.
     */
    public function receiveTransfer(StockTransfer $transfer, ?User $actor = null): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $actor) {
            $locked = StockTransfer::whereKey($transfer->id)->with(['toWarehouse', 'fromWarehouse', 'items.product', 'items.variant'])->lockForUpdate()->firstOrFail();

            if ($locked->status !== StockTransfer::STATUS_IN_TRANSIT) {
                throw new InvalidArgumentException("Only in-transit transfers can be received (current: {$locked->status}).");
            }

            foreach ($locked->items as $item) {
                $row = $this->lockOrCreateStockRow($locked->toWarehouse, $item->product, $item->variant, $locked->toWarehouse->vendor_id);
                $before = (int) $row->on_hand_quantity;
                $row->increment('on_hand_quantity', $item->quantity);
                $item->update(['received_quantity' => $item->quantity]);

                InventoryLog::create([
                    'product_id'     => $item->product_id,
                    'variant_id'     => $item->variant_id,
                    'vendor_id'      => $locked->toWarehouse->vendor_id,
                    'warehouse_id'   => $locked->toWarehouse->id,
                    'type'           => 'transfer_in',
                    'quantity'       => $item->quantity,
                    'stock_before'   => $before,
                    'stock_after'    => $before + $item->quantity,
                    'reference_type' => StockTransfer::class,
                    'reference_id'   => $locked->id,
                    'notes'          => "Transfer {$locked->transfer_number} received from {$locked->fromWarehouse?->name}.",
                    'created_by'     => $actor?->id,
                ]);

                $this->syncCatalogTotals($item->product, $item->variant);
            }

            $locked->update([
                'status'      => StockTransfer::STATUS_RECEIVED,
                'received_at' => now(),
                'received_by' => $actor?->id,
            ]);

            return $locked->fresh(['fromWarehouse', 'toWarehouse', 'items.product', 'items.variant']);
        }, 3);
    }

    /**
     * Cancel a draft or in-transit transfer (restoring source warehouse stock if already dispatched).
     */
    public function cancelTransfer(StockTransfer $transfer, ?User $actor = null): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $actor) {
            $locked = StockTransfer::whereKey($transfer->id)->with(['fromWarehouse', 'items.product', 'items.variant'])->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [StockTransfer::STATUS_DRAFT, StockTransfer::STATUS_IN_TRANSIT], true)) {
                throw new InvalidArgumentException("Cannot cancel transfer in status '{$locked->status}'.");
            }

            if ($locked->status === StockTransfer::STATUS_IN_TRANSIT) {
                foreach ($locked->items as $item) {
                    $row = $this->lockOrCreateStockRow($locked->fromWarehouse, $item->product, $item->variant, $locked->fromWarehouse->vendor_id);
                    $before = (int) $row->on_hand_quantity;
                    $row->increment('on_hand_quantity', $item->quantity);

                    InventoryLog::create([
                        'product_id'     => $item->product_id,
                        'variant_id'     => $item->variant_id,
                        'vendor_id'      => $locked->fromWarehouse->vendor_id,
                        'warehouse_id'   => $locked->fromWarehouse->id,
                        'type'           => 'transfer_in',
                        'quantity'       => $item->quantity,
                        'stock_before'   => $before,
                        'stock_after'    => $before + $item->quantity,
                        'reference_type' => StockTransfer::class,
                        'reference_id'   => $locked->id,
                        'notes'          => "Transfer {$locked->transfer_number} cancelled; returned to {$locked->fromWarehouse->name}.",
                        'created_by'     => $actor?->id,
                    ]);

                    $this->syncCatalogTotals($item->product, $item->variant);
                }
            }

            $locked->update([
                'status'       => StockTransfer::STATUS_CANCELLED,
                'cancelled_at' => now(),
            ]);

            return $locked->fresh(['fromWarehouse', 'toWarehouse', 'items.product', 'items.variant']);
        }, 3);
    }

    /**
     * Synchronize sellable stock totals across all active warehouses back onto
     * ProductVariant, Product (stock_quantity / total_stock / stock_status), and VendorProductPrice.
     */
    public function syncCatalogTotals(Product $product, ?ProductVariant $variant = null): void
    {
        $availableExpr = 'COALESCE(SUM(CASE WHEN warehouse_stocks.on_hand_quantity > warehouse_stocks.reserved_quantity THEN warehouse_stocks.on_hand_quantity - warehouse_stocks.reserved_quantity ELSE 0 END), 0)';

        if ($variant) {
            $variantAvailable = (int) WarehouseStock::query()
                ->join('warehouses', 'warehouses.id', '=', 'warehouse_stocks.warehouse_id')
                ->where('warehouse_stocks.product_id', $product->id)
                ->where('warehouse_stocks.variant_key', $variant->id)
                ->where('warehouses.is_active', true)
                ->whereNull('warehouses.deleted_at')
                ->selectRaw("{$availableExpr} as available_sum")
                ->value('available_sum');

            $variant->update(['stock_quantity' => $variantAvailable]);

            $productTotalAvailable = (int) $product->variants()->sum('stock_quantity');
        } else {
            $productTotalAvailable = (int) WarehouseStock::query()
                ->join('warehouses', 'warehouses.id', '=', 'warehouse_stocks.warehouse_id')
                ->where('warehouse_stocks.product_id', $product->id)
                ->where('warehouse_stocks.variant_key', 0)
                ->where('warehouses.is_active', true)
                ->whereNull('warehouses.deleted_at')
                ->selectRaw("{$availableExpr} as available_sum")
                ->value('available_sum');
        }

        $product->update([
            'stock_quantity' => $productTotalAvailable,
            'total_stock'    => $productTotalAvailable,
            'stock_status'   => $productTotalAvailable > 0 ? 'in_stock' : 'out_of_stock',
        ]);

        // Batch-aggregate sellable stock per vendor in a single query (avoids N+1 on multi-vendor offers)
        $vendorListings = VendorProductPrice::where('product_id', $product->id)->get();
        if ($vendorListings->isEmpty()) {
            return;
        }

        $vendorIdsWithStocks = WarehouseStock::query()
            ->where('product_id', $product->id)
            ->whereNotNull('vendor_id')
            ->distinct()
            ->pluck('vendor_id')
            ->flip();

        $activeVendorTotals = WarehouseStock::query()
            ->join('warehouses', 'warehouses.id', '=', 'warehouse_stocks.warehouse_id')
            ->where('warehouse_stocks.product_id', $product->id)
            ->where('warehouses.is_active', true)
            ->whereNull('warehouses.deleted_at')
            ->whereNotNull('warehouses.vendor_id')
            ->groupBy('warehouses.vendor_id')
            ->selectRaw("warehouses.vendor_id as vendor_id, {$availableExpr} as available_sum")
            ->pluck('available_sum', 'vendor_id');

        foreach ($vendorListings as $vpp) {
            $vendorAvailable = (int) ($activeVendorTotals[$vpp->vendor_id] ?? 0);
            if ($vendorAvailable > 0 || $vendorIdsWithStocks->has($vpp->vendor_id)) {
                $vpp->update([
                    'stock_quantity' => $vendorAvailable,
                    'stock_status'   => $vendorAvailable > 0 ? 'in_stock' : 'out_of_stock',
                ]);
            }
        }
    }
}
