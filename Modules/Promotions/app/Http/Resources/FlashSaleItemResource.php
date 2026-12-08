<?php

namespace Modules\Promotions\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class FlashSaleItemResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'uuid' => $this->uuid,
            'product_id' => $this->product_id,
            'variant_id' => $this->variant_id,
            'product' => $this->whenLoaded('product', fn () => [
                'uuid' => $this->product?->uuid,
                'name' => $this->product?->name,
                'slug' => $this->product?->slug,
                'thumbnail' => $this->product?->thumbnail,
                'price' => (float) $this->product?->price,
            ]),
            'sale_price' => $this->sale_price !== null ? (float) $this->sale_price : null,
            'stock_pool' => (int) $this->stock_pool,
            'sold_count' => (int) $this->sold_count,
            'remaining' => $this->remaining,
            'is_exhausted' => $this->is_exhausted,
            'per_user_limit' => (int) $this->per_user_limit,
            'is_active' => (bool) $this->is_active,
        ];
    }
}
