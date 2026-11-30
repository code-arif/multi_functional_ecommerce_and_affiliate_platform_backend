<?php

namespace Modules\Shipping\Transformers;

use Illuminate\Http\Resources\Json\JsonResource;

class PickupResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'uuid'             => $this->uuid,
            'vendor_uuid'      => optional($this->vendor)?->uuid,
            'courier_uuid'     => optional($this->courier)?->uuid,
            'status'           => $this->status,
            'pickup_date'      => $this->pickup_date?->format('Y-m-d'),
            'pickup_time_from' => $this->pickup_time_from,
            'pickup_time_to'   => $this->pickup_time_to,
            'address'          => $this->address,
            'contact_name'     => $this->contact_name,
            'contact_phone'    => $this->contact_phone,
            'notes'            => $this->notes,
            'parcels'          => $this->parcels,
            'reference_code'   => $this->reference_code,
            'scheduled_at'     => $this->scheduled_at?->toIso8601String(),
            'picked_up_at'     => $this->picked_up_at?->toIso8601String(),
            'cancelled_at'     => $this->cancelled_at?->toIso8601String(),
            'vendor'           => $this->whenLoaded('vendor', fn () => [
                'uuid'      => $this->vendor->uuid,
                'shop_name' => $this->vendor->shop_name,
                'slug'      => $this->vendor->slug,
            ]),
            'courier'          => new CourierResource($this->whenLoaded('courier')),
            'created_at'       => $this->created_at?->toIso8601String(),
            'updated_at'       => $this->updated_at?->toIso8601String(),
        ];
    }
}
