<?php

namespace Modules\Vendor\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Modules\Core\Traits\ApiResponse;
use Modules\Vendor\Services\VendorFollowerService;
use Modules\Vendor\Transformers\PublicVendorResource;

class CustomerFollowerController
{
    use ApiResponse;

    public function __construct(
        private readonly VendorFollowerService $followerService
    ) {}

    /**
     * GET /api/v1/following-vendors
     * List active stores followed by the authenticated customer.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search'   => 'nullable|string|max:120',
            'per_page' => 'nullable|integer|min:1|max:48',
            'page'     => 'nullable|integer|min:1',
        ]);

        $vendors = $this->followerService->getUserFollowedVendors($request->user(), $validated);
        foreach ($vendors->items() as $vendor) {
            $vendor->setAttribute('is_following_by_viewer', true);
        }

        return $this->paginatedResponse(PublicVendorResource::collection($vendors));
    }

    /**
     * GET /api/v1/following-vendors/ids
     * Cached UUID list of followed stores for storefront hydration.
     */
    public function ids(Request $request): JsonResponse
    {
        $uuids = $this->followerService->getUserFollowedVendorUuids($request->user());

        return $this->successResponse([
            'uuids' => $uuids,
            'count' => count($uuids),
        ]);
    }

    /**
     * POST /api/v1/vendors/{vendorUuid}/follow
     * Toggle follow state for an active vendor store and notify the vendor on new follow.
     */
    public function toggle(Request $request, string $vendorUuid): JsonResponse
    {
        Validator::make(['vendor_uuid' => $vendorUuid], [
            'vendor_uuid' => 'required|uuid|exists:vendors,uuid',
        ])->validate();

        $result = $this->followerService->toggleFollow($request->user(), $vendorUuid);

        return $this->successResponse([
            'following'       => $result['following'],
            'followers_count' => $result['followers_count'],
            'vendor_uuid'     => $result['vendor_uuid'],
        ], $result['message']);
    }

    /**
     * DELETE /api/v1/following-vendors/{vendorUuid}
     * Unfollow a store by UUID.
     */
    public function destroy(Request $request, string $vendorUuid): JsonResponse
    {
        Validator::make(['vendor_uuid' => $vendorUuid], [
            'vendor_uuid' => 'required|uuid',
        ])->validate();

        $result = $this->followerService->unfollow($request->user(), $vendorUuid);

        return $this->successResponse(
            $result,
            $result['removed'] ? 'Unfollowed store.' : 'Store was not in your following list.'
        );
    }
}
