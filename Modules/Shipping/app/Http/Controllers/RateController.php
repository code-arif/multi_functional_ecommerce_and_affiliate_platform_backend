<?php

namespace Modules\Shipping\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Traits\ApiResponse;
use Modules\Shipping\Http\Requests\StoreRateRequest;
use Modules\Shipping\Http\Requests\UpdateRateRequest;
use Modules\Shipping\Transformers\RateResource;
use Modules\Shipping\Models\Courier;
use Modules\Shipping\Models\ShippingRate;
use Modules\Shipping\Models\ShippingZone;
use Modules\Shipping\Services\ShippingService;

class RateController
{
    use ApiResponse;

    public function __construct(private readonly ShippingService $shippingService) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 50), 1), 100);
        $search = trim((string) $request->input('search', ''));
        $status = $request->input('status');

        $rates = ShippingRate::with(['courier', 'zone'])
            ->when($search !== '', fn ($q) =>
                $q->where(function ($sub) use ($search) {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhereHas('zone', fn ($zq) => $zq->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('courier', fn ($cq) => $cq->where('name', 'like', "%{$search}%"));
                })
            )
            ->when($request->shipping_zone_uuid, fn ($q, $v) =>
                $q->where('shipping_zone_id', ShippingZone::findByUuid($v)?->id ?? 0)
            )
            ->when($request->courier_uuid, fn ($q, $v) =>
                $q->where('courier_id', Courier::findByUuid($v)?->id ?? 0)
            )
            ->when($request->method, fn ($q, $v) => $q->byMethod($v))
            ->when($request->boolean('active_only') || $status === 'active', fn ($q) => $q->where('is_active', true))
            ->when($status === 'inactive', fn ($q) => $q->where('is_active', false))
            ->orderBy('base_rate')
            ->paginate($perPage);

        return $this->paginatedResponse(RateResource::collection($rates));
    }

    public function show(ShippingRate $rate): JsonResponse
    {
        $rate->load('courier', 'zone');
        return $this->successResponse(new RateResource($rate));
    }

    public function store(StoreRateRequest $request): JsonResponse
    {
        $data = $this->mapUuids($request->validated());

        $duplicate = ShippingRate::where('shipping_zone_id', $data['shipping_zone_id'])
            ->where('courier_id', $data['courier_id'])
            ->where('method', $data['method'])
            ->exists();

        if ($duplicate) {
            return $this->errorResponse(
                'A shipping rate already exists for this zone, courier, and delivery method.',
                ['method' => ['Duplicate zone + courier + method combination.']],
                422
            );
        }

        $rate = ShippingRate::create($data);
        return $this->createdResponse(new RateResource($rate->load('courier', 'zone')), 'Rate created.');
    }

    public function update(UpdateRateRequest $request, ShippingRate $rate): JsonResponse
    {
        $data = $this->mapUuids($request->validated());

        $zoneId = $data['shipping_zone_id'] ?? $rate->shipping_zone_id;
        $courierId = $data['courier_id'] ?? $rate->courier_id;
        $method = $data['method'] ?? $rate->method;

        $duplicate = ShippingRate::where('shipping_zone_id', $zoneId)
            ->where('courier_id', $courierId)
            ->where('method', $method)
            ->whereKeyNot($rate->id)
            ->exists();

        if ($duplicate) {
            return $this->errorResponse(
                'Another rate already uses this zone, courier, and delivery method.',
                ['method' => ['Duplicate zone + courier + method combination.']],
                422
            );
        }

        $rate->update($data);
        return $this->successResponse(new RateResource($rate->fresh()->load('courier', 'zone')), 'Rate updated.');
    }

    private function mapUuids(array $data): array
    {
        if (!empty($data['shipping_zone_uuid'])) {
            $data['shipping_zone_id'] = ShippingZone::findByUuidOrFail($data['shipping_zone_uuid'])->id;
        }
        if (!empty($data['courier_uuid'])) {
            $data['courier_id'] = Courier::findByUuidOrFail($data['courier_uuid'])->id;
        }
        unset($data['shipping_zone_uuid'], $data['courier_uuid']);
        return $data;
    }

    public function destroy(ShippingRate $rate): JsonResponse
    {
        $rate->delete();
        return $this->noContentResponse('Rate deleted.');
    }

    public function calculate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'rate_uuid'  => 'required|exists:shipping_rates,uuid',
            'weight'     => 'nullable|numeric|min:0',
            'item_count' => 'nullable|integer|min:1',
            'subtotal'   => 'nullable|numeric|min:0',
        ]);

        $cost = $this->shippingService->calculateCost(
            ShippingRate::findByUuidOrFail($validated['rate_uuid'])->id,
            (float) ($validated['weight'] ?? 0),
            (int) ($validated['item_count'] ?? 1),
            isset($validated['subtotal']) ? (float) $validated['subtotal'] : null
        );

        return $this->successResponse(['cost' => $cost]);
    }

    public function findRates(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'country'     => 'nullable|string|max:5',
            'state'       => 'nullable|string|max:100',
            'city'        => 'nullable|string|max:100',
            'postal_code' => 'nullable|string|max:20',
            'weight'      => 'nullable|numeric|min:0',
            'item_count'  => 'nullable|integer|min:1',
            'subtotal'    => 'nullable|numeric|min:0',
        ]);

        $rates = $this->shippingService->findRatesForDestination(
            $validated['country'] ?? null,
            $validated['state'] ?? null,
            $validated['city'] ?? null,
            isset($validated['weight']) ? (float) $validated['weight'] : 0,
            isset($validated['item_count']) ? (int) $validated['item_count'] : 1,
            $validated['postal_code'] ?? null,
            isset($validated['subtotal']) ? (float) $validated['subtotal'] : null
        );

        return $this->successResponse($rates);
    }
}
