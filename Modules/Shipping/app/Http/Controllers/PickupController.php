<?php

namespace Modules\Shipping\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Shipping\Http\Requests\StorePickupRequest;
use Modules\Shipping\Transformers\PickupResource;
use Modules\Shipping\Models\Courier;
use Modules\Shipping\Models\PickupRequest;
use Modules\Shipping\Services\ShippingService;
use Modules\Vendor\Models\Vendor;

class PickupController
{
    use ApiResponse;

    public function __construct(private readonly ShippingService $shippingService) {}

    public function index(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (!$vendor) {
            return $this->forbiddenResponse('You are not a vendor.');
        }

        $perPage = min(max((int) $request->integer('per_page', 20), 1), 100);
        $search = trim((string) $request->input('search', ''));

        $pickups = PickupRequest::with([
                'courier:id,uuid,name,display_name,slug',
                'vendor:id,uuid,shop_name,slug',
                'warehouse:id,uuid,name,code,city,contact_name,contact_phone',
                'orders:id,uuid,order_number,status,total_amount',
            ])
            ->where('vendor_id', $vendor->id)
            ->when($request->status && $request->status !== 'all', fn ($q) => $q->where('status', $request->status))
            ->when($request->courier_uuid, fn ($q, $v) => $q->where('courier_id', Courier::findByUuid($v)?->id ?? 0))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('reference_code', 'like', "{$search}%")
                        ->orWhere('contact_name', 'like', "%{$search}%")
                        ->orWhere('contact_phone', 'like', "%{$search}%")
                        ->orWhere('address', 'like', "%{$search}%");
                });
            })
            ->latest()
            ->paginate($perPage);

        return $this->paginatedResponse(PickupResource::collection($pickups));
    }

    public function store(StorePickupRequest $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (!$vendor) {
            return $this->forbiddenResponse('You are not a vendor.');
        }

        $pickup = $this->shippingService->createPickupRequest($vendor->id, $request->validated());
        return $this->createdResponse(new PickupResource($pickup), 'Pickup request created.');
    }

    public function cancel(PickupRequest $pickup, Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (!$vendor || $pickup->vendor_id !== $vendor->id) {
            return $this->forbiddenResponse();
        }

        if ($pickup->status !== PickupRequest::STATUS_PENDING) {
            return $this->errorResponse('Only pending pickups can be cancelled.', null, 400);
        }

        $pickup->update([
            'status'       => PickupRequest::STATUS_CANCELLED,
            'cancelled_at' => now(),
        ]);

        return $this->successResponse(new PickupResource($pickup->fresh(['courier', 'vendor'])), 'Pickup cancelled.');
    }

    /**
     * GET /api/v1/admin/shipping/pickups
     */
    public function adminIndex(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 20), 1), 100);
        $search = trim((string) $request->input('search', ''));

        $pickups = PickupRequest::with([
                'vendor:id,uuid,shop_name,slug',
                'courier:id,uuid,name,display_name,slug',
                'warehouse:id,uuid,name,code,city,contact_name,contact_phone',
                'orders:id,uuid,order_number,status,total_amount',
            ])
            ->when($request->status && $request->status !== 'all', fn ($q) => $q->where('status', $request->status))
            ->when($request->vendor_uuid, fn ($q, $v) => $q->where('vendor_id', Vendor::findByUuid($v)?->id ?? 0))
            ->when($request->vendor_id, fn ($q, $v) => $q->where('vendor_id', $v))
            ->when($request->courier_uuid, fn ($q, $v) => $q->where('courier_id', Courier::findByUuid($v)?->id ?? 0))
            ->when($request->pickup_date, fn ($q, $d) => $q->whereDate('pickup_date', $d))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('reference_code', 'like', "{$search}%")
                        ->orWhere('contact_name', 'like', "%{$search}%")
                        ->orWhere('contact_phone', 'like', "{$search}%")
                        ->orWhereHas('vendor', fn ($vq) => $vq->where('shop_name', 'like', "%{$search}%"));
                });
            })
            ->latest()
            ->paginate($perPage);

        return $this->paginatedResponse(PickupResource::collection($pickups));
    }

    /**
     * POST /api/v1/admin/shipping/pickups/{pickup}/schedule
     */
    public function schedule(PickupRequest $pickup): JsonResponse
    {
        if ($pickup->status !== PickupRequest::STATUS_PENDING) {
            return $this->errorResponse("Cannot schedule a pickup that is '{$pickup->status}'.", null, 422);
        }

        $pickup->update([
            'status'       => PickupRequest::STATUS_SCHEDULED,
            'scheduled_at' => now(),
        ]);

        return $this->successResponse(
            new PickupResource($pickup->fresh(['vendor', 'courier', 'warehouse', 'orders'])),
            'Pickup scheduled.'
        );
    }

    /**
     * POST /api/v1/admin/shipping/pickups/{pickup}/picked-up
     */
    public function markPickedUp(PickupRequest $pickup): JsonResponse
    {
        if (!in_array($pickup->status, [PickupRequest::STATUS_PENDING, PickupRequest::STATUS_SCHEDULED], true)) {
            return $this->errorResponse("Cannot mark pickup as collected from '{$pickup->status}'.", null, 422);
        }

        $pickup = $this->shippingService->markPickupCollected($pickup);

        return $this->successResponse(
            new PickupResource($pickup),
            'Pickup marked as collected and shipments updated.'
        );
    }
}
