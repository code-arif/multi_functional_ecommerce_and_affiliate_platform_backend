<?php

namespace Modules\Inventory\Services;

use Illuminate\Support\Str;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Models\WarehouseStock;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;

class WarehouseAllocationService
{
    /**
     * Return an active default warehouse for the vendor (or platform hub if vendorId is null),
     * auto-provisioning a primary warehouse when none exists yet.
     */
    public function ensureDefaultWarehouse(?int $vendorId = null): Warehouse
    {
        $query = $vendorId !== null
            ? Warehouse::byVendor($vendorId)
            : Warehouse::whereNull('vendor_id');

        $existing = (clone $query)
            ->orderByDesc('is_active')
            ->orderByDesc('is_default')
            ->orderBy('priority')
            ->orderBy('id')
            ->first();

        if ($existing) {
            if (! $existing->is_active) {
                $existing->update(['is_active' => true]);
            }

            return $existing;
        }

        $suffix = $vendorId !== null ? (string) $vendorId : 'hub';

        return Warehouse::create([
            'vendor_id'        => $vendorId,
            'name'             => $vendorId !== null ? 'Main Warehouse' : 'Central Platform Hub',
            'slug'             => 'main-warehouse-' . $suffix . '-' . Str::lower(Str::random(4)),
            'code'             => 'WH-' . strtoupper($suffix) . '-01',
            'fulfillment_type' => $vendorId !== null ? Warehouse::TYPE_VENDOR : Warehouse::TYPE_PLATFORM_HUB,
            'priority'         => 1,
            'country'          => 'Bangladesh',
            'is_active'        => true,
            'is_default'       => true,
        ]);
    }

    /**
     * Select the optimal active warehouse for a specific SKU line item,
     * preferring destination city matches -> lowest priority -> default -> highest available qty.
     */
    public function pickWarehouseForItem(
        ?int $vendorId,
        Product $product,
        ?ProductVariant $variant,
        int $quantity,
        ?array $shippingAddress = null
    ): Warehouse {
        $variantKey = $variant?->id ?? 0;
        $defaultWarehouse = $this->ensureDefaultWarehouse($vendorId);

        // Seed initial warehouse stock lazily if catalog has stock without any warehouse ledger row yet
        $hasAnyRows = WarehouseStock::query()
            ->where('product_id', $product->id)
            ->where('variant_key', $variantKey)
            ->exists();

        if (! $hasAnyRows) {
            $catalogStock = (int) ($variant ? $variant->stock_quantity : $product->stock_quantity);
            WarehouseStock::create([
                'warehouse_id'        => $defaultWarehouse->id,
                'vendor_id'           => $vendorId,
                'product_id'          => $product->id,
                'variant_id'          => $variant?->id,
                'variant_key'         => $variantKey,
                'on_hand_quantity'    => max(0, $catalogStock),
                'reserved_quantity'   => 0,
                'low_stock_threshold' => (int) ($product->low_stock_threshold ?? 5),
            ]);
        }

        $targetCity = strtolower(trim((string) ($shippingAddress['city'] ?? '')));

        $candidates = WarehouseStock::query()
            ->with('warehouse')
            ->where('product_id', $product->id)
            ->where('variant_key', $variantKey)
            ->whereHas('warehouse', function ($q) use ($vendorId) {
                $q->where('is_active', true);
                if ($vendorId !== null) {
                    $q->where(function ($oq) use ($vendorId) {
                        $oq->where('vendor_id', $vendorId)->orWhereNull('vendor_id');
                    });
                }
            })
            ->get()
            ->filter(fn (WarehouseStock $row) => $row->available_quantity >= $quantity);

        if ($candidates->isEmpty()) {
            return $defaultWarehouse;
        }

        $best = $candidates->sortBy(function (WarehouseStock $row) use ($targetCity) {
            $wh = $row->warehouse;
            $cityScore = ($targetCity !== '' && strtolower((string) $wh->city) === $targetCity) ? 0 : 1;
            $defaultScore = $wh->is_default ? 0 : 1;
            $priority = (int) ($wh->priority ?? 99);
            $qtyPenalty = -1 * $row->available_quantity;

            return sprintf('%d-%d-%03d-%010d', $cityScore, $defaultScore, $priority, 1000000 + $qtyPenalty);
        })->first();

        return $best?->warehouse ?? $defaultWarehouse;
    }
}
