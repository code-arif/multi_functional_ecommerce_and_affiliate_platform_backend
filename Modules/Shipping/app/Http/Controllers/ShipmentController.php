<?php

namespace Modules\Shipping\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Orders\Models\Order;
use Modules\Shipping\Http\Requests\AssignCourierRequest;
use Modules\Shipping\Http\Requests\ConfirmDeliveryRequest;
use Modules\Shipping\Http\Requests\OverrideDeliveryRequest;
use Modules\Shipping\Http\Requests\StoreShipmentRequest;
use Modules\Shipping\Http\Requests\UpdateShipmentStatusRequest;
use Modules\Shipping\Transformers\ShipmentResource;
use Modules\Shipping\Transformers\TrackingHistoryResource;
use Modules\Shipping\Models\Courier;
use Modules\Shipping\Models\Shipment;
use Modules\Shipping\Models\ShippingRate;
use Modules\Shipping\Services\DeliveryProofService;
use Modules\Shipping\Services\ShipmentDocumentService;
use Modules\Shipping\Services\ShippingService;
use Modules\Vendor\Models\Vendor;

class ShipmentController
{
    use ApiResponse;

    public function __construct(private readonly ShippingService $shippingService) {}

    /**
     * GET /api/v1/admin/shipping/summary
     * Aggregated shipping KPI metrics designed for millions of shipment records.
     */
    public function summary(): JsonResponse
    {
        return $this->successResponse(
            $this->shippingService->getAdminSummary(),
            'Shipping summary retrieved successfully.'
        );
    }

    /**
     * GET /api/v1/admin/shipping/shipments
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 20), 1), 100);
        $search = trim((string) ($request->input('search') ?: $request->input('tracking', '')));

        $shipments = Shipment::query()
            ->with([
                'courier:id,uuid,name,display_name,slug,tracking_url_template',
                'vendor:id,uuid,shop_name,slug',
                'warehouse:id,uuid,name,code,city,fulfillment_type',
                'orderPackage:id,uuid,package_number,status',
                'order:id,uuid,order_number,status,total_amount',
                'shippingRate:id,uuid,name,method',
            ])
            ->when($request->status && $request->status !== 'all', fn ($q) => $q->byStatus($request->status))
            ->when($request->boolean('overdue_48h'), fn ($q) =>
                $q->whereIn('status', [Shipment::STATUS_PENDING, Shipment::STATUS_PROCESSING])
                    ->where('created_at', '<', now()->subHours(48))
            )
            ->when($request->order_uuid, fn ($q, $v) =>
                $q->where('order_id', Order::findByUuid($v)?->id ?? 0)
            )
            ->when($request->vendor_uuid, fn ($q, $v) =>
                $q->where('vendor_id', Vendor::findByUuid($v)?->id ?? 0)
            )
            ->when($request->courier_uuid, fn ($q, $v) =>
                $q->where('courier_id', Courier::findByUuid($v)?->id ?? 0)
            )
            ->when($search !== '', function ($q) use ($search) {
                $prefix = "{$search}%";
                $q->where(function ($sub) use ($prefix, $search) {
                    $sub->where('tracking_number', 'like', $prefix)
                        ->orWhere('carrier_tracking_code', 'like', $prefix)
                        ->orWhere('recipient_phone', 'like', $prefix)
                        ->orWhere('recipient_name', 'like', "%{$search}%")
                        ->orWhereHas('order', fn ($oq) => $oq->where('order_number', 'like', $prefix));
                });
            })
            ->latest('created_at')
            ->paginate($perPage);

        return $this->paginatedResponse(ShipmentResource::collection($shipments));
    }

    /**
     * POST /api/v1/admin/shipping/shipments
     * Create a shipment record directly from an existing order.
     */
    public function store(StoreShipmentRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $order = Order::findByUuidOrFail($validated['order_uuid']);

        $payload = [
            'vendor_id'             => !empty($validated['vendor_uuid'])
                ? Vendor::findByUuidOrFail($validated['vendor_uuid'])->id
                : $order->vendor_id,
            'warehouse_uuid'        => $validated['warehouse_uuid'] ?? null,
            'order_package_uuid'    => $validated['order_package_uuid'] ?? null,
            'courier_id'            => !empty($validated['courier_uuid'])
                ? Courier::findByUuidOrFail($validated['courier_uuid'])->id
                : null,
            'shipping_rate_id'      => !empty($validated['shipping_rate_uuid'])
                ? ShippingRate::findByUuidOrFail($validated['shipping_rate_uuid'])->id
                : null,
            'tracking_number'       => $validated['tracking_number'] ?? null,
            'carrier_tracking_code' => $validated['carrier_tracking_code'] ?? null,
            'method'                => $validated['method'] ?? $order->shipping_method ?? 'standard',
            'weight'                => $validated['weight'] ?? null,
            'shipping_cost'         => $validated['shipping_cost'] ?? $order->shipping_charge ?? 0,
            'sender_name'           => $validated['sender_name'] ?? null,
            'sender_phone'          => $validated['sender_phone'] ?? null,
            'sender_address'        => $validated['sender_address'] ?? null,
            'notes'                 => $validated['notes'] ?? null,
        ];

        $shipment = $this->shippingService->createShipmentFromOrder($order, $payload);

        return $this->createdResponse(new ShipmentResource($shipment), 'Shipment created successfully.');
    }

