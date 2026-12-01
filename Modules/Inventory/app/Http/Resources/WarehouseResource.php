<?php

namespace Modules\Inventory\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class WarehouseResource extends JsonResource
{
    public function toArray($request): array
    {
        $onHand = (int) ($this->total_on_hand ?? 0);
        $reserved = (int) ($this->total_reserved ?? 0);

        return [
            'uuid'             => $this->uuid,
            'vendor_id'        => $this->vendor_id,
            'vendor'           => $this->whenLoaded('vendor', fn () => $this->vendor ? [
                'uuid'      => $this->vendor->uuid,
                'shop_name' => $this->vendor->shop_name,
            ] : null),
            'name'             => $this->name,
            'slug'             => $this->slug,
            'code'             => $this->code,
            'fulfillment_type' => $this->fulfillment_type ?? 'vendor_warehouse',
            'priority'         => (int) ($this->priority ?? 1),
            'cutoff_time'      => $this->cutoff_time,
            'operating_days'   => $this->operating_days ?? [],
            'full_address'     => $this->full_address,
            'address_line_1'   => $this->address_line_1,
            'address_line_2'   => $this->address_line_2,
            'city'             => $this->city,
            'state'            => $this->state,
            'postal_code'      => $this->postal_code,
            'country'          => $this->country,
            'latitude'         => $this->latitude,
            'longitude'        => $this->longitude,
            'contact_name'     => $this->contact_name,
            'contact_phone'    => $this->contact_phone,
            'is_active'        => (bool) $this->is_active,
            'is_default'       => (bool) $this->is_default,
            'skus_count'       => (int) ($this->stocks_count ?? 0),
            'total_on_hand'    => $onHand,
            'total_reserved'   => $reserved,
            'total_available'  => max(0, $onHand - $reserved),
            'created_at'       => $this->created_at,
            'updated_at'       => $this->updated_at,
        ];
    }
}
