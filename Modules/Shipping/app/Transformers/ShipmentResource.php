<?php

namespace Modules\Shipping\Transformers;

use Illuminate\Http\Resources\Json\JsonResource;

class ShipmentResource extends JsonResource
{
    public function toArray($request): array
    {
        $courier = $this->whenLoaded('courier');
        $trackingCode = $this->carrier_tracking_code ?: $this->tracking_number;

        return [
            'uuid'                  => $this->uuid,
            'order_uuid'            => optional($this->order)?->uuid,
            'order_package_uuid'    => optional($this->orderPackage)?->uuid,
            'vendor_uuid'           => optional($this->vendor)?->uuid,
            'warehouse_uuid'        => optional($this->warehouse)?->uuid,
            'courier_uuid'          => optional($this->courier)?->uuid,
            'shipping_rate_uuid'    => optional($this->shippingRate)?->uuid,
            'tracking_number'       => $this->tracking_number,
            'carrier_tracking_code' => $this->carrier_tracking_code,
            'tracking_url'          => $courier ? $courier->buildTrackingUrl($trackingCode) : null,
            'status'                => $this->status,
            'method'                => $this->method,
            'weight'                => $this->weight !== null ? (float) $this->weight : null,
            'shipping_cost'         => (float) $this->shipping_cost,
            'sender_name'           => $this->sender_name,
            'sender_phone'          => $this->sender_phone,
            'sender_address'        => $this->sender_address,
            'recipient_name'        => $this->recipient_name,
            'recipient_phone'       => $this->recipient_phone,
            'recipient_address'     => $this->recipient_address,
            'notes'                 => $this->notes,
            'is_overdue_48h'        => in_array($this->status, ['pending', 'processing'], true)
                && $this->created_at
                && $this->created_at->lt(now()->subHours(48)),
            'shipped_at'            => $this->shipped_at?->toIso8601String(),
            'delivered_at'          => $this->delivered_at?->toIso8601String(),
            'courier'               => new CourierResource($this->whenLoaded('courier')),
            'warehouse'             => $this->whenLoaded('warehouse', fn () => $this->warehouse ? [
                'uuid'             => $this->warehouse->uuid,
                'name'             => $this->warehouse->name,
                'code'             => $this->warehouse->code,
                'city'             => $this->warehouse->city,
                'fulfillment_type' => $this->warehouse->fulfillment_type,
            ] : null),
            'order_package'         => $this->whenLoaded('orderPackage', fn () => $this->orderPackage ? [
                'uuid'           => $this->orderPackage->uuid,
                'package_number' => $this->orderPackage->package_number,
                'status'         => $this->orderPackage->status,
            ] : null),
            'vendor'                => $this->whenLoaded('vendor', fn () => [
                'uuid'      => $this->vendor->uuid,
                'shop_name' => $this->vendor->shop_name,
                'slug'      => $this->vendor->slug,
            ]),
            'order'                 => $this->whenLoaded('order', fn () => [
                'uuid'         => $this->order->uuid,
                'order_number' => $this->order->order_number,
                'status'       => $this->order->status,
                'total_amount' => isset($this->order->total_amount) ? (float) $this->order->total_amount : null,
            ]),
            'shipping_rate'         => $this->whenLoaded('shippingRate', fn () => [
                'uuid'   => $this->shippingRate->uuid,
                'name'   => $this->shippingRate->name,
                'method' => $this->shippingRate->method,
            ]),
            'tracking_histories'    => TrackingHistoryResource::collection($this->whenLoaded('trackingHistories')),
            'created_at'            => $this->created_at?->toIso8601String(),
            'updated_at'            => $this->updated_at?->toIso8601String(),
        ];
    }
}
