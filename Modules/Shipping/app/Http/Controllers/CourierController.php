<?php

namespace Modules\Shipping\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Shipping\Http\Requests\StoreCourierRequest;
use Modules\Shipping\Http\Requests\UpdateCourierRequest;
use Modules\Shipping\Transformers\CourierResource;
use Modules\Shipping\Models\Courier;

class CourierController
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 50), 1), 100);
        $search = trim((string) $request->input('search', ''));
        $status = $request->input('status');

        $couriers = Courier::withCount('rates')
            ->when($search !== '', fn ($q) =>
                $q->where(function ($sub) use ($search) {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('display_name', 'like', "%{$search}%")
                        ->orWhere('slug', 'like', "%{$search}%");
                })
            )
            ->when($request->boolean('active_only') || $status === 'active', fn ($q) => $q->where('is_active', true))
            ->when($status === 'inactive', fn ($q) => $q->where('is_active', false))
            ->ordered()
            ->paginate($perPage);

        return $this->paginatedResponse(CourierResource::collection($couriers));
    }

    public function show(Courier $courier): JsonResponse
    {
        $courier->load('rates');
        return $this->successResponse(new CourierResource($courier));
    }

    public function store(StoreCourierRequest $request): JsonResponse
    {
        $courier = Courier::create($request->validated());
        return $this->createdResponse(new CourierResource($courier), 'Courier created.');
    }

    public function update(UpdateCourierRequest $request, Courier $courier): JsonResponse
    {
        $courier->update($request->validated());
        return $this->successResponse(new CourierResource($courier->fresh()), 'Courier updated.');
    }

    public function destroy(Courier $courier): JsonResponse
    {
        if ($courier->rates()->count() > 0) {
            return $this->errorResponse('Cannot delete courier with active shipping rates.', null, 422);
        }
        $courier->delete();
        return $this->noContentResponse('Courier deleted.');
    }
}
