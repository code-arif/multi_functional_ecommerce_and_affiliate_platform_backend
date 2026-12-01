<?php

namespace Modules\Orders\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class ReturnRequestResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'uuid'                   => $this->uuid,
            'rma_number'             => $this->rma_number,
            'status'                 => $this->status,
            'reason_code'            => $this->reason_code,
            'reason_details'         => $this->reason_details,
            'evidence_images'        => $this->evidence_images ?? [],
            'resolution_type'        => $this->resolution_type,
            'refund_amount'          => (float) $this->refund_amount,
            'refunded_amount'        => (float) $this->refunded_amount,
            'return_tracking_number' => $this->return_tracking_number,
            'vendor_notes'           => $this->vendor_notes,
            'admin_notes'            => $this->admin_notes,
            'qc_notes'               => $this->qc_notes,
            'approved_at'            => $this->approved_at?->toIso8601String(),
            'received_at'            => $this->received_at?->toIso8601String(),
            'inspected_at'           => $this->inspected_at?->toIso8601String(),
            'refunded_at'            => $this->refunded_at?->toIso8601String(),
            'disputed_at'            => $this->disputed_at?->toIso8601String(),
            'created_at'             => $this->created_at?->toIso8601String(),
            'updated_at'             => $this->updated_at?->toIso8601String(),

            'order' => $this->whenLoaded('order', fn () => $this->order ? [
                'uuid'           => $this->order->uuid,
                'order_number'   => $this->order->order_number,
                'status'         => $this->order->status,
                'payment_method' => $this->order->payment_method,
                'payment_status' => $this->order->payment_status,
                'total_amount'   => (float) $this->order->total_amount,
            ] : null),

            'customer' => $this->whenLoaded('user', fn () => $this->user ? [
                'uuid'  => $this->user->uuid,
                'name'  => $this->user->name,
                'email' => $this->user->email,
                'phone' => $this->user->phone,
            ] : null),

            'vendor' => $this->whenLoaded('vendor', fn () => $this->vendor ? [
                'uuid'      => $this->vendor->uuid,
                'shop_name' => $this->vendor->shop_name,
            ] : null),

            'warehouse' => $this->whenLoaded('warehouse', fn () => $this->warehouse ? [
                'uuid' => $this->warehouse->uuid,
                'name' => $this->warehouse->name,
                'code' => $this->warehouse->code,
                'city' => $this->warehouse->city,
            ] : null),

            'return_shipment' => $this->whenLoaded('returnShipment', fn () => $this->returnShipment ? [
                'uuid'            => $this->returnShipment->uuid,
                'tracking_number' => $this->returnShipment->tracking_number,
                'status'          => $this->returnShipment->status,
            ] : null),

            'items' => ReturnItemResource::collection($this->whenLoaded('items')),
        ];
    }
}
