<?php

namespace Modules\Orders\Http\Controllers\Vendor;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Core\Traits\ApiResponse;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Exceptions\InvalidOrderTransitionException;
use Modules\Orders\Http\Requests\VendorTrackingRequest;
use Modules\Orders\Http\Requests\VendorUpdateOrderStatusRequest;
use Modules\Orders\Http\Resources\InvoiceResource;
use Modules\Orders\Http\Resources\OrderResource;
use Modules\Orders\Models\Order;
use Modules\Orders\Services\InvoiceService;
use Modules\Orders\Services\OrderService;
use Modules\Orders\Services\OrderStatsService;
use Modules\Shipping\Services\ShippingService;
use Modules\Shipping\Transformers\PickupResource;
use Modules\Shipping\Transformers\ShipmentResource;
use Modules\Vendor\Models\Vendor;

class OrderController
{
    use ApiResponse;

    public function __construct(
        private OrderService $orderService,
        private InvoiceService $invoiceService,
        private OrderStatsService $statsService,
    ) {
    }

    /**
     * The shop this request acts for: the owner's shop, or the shop a staff
     * member works for (bound by VendorMiddleware). Never another vendor's.
     */
    private function vendor(Request $request): Vendor
    {
        return app(\Modules\Vendor\Services\VendorContextService::class)
            ->fromRequest($request)?->vendor
            ?? $request->user()->vendor;
    }

    private function assertOwns(Request $request, Order $order): bool
    {
        return $order->vendor_id === $this->vendor($request)->id;
    }

    /**
     * GET /api/v1/vendor/orders — orders belonging to my shop.
     */
    public function index(Request $request): JsonResponse
    {
        $orders = $this->orderService->getVendorOrders(
            $this->vendor($request)->id,
            $request->only(['status', 'sla_breached', 'at_risk', 'search', 'from', 'to', 'per_page'])
        );

        return $this->paginatedResponse(OrderResource::collection($orders), 'Shop orders fetched successfully.');
    }

    /**
     * GET /api/v1/vendor/orders/stats — my shop's order statistics.
     */
    public function stats(Request $request): JsonResponse
    {
        return $this->successResponse(
            $this->statsService->overview($this->vendor($request)->id),
            'Shop order statistics.'
        );
    }

    /**
     * GET /api/v1/vendor/orders/{order}
     */
    public function show(Request $request, Order $order): JsonResponse
    {
        if (!$this->assertOwns($request, $order)) {
            return $this->errorResponse('Order not found for your shop.', null, 404);
        }

        $order->load([
            'items.warehouse',
            'packages.warehouse',
            'packages.items',
            'warehouse',
            'shipments.courier',
            'shipments.warehouse',
            'shipments.trackingHistories' => fn ($q) => $q->latestFirst(),
            'statusHistories',
            'payment',
            'cancelRequests',
            'invoice',
            'user',
            'vendor',
        ]);

        return $this->successResponse(new OrderResource($order));
    }

    /**
     * PATCH /api/v1/vendor/orders/{order}/status
     */
    public function updateStatus(VendorUpdateOrderStatusRequest $request, Order $order): JsonResponse
    {
        if (!$this->assertOwns($request, $order)) {
            return $this->errorResponse('Order not found for your shop.', null, 404);
        }

        try {
            $order = $this->orderService->updateStatus(
                $order,
                $request->validated('status'),
                $request->validated('note'),
                $request->user(),
                'vendor'
            );

            return $this->successResponse(new OrderResource($order), 'Order status updated.');
        } catch (InvalidOrderTransitionException $e) {
            return $this->errorResponse($e->getMessage(), null, 422);
        }
    }

    /**
     * PATCH /api/v1/vendor/orders/{order}/tracking
     */
    public function updateTracking(VendorTrackingRequest $request, Order $order): JsonResponse
    {
        if (!$this->assertOwns($request, $order)) {
            return $this->errorResponse('Order not found for your shop.', null, 404);
        }

        $order = $this->orderService->updateTracking(
            $order,
            $request->validated('tracking_number'),
            $request->validated('shipping_carrier')
        );

        return $this->successResponse(new OrderResource($order), 'Tracking information updated.');
    }

    /**
     * GET /api/v1/vendor/orders/{order}/invoice
     */
    public function invoice(Request $request, Order $order)
    {
        if (!$this->assertOwns($request, $order)) {
            return $this->errorResponse('Order not found for your shop.', null, 404);
        }

        $invoice = $this->invoiceService->generateFor($order);

        if ($request->query('format') === 'pdf') {
            return $this->invoiceService->renderPdf($invoice)
                ->download($invoice->invoice_number . '.pdf');
        }

        return $this->successResponse(new InvoiceResource($invoice));
    }

