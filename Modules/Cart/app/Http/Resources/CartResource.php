<?php

namespace Modules\Cart\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class CartResource extends JsonResource
{
    public function toArray($request): array
    {
        $coupon = $this->whenLoaded('coupon');

        return [
            'uuid'            => $this->uuid,
            'session_id'      => $this->session_id,
            'coupon_code'     => $this->coupon_code ?? $coupon?->code,
            'coupon'          => $coupon ? [
                'code'  => $coupon->code,
                'type'  => $coupon->type,
                'value' => (float) $coupon->value,
            ] : null,
            'discount_amount' => (float) $this->discount_amount,
            'subtotal'        => (float) $this->subtotal,
            'total'           => (float) $this->total,
            'item_count'      => (int) $this->item_count,
            'is_empty'        => (bool) $this->is_empty,
            'items'           => CartItemResource::collection($this->whenLoaded('items')),
            'last_activity_at'=> $this->last_activity_at?->toIso8601String(),
            'created_at'      => $this->created_at?->toIso8601String(),
        ];
    }
}
