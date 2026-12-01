<?php

namespace Modules\Orders\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class ReturnItemResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'uuid'               => $this->uuid,
            'order_item_uuid'    => $this->whenLoaded('orderItem', fn () => $this->orderItem?->uuid),
            'product_name'       => $this->whenLoaded('orderItem', fn () => $this->orderItem?->product_name),
            'product_sku'        => $this->whenLoaded('orderItem', fn () => $this->orderItem?->product_sku),
            'product_image'      => $this->whenLoaded('orderItem', fn () => $this->orderItem?->product_image),
            'quantity'           => (int) $this->quantity,
            'condition_reported' => $this->condition_reported,
            'qc_outcome'         => $this->qc_outcome,
            'restocked_quantity' => (int) $this->restocked_quantity,
            'unit_refund_amount' => (float) $this->unit_refund_amount,
        ];
    }
}
