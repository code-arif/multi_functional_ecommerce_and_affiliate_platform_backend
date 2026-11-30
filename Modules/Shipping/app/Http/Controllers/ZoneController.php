<?php

namespace Modules\Shipping\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Shipping\Http\Requests\StoreZoneRequest;
use Modules\Shipping\Http\Requests\UpdateZoneRequest;
use Modules\Shipping\Transformers\ZoneResource;
use Modules\Shipping\Models\ShippingZone;

class ZoneController
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 50), 1), 100);
        $search = trim((string) $request->input('search', ''));
        $status = $request->input('status');

        $zones = ShippingZone::withCount('rates')
            ->when($search !== '', fn ($q) =>
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
            )
            ->when($request->boolean('active_only') || $status === 'active', fn ($q) => $q->where('is_active', true))
            ->when($status === 'inactive', fn ($q) => $q->where('is_active', false))
            ->orderBy('name')
            ->paginate($perPage);

        return $this->paginatedResponse(ZoneResource::collection($zones));
    }

    public function show(ShippingZone $zone): JsonResponse
    {
        $zone->load('rates.courier');
        return $this->successResponse(new ZoneResource($zone));
    }

    public function store(StoreZoneRequest $request): JsonResponse
    {
        $zone = ShippingZone::create($request->validated());
        return $this->createdResponse(new ZoneResource($zone), 'Shipping zone created.');
    }

    public function update(UpdateZoneRequest $request, ShippingZone $zone): JsonResponse
    {
        $zone->update($request->validated());
        return $this->successResponse(new ZoneResource($zone->fresh()), 'Shipping zone updated.');
    }

    public function destroy(ShippingZone $zone): JsonResponse
    {
        if ($zone->rates()->count() > 0) {
            return $this->errorResponse('Cannot delete zone with active rates.', null, 422);
        }
        $zone->delete();
        return $this->noContentResponse('Shipping zone deleted.');
    }
}
