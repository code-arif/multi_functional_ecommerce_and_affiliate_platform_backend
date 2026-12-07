<?php

namespace Modules\Shipping\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Inventory\Models\Warehouse;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\OrderPackage;
use Modules\Orders\Services\OrderService;
use Modules\Shipping\Models\Courier;
use Modules\Shipping\Models\PickupRequest;
use Modules\Shipping\Models\Shipment;
use Modules\Shipping\Models\ShippingRate;
use Modules\Shipping\Models\ShippingZone;

class ShippingService
{
    public const RATES_CACHE_KEY = 'shipping:active_zones_with_rates';

    /**
     * Prevents Shipment -> Order -> Shipment circular updates inside the same request.
     */
    public static bool $syncingFromOrder = false;

    public static function withoutOrderSync(callable $callback): mixed
    {
        $previous = self::$syncingFromOrder;
        self::$syncingFromOrder = true;

        try {
            return $callback();
        } finally {
            self::$syncingFromOrder = $previous;
        }
    }

    public static function clearRateCache(): void
    {
        Cache::forget(self::RATES_CACHE_KEY);
    }

    // ─── Rate Matching (Cached) ───────────────────────────────────

    /**
     * Find the best applicable shipping rates for a given destination.
     * Uses cached active zones + rates to avoid repeated queries under heavy checkout load.
     */
    public function findRatesForDestination(
        ?string $country = null,
        ?string $state = null,
        ?string $city = null,
        ?float $weight = 0,
        ?int $itemCount = 1,
        ?string $postalCode = null,
        ?float $subtotal = null
    ): Collection {
        $zones = Cache::remember(self::RATES_CACHE_KEY, 3600, function () {
            return ShippingZone::active()
                ->with(['rates' => function ($q) {
                    $q->active()
                        ->whereHas('courier', fn ($cq) => $cq->active())
                        ->with('courier:id,uuid,name,slug,display_name,tracking_url_template');
                }])
                ->get();
        });

        $applicableZones = $zones->filter(
            fn (ShippingZone $zone) => $zone->coversLocation($country, $state, $city, $postalCode)
        );

        if ($applicableZones->isEmpty()) {
            $applicableZones = $zones->filter(
                fn (ShippingZone $zone) => empty($zone->countries) && empty($zone->states) && empty($zone->cities)
            );
        }

        $safeWeight = max(0.0, (float) ($weight ?? 0));
        $safeCount = max(1, (int) ($itemCount ?? 1));

        return $applicableZones
            ->flatMap(fn (ShippingZone $zone) => $zone->rates->map(fn (ShippingRate $rate) => ['zone' => $zone, 'rate' => $rate]))
            ->filter(function (array $entry) use ($safeWeight) {
                /** @var ShippingRate $rate */
                $rate = $entry['rate'];
                return $rate->max_weight === null || $safeWeight <= (float) $rate->max_weight;
            })
            ->map(function (array $entry) use ($safeWeight, $safeCount, $subtotal) {
                /** @var ShippingRate $rate */
                $rate = $entry['rate'];
                /** @var ShippingZone $zone */
                $zone = $entry['zone'];
                $cost = $rate->calculateCost($safeWeight, $safeCount, $subtotal);

                return [
                    'uuid'               => $rate->uuid,
                    'name'               => $rate->name,
                    'method'             => $rate->method,
                    'cost'               => $cost,
                    'base_rate'          => (float) $rate->base_rate,
                    'free_shipping_min'  => $rate->free_shipping_min !== null ? (float) $rate->free_shipping_min : null,
                    'is_free_shipping'   => $subtotal !== null && $rate->isFreeShipping($subtotal),
                    'max_weight'         => $rate->max_weight !== null ? (float) $rate->max_weight : null,
                    'estimated_days'     => $rate->getEstimatedDeliveryText(),
                    'zone'               => [
                        'uuid' => $zone->uuid,
                        'name' => $zone->name,
                    ],
                    'courier'            => $rate->courier ? [
                        'uuid'         => $rate->courier->uuid,
                        'name'         => $rate->courier->name,
                        'display_name' => $rate->courier->display_name,
                        'slug'         => $rate->courier->slug,
                    ] : null,
                ];
            })
            ->sortBy('cost')
            ->values();
    }

    /**
     * Calculate shipping cost for a given rate, weight, item count, and optional subtotal.
     */
    public function calculateCost(int $rateId, float $weight = 0, int $itemCount = 1, ?float $subtotal = null): float
    {
        $rate = ShippingRate::findOrFail($rateId);

        if ($rate->max_weight !== null && $weight > (float) $rate->max_weight) {
            abort(422, "Shipment weight ({$weight}kg) exceeds rate limit of {$rate->max_weight}kg.");
        }

        return $rate->calculateCost($weight, $itemCount, $subtotal);
    }

    // ─── Shipment Lifecycle ──────────────────────────────────────

