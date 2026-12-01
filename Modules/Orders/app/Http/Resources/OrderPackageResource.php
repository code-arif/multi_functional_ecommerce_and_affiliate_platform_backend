<?php

namespace Modules\Orders\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class OrderPackageResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'uuid'             => $this->uuid,
            'package_number'   => $this->package_number,
            'warehouse_id'     => $this->warehouse_id,
            'warehouse'        => $this->whenLoaded('warehouse', fn () => $this->warehouse ? [
                'uuid' => $this->warehouse->uuid,
                'name' => $this->warehouse->name,
                'code' => $this->warehouse->code,
                'city' => $this->warehouse->city,
            ] : null),
            'status'           => $this->status,
            'courier_name'     => $this->courier_name,
            'tracking_number'  => $this->tracking_number,
            'weight'           => $this->weight !== null ? (float) $this->weight : null,
            'dimensions'       => $this->dimensions,
            'notes'            => $this->notes,
            'packed_at'        => $this->packed_at?->toDateTimeString(),
            'ready_to_ship_at' => $this->ready_to_ship_at?->toDateTimeString(),
            'shipped_at'       => $this->shipped_at?->toDateTimeString(),
            'delivered_at'     => $this->delivered_at?->toDateTimeString(),
            'label_printed_at' => $this->label_printed_at?->toDateTimeString(),
            'items'            => OrderItemResource::collection($this->whenLoaded('items')),
        ];
    }
}
