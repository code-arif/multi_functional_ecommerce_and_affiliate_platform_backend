<?php

namespace Modules\Cart\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class CartItemResource extends JsonResource
{
    public function toArray($request): array
    {
        $product = $this->whenLoaded('product');
        $variant = $this->whenLoaded('variant');
        $vendor = $product ? ($product->vendor ?? $product->vendors?->first()) : null;

        $maxStock = (int) config('ecommerce.cart.max_quantity', 100);
        if ($variant) {
            $maxStock = min($maxStock, max(0, (int) $variant->stock_quantity));
        } elseif ($product && $product->manage_stock) {
            $maxStock = min($maxStock, max(0, (int) $product->stock_quantity));
        }

        $isAvailable = (bool) (
            $product
            && $product->status === 'active'
            && (!$variant || ($variant->is_active && (int) $variant->stock_quantity > 0))
            && (!$product->manage_stock || $variant || (int) $product->stock_quantity > 0)
        );

        return [
            'uuid'         => $this->uuid,
            'product_uuid' => $product?->uuid,
            'variant_uuid' => $variant?->uuid,
            'quantity'     => (int) $this->quantity,
            'unit_price'   => (float) $this->unit_price,
            'total_price'  => (float) ($this->total_price ?? $this->total),
            'max_quantity' => $maxStock,
            'is_available' => $isAvailable,

            'product' => $this->when($this->relationLoaded('product') && $product, fn () => [
                'uuid'           => $product->uuid,
                'name'           => $product->name,
                'slug'           => $product->slug,
                'sku'            => $product->sku,
                'image'          => $variant?->image_url ?? $product->thumbnail_url,
                'price'          => (float) $product->current_price,
                'old_price'      => $product->sale_price !== null ? (float) $product->price : null,
                'stock_quantity' => (int) $product->stock_quantity,
                'manage_stock'   => (bool) $product->manage_stock,
                'is_in_stock'    => (bool) $product->is_in_stock,
                'vendor'         => $vendor ? [
                    'uuid'      => $vendor->uuid,
                    'shop_name' => $vendor->shop_name,
                    'slug'      => $vendor->slug,
                ] : null,
            ]),

            'variant' => $this->when($this->relationLoaded('variant') && $variant, fn () => [
                'uuid'           => $variant->uuid,
                'sku'            => $variant->sku,
                'name'           => $variant->name,
                'attributes'     => $variant->attributes ?? [],
                'price'          => (float) ($variant->sale_price ?? $variant->price),
                'old_price'      => $variant->sale_price !== null ? (float) $variant->price : null,
                'stock_quantity' => (int) $variant->stock_quantity,
                'image'          => $variant->image_url,
                'is_in_stock'    => (bool) $variant->is_in_stock,
            ]),
        ];
    }
}