    /**
     * POST /api/v1/vendor/orders/bulk-status
     */
    public function bulkStatus(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_uuids'   => 'required|array|min:1|max:100',
            'order_uuids.*' => 'required|string',
            'status'        => ['required', 'string', Rule::in(OrderStatus::values())],
            'note'          => 'nullable|string|max:500',
        ]);

        $result = $this->orderService->bulkUpdateStatus(
            $validated['order_uuids'],
            $validated['status'],
            $validated['note'] ?? null,
            $request->user(),
            $this->vendor($request)->id,
            'vendor'
        );

        return $this->successResponse($result, "Updated {$result['updated_count']} order(s).");
    }

    /**
     * POST /api/v1/vendor/orders/{order}/pack
     */
    public function pack(Request $request, Order $order): JsonResponse
    {
        if (! $this->assertOwns($request, $order)) {
            return $this->errorResponse('Order not found for your shop.', null, 404);
        }

        $validated = $request->validate([
            'mark_ready_to_ship'             => 'boolean',
            'shipping_carrier'               => 'nullable|string|max:100',
            'tracking_number'                => 'nullable|string|max:100',
            'weight'                         => 'nullable|numeric|min:0',
            'note'                           => 'nullable|string|max:500',
            'packages'                       => 'nullable|array|min:1',
            'packages.*.warehouse_uuid'      => 'nullable|exists:warehouses,uuid',
            'packages.*.item_uuids'          => 'nullable|array',
            'packages.*.courier_name'        => 'nullable|string|max:100',
            'packages.*.tracking_number'     => 'nullable|string|max:100',
            'packages.*.weight'              => 'nullable|numeric|min:0',
            'packages.*.notes'               => 'nullable|string|max:500',
        ]);

        try {
            $updated = $this->orderService->packOrder($order, $validated, $request->user(), 'vendor');

            return $this->successResponse(
                new OrderResource($updated),
                ! empty($validated['mark_ready_to_ship'])
                    ? 'Order packed and marked ready to ship.'
                    : 'Order packed into fulfillment packages.'
            );
        } catch (InvalidOrderTransitionException $e) {
            return $this->errorResponse($e->getMessage(), null, 422);
        }
    }

    /**
     * POST /api/v1/vendor/orders/{order}/dispatch
     * One-step pack -> assign courier & warehouse -> create Shipment -> optionally schedule PickupRequest.
     */
    public function dispatch(Request $request, Order $order): JsonResponse
    {
        if (! $this->assertOwns($request, $order)) {
            return $this->errorResponse('Order not found for your shop.', null, 404);
        }

        $validated = $request->validate([
            'courier_uuid'          => 'nullable|exists:couriers,uuid',
            'warehouse_uuid'        => 'nullable|exists:warehouses,uuid',
            'shipping_carrier'      => 'nullable|string|max:100',
            'tracking_number'       => 'nullable|string|max:100',
            'carrier_tracking_code' => 'nullable|string|max:100',
            'method'                => 'nullable|string|max:50|in:standard,express,same_day,overnight,freight',
            'weight'                => 'nullable|numeric|min:0',
            'shipping_cost'         => 'nullable|numeric|min:0',
            'notes'                 => 'nullable|string|max:1000',
            'schedule_pickup'       => 'boolean',
            'pickup_date'           => 'required_if:schedule_pickup,true|nullable|date|after_or_equal:today',
            'pickup_time_from'      => 'nullable|date_format:H:i',
            'pickup_time_to'        => 'nullable|date_format:H:i',
            'pickup_notes'          => 'nullable|string|max:1000',
        ]);

        try {
            $result = app(ShippingService::class)->dispatchOrder(
                $order,
                $validated,
                $request->user(),
                'vendor'
            );

            return $this->successResponse([
                'order'    => new OrderResource($result['order']),
                'shipment' => $result['shipment'] ? new ShipmentResource($result['shipment']) : null,
                'pickup'   => $result['pickup'] ? new PickupResource($result['pickup']) : null,
            ], 'Order dispatched to courier and marked ready to ship.');
        } catch (InvalidOrderTransitionException $e) {
            return $this->errorResponse($e->getMessage(), null, 422);
        }
    }

    /**
     * GET /api/v1/vendor/orders/{order}/packing-slip
     */
    public function packingSlip(Request $request, Order $order): JsonResponse
    {
        if (! $this->assertOwns($request, $order)) {
            return $this->errorResponse('Order not found for your shop.', null, 404);
        }

        return $this->successResponse(
            $this->orderService->getPackingSlipData($order),
            'Packing slip & AWB data generated.'
        );
    }
}
