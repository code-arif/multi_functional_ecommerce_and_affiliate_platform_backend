<?php

namespace Modules\Orders\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    public function toArray($request): array
    {
        $user     = $request->user();
        $isAdmin  = (bool) ($user?->isAdmin());
        $isOwner  = $this->user_id && $this->user_id === $user?->id;
        // VendorMiddleware loads the vendor relation; only then do we expose the token to vendors.
        $isVendor = (bool) ($user && $user->relationLoaded('vendor') && $user->vendor);

        return [
            'id'               => $this->id,
            'uuid'             => $this->uuid,
            'order_number'     => $this->order_number,
            'group_id'         => $this->group_id,
            'user_id'          => $this->user_id,
            'vendor_id'        => $this->vendor_id,
            'warehouse_id'     => $this->warehouse_id,
            'stock_reservation_status' => $this->stock_reservation_status ?? 'none',
            'status'           => $this->status,
            'status_label'     => $this->status_label,
            'payment_method'   => $this->payment_method,
            'payment_status'   => $this->payment_status,
            'payment_status_label' => $this->payment_status_label,

            // Pricing
            'subtotal'         => (float) $this->subtotal,
            'shipping_charge'  => (float) $this->shipping_charge,
            'discount_amount'  => (float) $this->discount_amount,
            'coupon_discount'  => (float) $this->coupon_discount,
            'tax_amount'       => (float) $this->tax_amount,
            'total_amount'     => (float) $this->total_amount,
            'coupon_code'      => $this->coupon_code,

            // Notes
            'customer_note'    => $this->customer_note,
            'admin_note'       => $this->when($isAdmin, $this->admin_note),

            // Flags
            'can_be_cancelled'       => $this->can_be_cancelled,
            'can_be_customer_cancelled' => $this->can_be_customer_cancelled,
            'is_guest_order'         => $this->is_guest_order,

            // Tracking
            'shipping_method'  => $this->shipping_method,
            'tracking_number'  => $this->tracking_number,
            'shipping_carrier' => $this->shipping_carrier,
            'tracking_token'   => $this->when(
                $this->tracking_token && ($isAdmin || $isOwner || $isVendor),
                $this->tracking_token
            ),

            // Shipping address snapshot
            'shipping_address' => [
                'name'        => $this->shipping_name,
                'phone'       => $this->shipping_phone,
                'email'       => $this->shipping_email,
                'address_line1' => $this->shipping_address_line1,
                'address_line2' => $this->shipping_address_line2,
                'city'        => $this->shipping_city,
                'state'       => $this->shipping_state,
                'postal_code' => $this->shipping_postal_code,
                'country'     => $this->shipping_country,
            ],

            // Timeline & SLA
            'sla' => [
                'confirm_deadline_at' => $this->confirm_deadline_at?->toDateTimeString(),
                'ship_deadline_at'    => $this->ship_deadline_at?->toDateTimeString(),
                'sla_breached_at'     => $this->sla_breached_at?->toDateTimeString(),
                'is_sla_breached'     => (bool) $this->sla_breached_at || (
                    in_array($this->status, ['pending', 'confirmed', 'processing'], true) &&
                    (($this->status === 'pending' && $this->confirm_deadline_at?->isPast()) ||
                     (in_array($this->status, ['confirmed', 'processing'], true) && $this->ship_deadline_at?->isPast()))
                ),
            ],
            'timestamps' => [
                'placed_at'           => $this->created_at?->toDateTimeString(),
                'confirmed_at'        => $this->confirmed_at?->toDateTimeString(),
                'processed_at'        => $this->processed_at?->toDateTimeString(),
                'packed_at'           => $this->packed_at?->toDateTimeString(),
                'ready_to_ship_at'    => $this->ready_to_ship_at?->toDateTimeString(),
                'shipped_at'          => $this->shipped_at?->toDateTimeString(),
                'out_for_delivery_at' => $this->out_for_delivery_at?->toDateTimeString(),
                'delivered_at'        => $this->delivered_at?->toDateTimeString(),
                'failed_delivery_at'  => $this->failed_delivery_at?->toDateTimeString(),
                'returned_at'         => $this->returned_at?->toDateTimeString(),
                'cancelled_at'        => $this->cancelled_at?->toDateTimeString(),
                'refunded_at'         => $this->refunded_at?->toDateTimeString(),
                'paid_at'             => $this->paid_at?->toDateTimeString(),
            ],
            'created_at' => $this->created_at?->toDateTimeString(),
            'updated_at' => $this->updated_at?->toDateTimeString(),

            // Relations
            'vendor' => $this->whenLoaded('vendor', fn () => $this->vendor ? [
                'id'        => $this->vendor->id,
                'uuid'      => $this->vendor->uuid,
                'shop_name' => $this->vendor->shop_name,
                'status'    => $this->vendor->status,
            ] : null),

            'warehouse' => $this->whenLoaded('warehouse', fn () => $this->warehouse ? [
                'uuid'             => $this->warehouse->uuid,
                'name'             => $this->warehouse->name,
                'code'             => $this->warehouse->code,
                'city'             => $this->warehouse->city,
                'fulfillment_type' => $this->warehouse->fulfillment_type,
            ] : null),

            'user' => $this->whenLoaded('user', fn () => $this->user ? [
                'id'    => $this->user->id,
                'uuid'  => $this->user->uuid,
                'name'  => $this->user->name,
                'email' => $this->user->email,
                'phone' => $this->user->phone,
            ] : null),

            'items'            => OrderItemResource::collection($this->whenLoaded('items')),
            'packages'         => OrderPackageResource::collection($this->whenLoaded('packages')),

            'payment' => $this->whenLoaded('payment', fn () => $this->payment ? [
                'id'             => $this->payment->id,
                'uuid'           => $this->payment->uuid,
                'gateway'        => $this->payment->gateway,
                'transaction_id' => $this->payment->transaction_id,
                'amount'         => (float) $this->payment->amount,
                'status'         => $this->payment->status,
                'paid_at'        => $this->payment->paid_at?->toDateTimeString(),
            ] : null),

            'status_histories' => OrderStatusHistoryResource::collection($this->whenLoaded('statusHistories')),
            'cancel_requests'  => CancelRequestResource::collection($this->whenLoaded('cancelRequests')),
            'return_requests'  => ReturnRequestResource::collection($this->whenLoaded('returnRequests')),
            'invoice'          => $this->whenLoaded('invoice', fn () => $this->invoice ? new InvoiceResource($this->invoice) : null),
            'shipments'        => $this->whenLoaded('shipments', fn () => $this->shipments->map(fn ($s) => [
                'uuid'                  => $s->uuid,
                'status'                => $s->status,
                'tracking_number'       => $s->tracking_number,
                'carrier_tracking_code' => $s->carrier_tracking_code,
                'tracking_url'          => $s->relationLoaded('courier') && $s->courier
                    ? $s->courier->buildTrackingUrl($s->carrier_tracking_code ?: $s->tracking_number)
                    : null,
                'method'                => $s->method,
                'weight'                => $s->weight !== null ? (float) $s->weight : null,
                'shipping_cost'         => (float) $s->shipping_cost,
                'sender_name'           => $s->sender_name,
                'sender_phone'          => $s->sender_phone,
                'sender_address'        => $s->sender_address,
                'shipped_at'            => $s->shipped_at?->toIso8601String(),
                'delivered_at'          => $s->delivered_at?->toIso8601String(),
                'warehouse'             => $s->relationLoaded('warehouse') && $s->warehouse ? [
                    'uuid' => $s->warehouse->uuid,
                    'name' => $s->warehouse->name,
                    'code' => $s->warehouse->code,
                    'city' => $s->warehouse->city,
                ] : null,
                'courier'               => $s->relationLoaded('courier') && $s->courier ? [
                    'uuid'         => $s->courier->uuid,
                    'name'         => $s->courier->name,
                    'display_name' => $s->courier->display_name,
                    'slug'         => $s->courier->slug,
                ] : null,
                'tracking_histories'    => $s->relationLoaded('trackingHistories')
                    ? $s->trackingHistories->map(fn ($h) => [
                        'status'      => $h->status,
                        'description' => $h->description,
                        'location'    => $h->location,
                        'tracked_at'  => $h->tracked_at?->toIso8601String(),
                    ])->values()
                    : [],
                'created_at'            => $s->created_at?->toIso8601String(),
            ])->values()),
            'group_orders'     => $this->whenLoaded('groupOrders', fn () =>
                OrderResource::collection($this->groupOrders->where('id', '!=', $this->id)->values())
            ),
        ];
    }
}