    /**
     * Create a shipment from an order inside a transaction with tracking history initialization.
     */
    public function createShipmentFromOrder(Order $order, array $data = []): Shipment
    {
        $shippingAddress = is_string($order->shipping_address)
            ? (json_decode($order->shipping_address, true) ?: [])
            : ($order->shipping_address ?? []);

        $recipientName = $data['recipient_name']
            ?? $order->shipping_name
            ?? ($shippingAddress['name'] ?? '');
        $recipientPhone = $data['recipient_phone']
            ?? $order->shipping_phone
            ?? ($shippingAddress['phone'] ?? '');
        $recipientAddress = $data['recipient_address']
            ?? $this->formatOrderAddress($order, $shippingAddress);

        return DB::transaction(function () use ($order, $data, $recipientName, $recipientPhone, $recipientAddress) {
            $courierId = $data['courier_id'] ?? null;
            $status = $courierId ? Shipment::STATUS_PROCESSING : Shipment::STATUS_PENDING;
            $trackingNumber = !empty($data['tracking_number'])
                ? trim((string) $data['tracking_number'])
                : ($order->tracking_number ?: $this->generateTrackingNumber());

            $orderPackage = $this->resolveOrderPackage($order, $data);
            $warehouse = $this->resolveWarehouse($order, $orderPackage, $data);
            $order->loadMissing('vendor');

            $senderName = $data['sender_name']
                ?? $warehouse?->contact_name
                ?? $warehouse?->name
                ?? $order->vendor?->shop_name;
            $senderPhone = $data['sender_phone']
                ?? $warehouse?->contact_phone
                ?? $order->vendor?->phone;
            $senderAddress = $data['sender_address']
                ?? $this->formatWarehouseAddress($warehouse);

            $shipment = Shipment::create([
                'order_id'              => $order->id,
                'order_package_id'      => $orderPackage?->id,
                'vendor_id'             => $data['vendor_id'] ?? $order->vendor_id ?? null,
                'warehouse_id'          => $warehouse?->id,
                'courier_id'            => $courierId,
                'shipping_rate_id'      => $data['shipping_rate_id'] ?? null,
                'tracking_number'       => $trackingNumber,
                'carrier_tracking_code' => $data['carrier_tracking_code'] ?? null,
                'status'                => $status,
                'method'                => $data['method'] ?? ($order->shipping_method ?? 'standard'),
                'weight'                => $data['weight'] ?? $orderPackage?->weight ?? null,
                'shipping_cost'         => $data['shipping_cost'] ?? $order->shipping_charge ?? 0,
                'sender_name'           => $senderName,
                'sender_phone'          => $senderPhone,
                'sender_address'        => $senderAddress,
                'recipient_name'        => $recipientName,
                'recipient_phone'       => $recipientPhone,
                'recipient_address'     => $recipientAddress,
                'notes'                 => $data['notes'] ?? null,
            ]);

            $shipment->addTrackingEntry(
                $status,
                $courierId ? 'Shipment created and assigned to courier.' : 'Shipment created and awaiting courier assignment.',
                $warehouse?->city
            );

            $carrierLabel = $courierId ? (($courier = Courier::find($courierId)) ? ($courier->display_name ?: $courier->name) : null) : null;
            if (empty($data['skip_order_tracking_sync'])) {
                $orderUpdates = ['tracking_number' => $trackingNumber];
                if ($carrierLabel) {
                    $orderUpdates['shipping_carrier'] = $carrierLabel;
                }
                $order->update($orderUpdates);

                if ($orderPackage) {
                    $pkgUpdates = ['tracking_number' => $trackingNumber];
                    if ($carrierLabel) {
                        $pkgUpdates['courier_name'] = $carrierLabel;
                    }
                    if ($courierId && in_array($orderPackage->status, ['pending', 'packed', 'processing'], true)) {
                        $pkgUpdates['status'] = 'ready_to_ship';
                        $pkgUpdates['ready_to_ship_at'] = $orderPackage->ready_to_ship_at ?? now();
                    }
                    $orderPackage->update($pkgUpdates);
                }
            }

            return $shipment->fresh(['courier', 'vendor', 'warehouse', 'orderPackage', 'order:id,uuid,order_number,status,total_amount', 'shippingRate', 'trackingHistories']);
        });
    }