    /**
     * POST /api/v1/admin/shipping/shipments/bulk-status
     */
    public function bulkStatus(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'shipment_uuids'   => 'required|array|min:1|max:100',
            'shipment_uuids.*' => 'required|uuid|exists:shipments,uuid',
            'status'           => 'required|string|max:50|in:pending,processing,picked_up,in_transit,out_for_delivery,delivered,failed,returned,cancelled',
            'location'         => 'nullable|string|max:255',
            'description'      => 'nullable|string|max:1000',
        ]);

        $report = $this->shippingService->bulkUpdateStatus(
            $validated['shipment_uuids'],
            $validated['status'],
            $validated['description'] ?? null,
            $validated['location'] ?? null
        );

        return $this->successResponse($report, 'Bulk shipment status update processed.');
    }

    /**
     * GET /api/v1/vendor/shipping/summary
     */
    public function vendorSummary(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (!$vendor) {
            return $this->forbiddenResponse('You are not a vendor.');
        }

        return $this->successResponse(
            $this->shippingService->getAdminSummary($vendor->id),
            'Vendor shipping summary retrieved successfully.'
        );
    }

    public function vendorIndex(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;

        if (!$vendor) {
            return $this->forbiddenResponse('You are not a vendor.');
        }

        $perPage = min(max((int) $request->integer('per_page', 20), 1), 100);
        $search = trim((string) ($request->input('search') ?: $request->input('tracking', '')));

        $shipments = Shipment::with([
                'courier:id,uuid,name,display_name,slug,tracking_url_template',
                'vendor:id,uuid,shop_name,slug',
                'warehouse:id,uuid,name,code,city,fulfillment_type',
                'orderPackage:id,uuid,package_number,status',
                'order:id,uuid,order_number,status,total_amount',
                'shippingRate:id,uuid,name,method',
            ])
            ->where('vendor_id', $vendor->id)
            ->when($request->status && $request->status !== 'all', fn ($q) => $q->byStatus($request->status))
            ->when($request->order_uuid, fn ($q, $v) => $q->where('order_id', Order::findByUuid($v)?->id ?? 0))
            ->when($request->courier_uuid, fn ($q, $v) => $q->where('courier_id', Courier::findByUuid($v)?->id ?? 0))
            ->when($search !== '', function ($q) use ($search) {
                $prefix = "{$search}%";
                $q->where(function ($sub) use ($prefix, $search) {
                    $sub->where('tracking_number', 'like', $prefix)
                        ->orWhere('carrier_tracking_code', 'like', $prefix)
                        ->orWhere('recipient_phone', 'like', $prefix)
                        ->orWhere('recipient_name', 'like', "%{$search}%")
                        ->orWhereHas('order', fn ($oq) => $oq->where('order_number', 'like', $prefix));
                });
            })
            ->latest('created_at')
            ->paginate($perPage);

        return $this->paginatedResponse(ShipmentResource::collection($shipments));
    }

    /**
     * POST /api/v1/vendor/shipping/shipments
     * Create a shipment for one of this vendor's orders.
     */
    public function vendorStore(StoreShipmentRequest $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (!$vendor) {
            return $this->forbiddenResponse('You are not a vendor.');
        }

        $validated = $request->validated();
        $order = Order::findByUuidOrFail($validated['order_uuid']);

        if ((int) $order->vendor_id !== (int) $vendor->id) {
            return $this->forbiddenResponse('You do not own this order.');
        }

        $payload = [
            'vendor_id'             => $vendor->id,
            'warehouse_uuid'        => $validated['warehouse_uuid'] ?? null,
            'order_package_uuid'    => $validated['order_package_uuid'] ?? null,
            'courier_id'            => !empty($validated['courier_uuid'])
                ? Courier::findByUuidOrFail($validated['courier_uuid'])->id
                : null,
            'shipping_rate_id'      => !empty($validated['shipping_rate_uuid'])
                ? ShippingRate::findByUuidOrFail($validated['shipping_rate_uuid'])->id
                : null,
            'tracking_number'       => $validated['tracking_number'] ?? null,
            'carrier_tracking_code' => $validated['carrier_tracking_code'] ?? null,
            'method'                => $validated['method'] ?? $order->shipping_method ?? 'standard',
            'weight'                => $validated['weight'] ?? null,
            'shipping_cost'         => $validated['shipping_cost'] ?? $order->shipping_charge ?? 0,
            'sender_name'           => $validated['sender_name'] ?? null,
            'sender_phone'          => $validated['sender_phone'] ?? null,
            'sender_address'        => $validated['sender_address'] ?? null,
            'notes'                 => $validated['notes'] ?? null,
        ];

        $shipment = $this->shippingService->createShipmentFromOrder($order, $payload);

        return $this->createdResponse(new ShipmentResource($shipment), 'Shipment created successfully.');
    }

    /**
     * POST /api/v1/vendor/shipping/shipments/{shipment}/assign-courier
     */
    public function vendorAssignCourier(AssignCourierRequest $request, Shipment $shipment): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (!$vendor || (int) $shipment->vendor_id !== (int) $vendor->id) {
            return $this->forbiddenResponse();
        }

        $courier = Courier::findByUuidOrFail($request->validated('courier_uuid'));

        $updated = $this->shippingService->assignCourier(
            $shipment->id,
            $courier->id,
            $request->validated('tracking_number'),
            $request->validated('carrier_tracking_code'),
            $request->filled('shipping_cost') ? (float) $request->validated('shipping_cost') : null
        );

        return $this->successResponse(new ShipmentResource($updated), 'Courier assigned.');
    }

    public function vendorShow(Shipment $shipment, Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;

        if (!$vendor || (int) $shipment->vendor_id !== (int) $vendor->id) {
            return $this->forbiddenResponse();
        }

        $shipment->load([
            'courier',
            'vendor:id,uuid,shop_name,slug',
            'warehouse:id,uuid,name,code,city,fulfillment_type',
            'orderPackage:id,uuid,package_number,status',
            'order:id,uuid,order_number,status,total_amount',
            'shippingRate:id,uuid,name,method',
            'trackingHistories' => fn ($q) => $q->latestFirst(),
        ]);

        return $this->successResponse(new ShipmentResource($shipment));
    }

    public function vendorUpdateStatus(UpdateShipmentStatusRequest $request, Shipment $shipment): JsonResponse
    {
        $vendor = $request->user()->vendor;

        if (!$vendor || $shipment->vendor_id !== $vendor->id) {
            return $this->forbiddenResponse();
        }

        $shipment = $this->shippingService->updateStatus(
            $shipment->id,
            $request->validated('status'),
            $request->validated('description'),
            $request->validated('location'),
            $request->validated('tracking_number'),
            $request->validated('notes')
        );

        return $this->successResponse(new ShipmentResource($shipment), 'Shipment status updated.');
    }

    public function vendorTracking(Shipment $shipment, Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;

        if (!$vendor || $shipment->vendor_id !== $vendor->id) {
            return $this->forbiddenResponse();
        }

        $history = $this->shippingService->getTrackingHistory($shipment->id);
        return $this->successResponse(TrackingHistoryResource::collection($history));
    }

    public function show(Shipment $shipment): JsonResponse
    {
        $shipment->load([
            'courier',
            'vendor:id,uuid,shop_name,slug',
            'warehouse:id,uuid,name,code,city,fulfillment_type',
            'orderPackage:id,uuid,package_number,status',
            'order:id,uuid,order_number,status,total_amount',
            'shippingRate:id,uuid,name,method',
            'trackingHistories' => fn ($q) => $q->latestFirst(),
        ]);

        return $this->successResponse(new ShipmentResource($shipment));
    }

    public function updateStatus(UpdateShipmentStatusRequest $request, Shipment $shipment): JsonResponse
    {
        $shipment = $this->shippingService->updateStatus(
            $shipment->id,
            $request->validated('status'),
            $request->validated('description'),
            $request->validated('location'),
            $request->validated('tracking_number'),
            $request->validated('notes')
        );

        return $this->successResponse(new ShipmentResource($shipment), 'Shipment status updated.');
    }

    /**
     * POST /api/v1/shipping/shipments/{shipment}/confirm-delivery
     * The customer confirms receipt with the delivery code from their email.
     */
    public function confirmDelivery(
        ConfirmDeliveryRequest $request,
        Shipment $shipment,
        DeliveryProofService $proofService
    ): JsonResponse {
        $shipment = $proofService->confirmWithOtp($shipment, $request->validated('otp'), $request->user());

        return $this->successResponse(new ShipmentResource($shipment), 'Delivery confirmed.');
    }

    /**
     * POST /api/v1/shipping/shipments/{shipment}/resend-delivery-code
     * The buyer requests a fresh delivery code after missing or letting it expire.
     */
    public function resendDeliveryCode(
        Request $request,
        Shipment $shipment,
        DeliveryProofService $proofService
    ): JsonResponse {
        $shipment = $proofService->reissueOtp($shipment, $request->user());

        return $this->successResponse(
            new ShipmentResource($shipment),
            'A new delivery code has been sent to your email.'
        );
    }

    /**
     * POST /api/v1/admin/shipping/shipments/{shipment}/confirm-delivery
     * Audited override for deliveries that cannot be confirmed by the customer.
     */
    public function adminConfirmDelivery(
        OverrideDeliveryRequest $request,
        Shipment $shipment,
        DeliveryProofService $proofService
    ): JsonResponse {
        $shipment = $proofService->confirmByAdmin(
            $shipment,
            $request->user(),
            $request->validated('reason')
        );

        return $this->successResponse(new ShipmentResource($shipment), 'Delivery confirmed by admin override.');
    }

    public function assignCourier(AssignCourierRequest $request, Shipment $shipment): JsonResponse
    {
        $courier = Courier::findByUuidOrFail($request->validated('courier_uuid'));

        $updated = $this->shippingService->assignCourier(
            $shipment->id,
            $courier->id,
            $request->validated('tracking_number'),
            $request->validated('carrier_tracking_code'),
            $request->filled('shipping_cost') ? (float) $request->validated('shipping_cost') : null
        );

        return $this->successResponse(new ShipmentResource($updated), 'Courier assigned.');
    }

    /**
     * GET /api/v1/admin/shipping/shipments/{shipment}/awb
     * Printable 4×6 shipping label for the shipment's package.
     */
    public function awb(Shipment $shipment, ShipmentDocumentService $documents)
    {
        return $documents->awb($shipment)->download($documents->awbFileName($shipment));
    }

    /**
     * GET /api/v1/admin/shipping/shipments/{shipment}/packing-slip
     */
    public function packingSlip(Shipment $shipment, ShipmentDocumentService $documents)
    {
        return $documents->packingSlip($shipment)->download($documents->packingSlipFileName($shipment));
    }

    /**
     * GET /api/v1/vendor/shipping/shipments/{shipment}/awb
     */
    public function vendorAwb(Request $request, Shipment $shipment, ShipmentDocumentService $documents)
    {
        $vendor = $request->user()->vendor;

        if (!$vendor || (int) $shipment->vendor_id !== (int) $vendor->id) {
            return $this->forbiddenResponse();
        }

        return $documents->awb($shipment)->download($documents->awbFileName($shipment));
    }

    /**
     * GET /api/v1/vendor/shipping/shipments/{shipment}/packing-slip
     */
    public function vendorPackingSlip(Request $request, Shipment $shipment, ShipmentDocumentService $documents)
    {
        $vendor = $request->user()->vendor;

        if (!$vendor || (int) $shipment->vendor_id !== (int) $vendor->id) {
            return $this->forbiddenResponse();
        }

        return $documents->packingSlip($shipment)->download($documents->packingSlipFileName($shipment));
    }

    public function tracking(Shipment $shipment): JsonResponse
    {
        $history = $this->shippingService->getTrackingHistory($shipment->id);
        return $this->successResponse(TrackingHistoryResource::collection($history));
    }

    public function trackByNumber(string $trackingNumber): JsonResponse
    {
        $shipment = $this->shippingService->findByTrackingNumber($trackingNumber);

        if (!$shipment) {
            return $this->errorResponse('Shipment not found with this tracking number.', null, 404);
        }

        return $this->successResponse(new ShipmentResource($shipment));
    }
}
