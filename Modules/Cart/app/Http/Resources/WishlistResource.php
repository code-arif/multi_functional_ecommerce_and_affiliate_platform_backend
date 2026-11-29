<?php

namespace Modules\Cart\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Product\Transformers\ProductListResource;

class WishlistResource extends JsonResource
{
    public function toArray($request): array
    {
        $product = $this->whenLoaded('product');
        $hasProduct = $this->relationLoaded('product') && $this->product !== null;

        $isVariable = $hasProduct && $this->product->type === 'variable';
        $primaryUrl = null;
        if ($hasProduct) {
            if ($this->product->relationLoaded('primaryImage')) {
                $primaryUrl = $this->product->primaryImage?->image_url;
            }
            $primaryUrl ??= $this->product->thumbnail_url;
        }

        return [
            'uuid'       => $this->uuid,
            'product_id' => $this->product_id,
            'product'    => $hasProduct ? array_merge(
                (new ProductListResource($this->product))->toArray($request),
                [
                    // Backward-compatible keys alongside ProductListResource fields
                    'thumbnail' => $primaryUrl,
                    'price'     => $isVariable ? $this->product->min_variant_price : (float) $this->product->current_price,
                    'rating'    => (float) $this->product->average_rating,
                    'in_stock'  => $isVariable ? $this->product->variant_is_in_stock : $this->product->is_in_stock,
                ]
            ) : null,
            'created_at' => $this->created_at,
        ];
    }
}