    /**
     * Assign a courier to a shipment with pessimistic lock and tracking audit log.
     */
    public function assignCourier(
        int $shipmentId,
        int $courierId,
        ?string $trackingNumber = null,
        ?string $carrierTrackingCode = null,
        ?float $shippingCost = null
    ): Shipment {
        return DB::transaction(function () use ($shipmentId, $courierId, $trackingNumber, $carrierTrackingCode, $shippingCost) {
            $shipment = Shipment::whereKey($shipmentId)->lockForUpdate()->firstOrFail();
            $courier = Courier::findOrFail($courierId);

            if (in_array($shipment->status, [Shipment::STATUS_DELIVERED, Shipment::STATUS_RETURNED, Shipment::STATUS_CANCELLED], true)) {
                abort(422, "Cannot reassign courier when shipment is '{$shipment->status}'.");
            }

            $resolvedTracking = !empty($trackingNumber)
                ? trim($trackingNumber)
                : ($shipment->tracking_number ?: $this->generateTrackingNumber());

            $nextStatus = $shipment->status === Shipment::STATUS_PENDING
                ? Shipment::STATUS_PROCESSING
                : $shipment->status;

            $updates = [
                'courier_id'            => $courier->id,
                'tracking_number'       => $resolvedTracking,
                'carrier_tracking_code' => $carrierTrackingCode ?? $shipment->carrier_tracking_code,
                'status'                => $nextStatus,
            ];

            if ($shippingCost !== null) {
                $updates['shipping_cost'] = round($shippingCost, 2);
            }

            $shipment->update($updates);

            $label = $courier->display_name ?: $courier->name;
            $shipment->addTrackingEntry($nextStatus, "Assigned to courier: {$label}.");

            if ($shipment->order_id && ($order = Order::find($shipment->order_id))) {
                $order->update([
                    'tracking_number'  => $resolvedTracking,
                    'shipping_carrier' => $label,
                ]);
            }

            if ($shipment->order_package_id && ($package = OrderPackage::find($shipment->order_package_id))) {
                $package->update([
                    'tracking_number' => $resolvedTracking,
                    'courier_name'    => $label,
                ]);
            }

            return $shipment->fresh(['courier', 'vendor', 'warehouse', 'orderPackage', 'order:id,uuid,order_number,status,total_amount', 'shippingRate', 'trackingHistories']);
        });
    }

    /**
     * Update shipment status inside a lock with strict state-machine enforcement.
     */
    public function updateStatus(
        int $shipmentId,
        string $status,
        ?string $description = null,
        ?string $location = null,
        ?string $trackingNumber = null,
        ?string $notes = null
    ): Shipment {
        return DB::transaction(function () use ($shipmentId, $status, $description, $location, $trackingNumber, $notes) {
            $shipment = Shipment::whereKey($shipmentId)->lockForUpdate()->firstOrFail();

            if (!$shipment->canTransitionTo($status)) {
                abort(422, "Invalid shipment transition from '{$shipment->status}' to '{$status}'.");
            }

            // P4.2: a delivery may not be self-declared by the vendor (or a courier
            // scan) when proof of delivery is required — it needs the customer's
            // delivery code or an audited admin override, both recorded on the order.
            if ($status === Shipment::STATUS_DELIVERED && DeliveryProofService::required()) {
                $proof = $shipment->order_id
                    ? Order::whereKey($shipment->order_id)->value('delivery_proof')
                    : null;

                if (! $proof) {
                    abort(422, DeliveryProofService::BLOCKED_MESSAGE);
                }
            }

            $updateData = ['status' => $status];

            if (!empty($trackingNumber)) {
                $updateData['tracking_number'] = trim($trackingNumber);
            }
            if ($notes !== null) {
                $updateData['notes'] = $notes;
            }
            if (in_array($status, [Shipment::STATUS_PICKED_UP, Shipment::STATUS_IN_TRANSIT, Shipment::STATUS_OUT_FOR_DELIVERY], true) && !$shipment->shipped_at) {
                $updateData['shipped_at'] = now();
            }
            if ($status === Shipment::STATUS_DELIVERED && !$shipment->delivered_at) {
                $updateData['delivered_at'] = now();
            }

            $shipment->update($updateData);

            $resolvedDescription = $description ?: $this->getDefaultStatusDescription($status);
            $shipment->addTrackingEntry($status, $resolvedDescription, $location);

            if (! self::$syncingFromOrder) {
                $this->syncParentOrderFromShipment($shipment->fresh(['order', 'orderPackage', 'courier']), $status, $resolvedDescription);
            }

            // Issue the customer delivery code once the parcel is with the rider.
            if ($status === Shipment::STATUS_OUT_FOR_DELIVERY) {
                app(DeliveryProofService::class)->issueOtp($shipment->fresh());
            }

            return $shipment->fresh(['courier', 'vendor', 'warehouse', 'orderPackage', 'order:id,uuid,order_number,status,total_amount', 'shippingRate', 'trackingHistories']);
        });
    }

    /**
     * Batch status transition for high-volume shipping operations (up to 100 per call).
     *
     * @param  array<int, string>  $shipmentUuids
     * @return array{updated_count: int, skipped_count: int, errors: array<int, array{uuid: string, reason: string}>}
     */
    public function bulkUpdateStatus(
        array $shipmentUuids,
        string $status,
        ?string $description = null,
        ?string $location = null
    ): array {
        $shipments = Shipment::whereIn('uuid', $shipmentUuids)->get(['id', 'uuid', 'status']);
        $updated = 0;
        $skipped = 0;
        $errors = [];

        foreach ($shipments as $shipment) {
            if (!$shipment->canTransitionTo($status)) {
                $skipped++;
                $errors[] = [
                    'uuid'   => $shipment->uuid,
                    'reason' => "Cannot transition from '{$shipment->status}' to '{$status}'.",
                ];
                continue;
            }

            $this->updateStatus($shipment->id, $status, $description, $location);
            $updated++;
        }

        return [
            'updated_count' => $updated,
            'skipped_count' => $skipped,
            'errors'        => $errors,
        ];
    }

