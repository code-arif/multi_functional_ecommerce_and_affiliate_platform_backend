<?php

namespace Modules\Shipping\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Orders\Models\Order;
use Modules\Shipping\Models\Courier;
use Modules\Shipping\Models\PickupRequest;
use Modules\Shipping\Models\Shipment;
use Modules\Shipping\Models\ShippingRate;
use Modules\Shipping\Models\ShippingZone;

class ShippingService
{
    public const RATES_CACHE_KEY = 'shipping:active_zones_with_rates';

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

            $shipment = Shipment::create([
                'order_id'              => $order->id,
                'vendor_id'             => $data['vendor_id'] ?? $order->vendor_id ?? null,
                'courier_id'            => $courierId,
                'shipping_rate_id'      => $data['shipping_rate_id'] ?? null,
                'tracking_number'       => $trackingNumber,
                'carrier_tracking_code' => $data['carrier_tracking_code'] ?? null,
                'status'                => $status,
                'method'                => $data['method'] ?? ($order->shipping_method ?? 'standard'),
                'weight'                => $data['weight'] ?? null,
                'shipping_cost'         => $data['shipping_cost'] ?? $order->shipping_charge ?? 0,
                'sender_name'           => $data['sender_name'] ?? null,
                'sender_phone'          => $data['sender_phone'] ?? null,
                'sender_address'        => $data['sender_address'] ?? null,
                'recipient_name'        => $recipientName,
                'recipient_phone'       => $recipientPhone,
                'recipient_address'     => $recipientAddress,
                'notes'                 => $data['notes'] ?? null,
            ]);

            $shipment->addTrackingEntry(
                $status,
                $courierId ? 'Shipment created and assigned to courier.' : 'Shipment created and awaiting courier assignment.'
            );

            $orderUpdates = ['tracking_number' => $trackingNumber];
            if ($courierId && ($courier = Courier::find($courierId))) {
                $orderUpdates['shipping_carrier'] = $courier->display_name ?: $courier->name;
            }
            $order->update($orderUpdates);

            return $shipment->fresh(['courier', 'vendor', 'order:id,uuid,order_number,status,total_amount', 'shippingRate', 'trackingHistories']);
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

            return $shipment->fresh(['courier', 'vendor', 'order:id,uuid,order_number,status,total_amount', 'shippingRate', 'trackingHistories']);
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

            return $shipment->fresh(['courier', 'vendor', 'order:id,uuid,order_number,status,total_amount', 'shippingRate', 'trackingHistories']);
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

    // ─── Pickup Requests ─────────────────────────────────────────

    public function createPickupRequest(int $vendorId, array $data): PickupRequest
    {
        $pickup = PickupRequest::create([
            'vendor_id'        => $vendorId,
            'courier_id'       => Courier::findByUuidOrFail($data['courier_uuid'])->id,
            'status'           => PickupRequest::STATUS_PENDING,
            'pickup_date'      => $data['pickup_date'],
            'pickup_time_from' => $data['pickup_time_from'],
            'pickup_time_to'   => $data['pickup_time_to'],
            'address'          => $data['address'],
            'contact_name'     => $data['contact_name'],
            'contact_phone'    => $data['contact_phone'],
            'notes'            => $data['notes'] ?? null,
            'parcels'          => $data['parcels'] ?? null,
        ]);

        return $pickup->fresh(['courier', 'vendor']);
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