    public function updateTracking(int $shipmentId, string $trackingNumber, ?string $carrierCode = null): Shipment
    {
        $shipment = Shipment::findOrFail($shipmentId);
        $shipment->update([
            'tracking_number'       => $trackingNumber,
            'carrier_tracking_code' => $carrierCode ?? $trackingNumber,
        ]);

        return $shipment->fresh();
    }

    public function getTrackingHistory(int $shipmentId): Collection
    {
        return Shipment::findOrFail($shipmentId)
            ->trackingHistories()
            ->latestFirst()
            ->get();
    }

    public function findByTrackingNumber(string $trackingNumber): ?Shipment
    {
        $needle = trim($trackingNumber);
        if ($needle === '') {
            return null;
        }

        return Shipment::where('tracking_number', $needle)
            ->orWhere('carrier_tracking_code', $needle)
            ->with(['trackingHistories' => fn ($q) => $q->latestFirst(), 'courier', 'order:id,uuid,order_number'])
            ->first();
    }

    /**
     * Single-pass SLA & throughput summary engineered for millions of shipments and pickups.
     * Supports platform-wide ($vendorId = null) or vendor-scoped aggregation.
     *
     * @return array<string, mixed>
     */
    public function getAdminSummary(?int $vendorId = null): array
    {
        $overdueCutoff = now()->subHours(48);

        $shipmentAgg = DB::table('shipments')
            ->whereNull('deleted_at')
            ->when($vendorId !== null, fn ($q) => $q->where('vendor_id', $vendorId))
            ->selectRaw("
                COUNT(*) as total_shipments,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_count,
                SUM(CASE WHEN status IN ('processing', 'picked_up') THEN 1 ELSE 0 END) as processing_count,
                SUM(CASE WHEN status IN ('in_transit', 'out_for_delivery') THEN 1 ELSE 0 END) as in_transit_count,
                SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END) as delivered_count,
                SUM(CASE WHEN status IN ('failed', 'returned', 'cancelled') THEN 1 ELSE 0 END) as exception_count,
                SUM(CASE WHEN status IN ('pending', 'processing') AND created_at < ? THEN 1 ELSE 0 END) as overdue_48h_count,
                COALESCE(SUM(shipping_cost), 0) as total_shipping_revenue
            ", [$overdueCutoff])
            ->first();

        $pickupAgg = DB::table('pickup_requests')
            ->whereNull('deleted_at')
            ->when($vendorId !== null, fn ($q) => $q->where('vendor_id', $vendorId))
            ->selectRaw("
                COUNT(*) as total_pickups,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_pickups,
                SUM(CASE WHEN status = 'scheduled' THEN 1 ELSE 0 END) as scheduled_pickups,
                SUM(CASE WHEN status = 'picked_up' THEN 1 ELSE 0 END) as completed_pickups
            ")
            ->first();

        $totalShipments = (int) ($shipmentAgg->total_shipments ?? 0);
        $deliveredCount = (int) ($shipmentAgg->delivered_count ?? 0);

        return [
            'total_shipments'        => $totalShipments,
            'pending_count'          => (int) ($shipmentAgg->pending_count ?? 0),
            'processing_count'       => (int) ($shipmentAgg->processing_count ?? 0),
            'in_transit_count'       => (int) ($shipmentAgg->in_transit_count ?? 0),
            'delivered_count'        => $deliveredCount,
            'exception_count'        => (int) ($shipmentAgg->exception_count ?? 0),
            'overdue_48h_count'      => (int) ($shipmentAgg->overdue_48h_count ?? 0),
            'delivery_success_pct'   => $totalShipments > 0 ? round(($deliveredCount / $totalShipments) * 100, 1) : 0.0,
            'total_shipping_revenue' => round((float) ($shipmentAgg->total_shipping_revenue ?? 0), 2),
            'total_pickups'          => (int) ($pickupAgg->total_pickups ?? 0),
            'pending_pickups'        => (int) ($pickupAgg->pending_pickups ?? 0),
            'scheduled_pickups'      => (int) ($pickupAgg->scheduled_pickups ?? 0),
            'completed_pickups'      => (int) ($pickupAgg->completed_pickups ?? 0),
            'active_couriers'        => Courier::active()->count(),
            'active_zones'           => ShippingZone::active()->count(),
            'active_rates'           => ShippingRate::active()->count(),
        ];
    }

    // ─── Unified Order Dispatch & Pickup Requests ───────────────

    /**
     * One-step Daraz-style Dispatch:
     * Pack/assign warehouse & package(s), create/update courier Shipment(s),
     * advance Order to Ready to Ship, and optionally schedule a courier PickupRequest.
     *
     * @return array{order: Order, shipment: Shipment, shipments: Collection, pickup: ?PickupRequest}
     */
    public function dispatchOrder(
        Order $order,
        array $data,
        ?User $actor = null,
        string $actorType = 'vendor'
    ): array {
        return DB::transaction(function () use ($order, $data, $actor, $actorType) {
            $lockedOrder = Order::whereKey($order->id)
                ->with(['items.warehouse', 'packages', 'shipments', 'vendor'])
                ->lockForUpdate()
                ->firstOrFail();

            $courier = null;
            if (! empty($data['courier_uuid'])) {
                $courier = Courier::findByUuidOrFail($data['courier_uuid']);
            } elseif (! empty($data['courier_id'])) {
                $courier = Courier::findOrFail($data['courier_id']);
            }

            $warehouse = $this->resolveWarehouse($lockedOrder, null, $data);
            $carrierName = $courier ? ($courier->display_name ?: $courier->name) : ($data['shipping_carrier'] ?? $lockedOrder->shipping_carrier);
            $trackingNumber = ! empty($data['tracking_number'])
                ? trim((string) $data['tracking_number'])
                : ($lockedOrder->tracking_number ?: $this->generateTrackingNumber());

            /** @var OrderService $orderService */
            $orderService = app(OrderService::class);

            OrderService::withoutShipmentSync(function () use (&$lockedOrder, $data, $warehouse, $carrierName, $trackingNumber, $actor, $actorType, $orderService) {
                if ($lockedOrder->status === OrderStatus::Pending->value) {
                    $lockedOrder = $orderService->updateStatus(
                        $lockedOrder,
                        OrderStatus::Confirmed->value,
                        'Auto-confirmed on courier dispatch',
                        $actor,
                        $actorType
                    );
                }

                if (in_array($lockedOrder->status, [OrderStatus::Confirmed->value, OrderStatus::Processing->value], true)) {
                    $packPayload = [
                        'mark_ready_to_ship' => true,
                        'shipping_carrier'   => $carrierName,
                        'tracking_number'    => $trackingNumber,
                        'weight'             => $data['weight'] ?? null,
                        'note'               => $data['notes'] ?? $data['note'] ?? null,
                    ];

                    if ($warehouse && $lockedOrder->packages()->count() === 0) {
                        $packPayload['packages'] = [[
                            'warehouse_uuid'  => $warehouse->uuid,
                            'courier_name'    => $carrierName,
                            'tracking_number' => $trackingNumber,
                            'weight'          => $data['weight'] ?? null,
                            'notes'           => $data['notes'] ?? null,
                        ]];
                    }

                    $lockedOrder = $orderService->packOrder($lockedOrder, $packPayload, $actor, $actorType);
                } elseif ($lockedOrder->status === OrderStatus::ReadyToShip->value) {
                    $lockedOrder->update([
                        'tracking_number'  => $trackingNumber,
                        'shipping_carrier' => $carrierName ?: $lockedOrder->shipping_carrier,
                        'warehouse_id'     => $warehouse?->id ?? $lockedOrder->warehouse_id,
                    ]);
                } else {
                    abort(422, "Order #{$lockedOrder->order_number} cannot be dispatched from status '{$lockedOrder->status}'.");
                }
            });

            $lockedOrder->load(['packages.warehouse', 'shipments']);
            $packages = $lockedOrder->packages;
            $createdShipments = collect();

            if ($packages->isEmpty()) {
                $existing = $lockedOrder->shipments()->whereNull('order_package_id')->first();
                if ($existing && $courier) {
                    $createdShipments->push(
                        $this->assignCourier(
                            $existing->id,
                            $courier->id,
                            $trackingNumber,
                            $data['carrier_tracking_code'] ?? null,
                            isset($data['shipping_cost']) ? (float) $data['shipping_cost'] : null
                        )
                    );
                } else {
                    $createdShipments->push($existing ?: $this->createShipmentFromOrder($lockedOrder, [
                        'vendor_id'             => $lockedOrder->vendor_id,
                        'warehouse_id'          => $warehouse?->id,
                        'courier_id'            => $courier?->id,
                        'tracking_number'       => $trackingNumber,
                        'carrier_tracking_code' => $data['carrier_tracking_code'] ?? null,
                        'method'                => $data['method'] ?? ($lockedOrder->shipping_method ?? 'standard'),
                        'weight'                => $data['weight'] ?? null,
                        'shipping_cost'         => $data['shipping_cost'] ?? $lockedOrder->shipping_charge ?? 0,
                        'notes'                 => $data['notes'] ?? null,
                    ]));
                }
            } else {
                foreach ($packages as $index => $pkg) {
                    $pkgTracking = $index === 0 ? $trackingNumber : ($pkg->tracking_number ?: $this->generateTrackingNumber());
                    $existing = Shipment::where('order_package_id', $pkg->id)->first();

                    if ($existing) {
                        if ($courier) {
                            $createdShipments->push($this->assignCourier(
                                $existing->id,
                                $courier->id,
                                $pkgTracking,
                                $data['carrier_tracking_code'] ?? null,
                                isset($data['shipping_cost']) ? (float) $data['shipping_cost'] : null
                            ));
                        } else {
                            $createdShipments->push($existing->fresh(['courier', 'vendor', 'warehouse', 'orderPackage', 'trackingHistories']));
                        }
                    } else {
                        $createdShipments->push($this->createShipmentFromOrder($lockedOrder, [
                            'order_package_id'      => $pkg->id,
                            'vendor_id'             => $lockedOrder->vendor_id,
                            'warehouse_id'          => $warehouse?->id ?? $pkg->warehouse_id,
                            'courier_id'            => $courier?->id,
                            'tracking_number'       => $pkgTracking,
                            'carrier_tracking_code' => $data['carrier_tracking_code'] ?? null,
                            'method'                => $data['method'] ?? ($lockedOrder->shipping_method ?? 'standard'),
                            'weight'                => $data['weight'] ?? $pkg->weight,
                            'shipping_cost'         => $index === 0 ? ($data['shipping_cost'] ?? $lockedOrder->shipping_charge ?? 0) : 0,
                            'notes'                 => $data['notes'] ?? null,
                        ]));
                    }
                }
            }

            $pickup = null;
            if (! empty($data['schedule_pickup']) && $courier && $lockedOrder->vendor_id) {
                $pickup = $this->createPickupRequest((int) $lockedOrder->vendor_id, [
                    'courier_uuid'     => $courier->uuid,
                    'warehouse_uuid'   => $warehouse?->uuid,
                    'pickup_date'      => $data['pickup_date'] ?? now()->toDateString(),
                    'pickup_time_from' => $data['pickup_time_from'] ?? '10:00',
                    'pickup_time_to'   => $data['pickup_time_to'] ?? '17:00',
                    'address'          => $data['pickup_address'] ?? null,
                    'contact_name'     => $data['pickup_contact_name'] ?? null,
                    'contact_phone'    => $data['pickup_contact_phone'] ?? null,
                    'notes'            => $data['pickup_notes'] ?? "Pickup for Order #{$lockedOrder->order_number}",
                    'order_uuids'      => [$lockedOrder->uuid],
                ]);
            }

            $freshOrder = $lockedOrder->fresh()->load([
                'user',
                'vendor',
                'warehouse',
                'items.warehouse',
                'packages.warehouse',
                'packages.items',
                'shipments.courier',
                'shipments.warehouse',
                'shipments.trackingHistories',
                'statusHistories',
                'payment',
                'cancelRequests',
                'invoice',
            ]);

            return [
                'order'     => $freshOrder,
                'shipment'  => $createdShipments->first(),
                'shipments' => $createdShipments,
                'pickup'    => $pickup,
            ];
        });
    }

    public function createPickupRequest(int $vendorId, array $data): PickupRequest
    {
        return DB::transaction(function () use ($vendorId, $data) {
            $warehouse = null;
            if (! empty($data['warehouse_uuid'])) {
                $warehouse = Warehouse::where('uuid', $data['warehouse_uuid'])
                    ->where(fn ($q) => $q->where('vendor_id', $vendorId)->orWhereNull('vendor_id'))
                    ->firstOrFail();
            } elseif (! empty($data['warehouse_id'])) {
                $warehouse = Warehouse::find($data['warehouse_id']);
            }

            $address = ! empty($data['address']) ? trim((string) $data['address']) : $this->formatWarehouseAddress($warehouse);
            $contactName = ! empty($data['contact_name']) ? trim((string) $data['contact_name']) : ($warehouse?->contact_name ?? 'Warehouse Dispatch');
            $contactPhone = ! empty($data['contact_phone']) ? trim((string) $data['contact_phone']) : ($warehouse?->contact_phone ?? '');

            $orderUuids = array_values(array_filter($data['order_uuids'] ?? []));
            $orders = ! empty($orderUuids)
                ? Order::with(['items', 'packages'])->where('vendor_id', $vendorId)->whereIn('uuid', $orderUuids)->get()
                : collect();

            $parcels = $data['parcels'] ?? null;
            if (empty($parcels) && $orders->isNotEmpty()) {
                $parcels = $orders->map(fn (Order $o) => [
                    'order_uuid'   => $o->uuid,
                    'order_number' => $o->order_number,
                    'quantity'     => (int) $o->items->sum('quantity'),
                    'weight'       => (float) ($o->packages->sum('weight') ?: 0),
                ])->values()->all();
            }

            $pickup = PickupRequest::create([
                'vendor_id'        => $vendorId,
                'warehouse_id'     => $warehouse?->id,
                'courier_id'       => Courier::findByUuidOrFail($data['courier_uuid'])->id,
                'status'           => PickupRequest::STATUS_PENDING,
                'pickup_date'      => $data['pickup_date'],
                'pickup_time_from' => $data['pickup_time_from'],
                'pickup_time_to'   => $data['pickup_time_to'],
                'address'          => $address ?: 'Vendor Storefront Address',
                'contact_name'     => $contactName,
                'contact_phone'    => $contactPhone,
                'notes'            => $data['notes'] ?? null,
                'parcels'          => $parcels,
            ]);

            if ($orders->isNotEmpty()) {
                $attachData = [];
                foreach ($orders as $o) {
                    $attachData[$o->id] = [
                        'order_package_id' => $o->packages->first()?->id,
                    ];
                }
                $pickup->orders()->syncWithoutDetaching($attachData);
            }

            return $pickup->fresh(['courier', 'vendor', 'warehouse', 'orders']);
        });
    }

    /**
     * Mark pickup request as collected and advance attached pending/processing shipments to picked_up.
     */
    public function markPickupCollected(PickupRequest $pickup): PickupRequest
    {
        return DB::transaction(function () use ($pickup) {
            $pickup->update([
                'status'       => PickupRequest::STATUS_PICKED_UP,
                'scheduled_at' => $pickup->scheduled_at ?? now(),
                'picked_up_at' => now(),
            ]);

            $orderIds = $pickup->orders()->pluck('orders.id');
            if ($orderIds->isNotEmpty()) {
                $shipments = Shipment::whereIn('order_id', $orderIds)
                    ->whereIn('status', [Shipment::STATUS_PENDING, Shipment::STATUS_PROCESSING])
                    ->get();

                foreach ($shipments as $shipment) {
                    $this->updateStatus(
                        $shipment->id,
                        Shipment::STATUS_PICKED_UP,
                        "Collected under pickup {$pickup->reference_code}."
                    );
                }
            }

            return $pickup->fresh(['courier', 'vendor', 'warehouse', 'orders']);
        });
    }

    private function syncParentOrderFromShipment(?Shipment $shipment, string $shipmentStatus, string $description): void
    {
        if (! $shipment || ! $shipment->order) {
            return;
        }

        $order = $shipment->order;

        // Sync linked OrderPackage status & timestamps if attached
        if ($shipment->orderPackage) {
            $pkg = $shipment->orderPackage;
            $pkgUpdates = [];
            if (in_array($shipmentStatus, [Shipment::STATUS_PICKED_UP, Shipment::STATUS_IN_TRANSIT], true)) {
                $pkgUpdates['status'] = 'shipped';
                $pkgUpdates['shipped_at'] = $pkg->shipped_at ?? now();
            } elseif ($shipmentStatus === Shipment::STATUS_DELIVERED) {
                $pkgUpdates['status'] = 'delivered';
                $pkgUpdates['delivered_at'] = $pkg->delivered_at ?? now();
            } elseif ($shipmentStatus === Shipment::STATUS_OUT_FOR_DELIVERY) {
                $pkgUpdates['status'] = 'out_for_delivery';
            } elseif ($shipmentStatus === Shipment::STATUS_FAILED) {
                $pkgUpdates['status'] = 'failed_delivery';
            } elseif ($shipmentStatus === Shipment::STATUS_RETURNED) {
                $pkgUpdates['status'] = 'returned';
            }
            if (! empty($pkgUpdates)) {
                $pkg->update($pkgUpdates);
            }
        }

        $targetOrderStatus = match ($shipmentStatus) {
            Shipment::STATUS_PICKED_UP,
            Shipment::STATUS_IN_TRANSIT       => OrderStatus::Shipped,
            Shipment::STATUS_OUT_FOR_DELIVERY => OrderStatus::OutForDelivery,
            Shipment::STATUS_DELIVERED        => OrderStatus::Delivered,
            Shipment::STATUS_FAILED           => OrderStatus::FailedDelivery,
            Shipment::STATUS_RETURNED         => OrderStatus::Returned,
            Shipment::STATUS_CANCELLED        => OrderStatus::fromValue($order->status)?->isCancelable() ? OrderStatus::Cancelled : null,
            default                           => null,
        };

        if (! $targetOrderStatus || $order->status === $targetOrderStatus->value) {
            return;
        }

        /** @var OrderService $orderService */
        $orderService = app(OrderService::class);
        $current = OrderStatus::fromValue($order->status);

        try {
            OrderService::withoutShipmentSync(function () use ($order, $current, $targetOrderStatus, $description, $shipment, $orderService) {
                // Bridge intermediate states cleanly when courier scans straight to picked_up/shipped or delivered
                if ($current === OrderStatus::Pending && in_array($targetOrderStatus, [OrderStatus::Shipped, OrderStatus::OutForDelivery, OrderStatus::Delivered], true)) {
                    $order = $orderService->updateStatus($order, OrderStatus::Confirmed->value, 'Auto-confirmed via shipment update', null, 'courier', false);
                    $current = OrderStatus::Confirmed;
                }

                if (in_array($current, [OrderStatus::Confirmed, OrderStatus::Processing], true) && in_array($targetOrderStatus, [OrderStatus::Shipped, OrderStatus::OutForDelivery, OrderStatus::Delivered], true)) {
                    $order = $orderService->updateStatus($order, OrderStatus::ReadyToShip->value, 'Auto-ready via shipment scan', null, 'courier', false);
                    $current = OrderStatus::ReadyToShip;
                }

                if ($current === OrderStatus::ReadyToShip && in_array($targetOrderStatus, [OrderStatus::OutForDelivery, OrderStatus::Delivered], true)) {
                    $order = $orderService->updateStatus($order, OrderStatus::Shipped->value, "Tracking #{$shipment->tracking_number} dispatched", null, 'courier', true);
                    $current = OrderStatus::Shipped;
                }

                if ($current && $current->canTransitionTo($targetOrderStatus)) {
                    $orderService->updateStatus(
                        $order,
                        $targetOrderStatus->value,
                        $description,
                        null,
                        'courier',
                        true
                    );
                }
            });
        } catch (\Throwable $e) {
            Log::channel('orders')->warning('Failed to sync order status from shipment', [
                'shipment_id'     => $shipment->id,
                'order_id'        => $order->id,
                'shipment_status' => $shipmentStatus,
                'error'           => $e->getMessage(),
            ]);
        }
    }

    private function resolveOrderPackage(Order $order, array $data): ?OrderPackage
    {
        if (! empty($data['order_package_id'])) {
            return OrderPackage::where('order_id', $order->id)->where('id', $data['order_package_id'])->first();
        }
        if (! empty($data['order_package_uuid'])) {
            return OrderPackage::where('order_id', $order->id)->where('uuid', $data['order_package_uuid'])->first();
        }

        return $order->packages()->latest('id')->first();
    }

    private function resolveWarehouse(Order $order, ?OrderPackage $package, array $data): ?Warehouse
    {
        if (! empty($data['warehouse_id'])) {
            return Warehouse::find($data['warehouse_id']);
        }
        if (! empty($data['warehouse_uuid'])) {
            return Warehouse::where('uuid', $data['warehouse_uuid'])->first();
        }

        $whId = $package?->warehouse_id
            ?? $order->warehouse_id
            ?? $order->items()->whereNotNull('warehouse_id')->value('warehouse_id');

        return $whId ? Warehouse::find($whId) : null;
    }

    private function formatWarehouseAddress(?Warehouse $warehouse): ?string
    {
        if (! $warehouse) {
            return null;
        }

        $parts = array_filter([
            $warehouse->address_line_1,
            $warehouse->address_line_2,
            $warehouse->city,
            $warehouse->state,
            $warehouse->postal_code,
            $warehouse->country,
        ]);

        return ! empty($parts) ? implode(', ', $parts) : $warehouse->name;
    }

    private function generateTrackingNumber(): string
    {
        return 'TRK-' . now()->format('Ymd') . '-' . strtoupper(Str::random(6));
    }

    private function formatOrderAddress(Order $order, array $shippingAddress): string
    {
        $parts = array_filter([
            $order->shipping_address_line1 ?? ($shippingAddress['address'] ?? $shippingAddress['line1'] ?? null),
            $order->shipping_address_line2 ?? ($shippingAddress['line2'] ?? null),
            $order->shipping_city ?? ($shippingAddress['city'] ?? null),
            $order->shipping_state ?? ($shippingAddress['state'] ?? null),
            $order->shipping_postal_code ?? ($shippingAddress['postal_code'] ?? null),
            $order->shipping_country ?? ($shippingAddress['country'] ?? null),
        ]);

        return !empty($parts)
            ? implode(', ', $parts)
            : (is_string($order->shipping_address) ? $order->shipping_address : '');
    }

    private function getDefaultStatusDescription(string $status): string
    {
        return match ($status) {
            Shipment::STATUS_PENDING          => 'Shipment created and pending processing.',
            Shipment::STATUS_PROCESSING       => 'Shipment is being prepared.',
            Shipment::STATUS_PICKED_UP        => 'Package has been picked up by the courier.',
            Shipment::STATUS_IN_TRANSIT       => 'Shipment is in transit to destination.',
            Shipment::STATUS_OUT_FOR_DELIVERY => 'Package is out for delivery.',
            Shipment::STATUS_DELIVERED        => 'Package has been delivered successfully.',
            Shipment::STATUS_FAILED           => 'Delivery attempt failed.',
            Shipment::STATUS_RETURNED         => 'Package has been returned to sender.',
            Shipment::STATUS_CANCELLED        => 'Shipment has been cancelled.',
            default                           => "Status updated to: {$status}",
        };
    }
}
