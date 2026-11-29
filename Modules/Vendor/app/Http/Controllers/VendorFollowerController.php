<?php

namespace Modules\Vendor\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Cart\Models\Wishlist;
use Modules\Core\Traits\ApiResponse;
use Modules\Orders\Models\Order;
use Modules\Product\Models\Product;
use Modules\Vendor\Models\VendorFollower;

class VendorFollowerController
{
    use ApiResponse;

    /**
     * GET /api/v1/vendor/followers
     * Paginated list of customers following the authenticated vendor's store + KPI summary.
     */
    public function index(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (!$vendor) {
            return $this->errorResponse('Vendor profile not found.', null, 404);
        }

        $validated = $request->validate([
            'search'   => 'nullable|string|max:120',
            'sort'     => 'nullable|in:newest,oldest,customer_name',
            'per_page' => 'nullable|integer|min:1|max:50',
            'page'     => 'nullable|integer|min:1',
        ]);

        $perPage = (int) ($validated['per_page'] ?? 15);
        $search = trim((string) ($validated['search'] ?? ''));
        $sort = $validated['sort'] ?? 'newest';

        $baseQuery = VendorFollower::query()
            ->select('vendor_followers.*')
            ->join('users', 'vendor_followers.user_id', '=', 'users.id')
            ->whereNull('users.deleted_at')
            ->where('vendor_followers.vendor_id', $vendor->id);

        if ($search !== '') {
            $baseQuery->where(function ($q) use ($search) {
                $q->where('users.name', 'like', "%{$search}%")
                    ->orWhere('users.email', 'like', "%{$search}%")
                    ->orWhere('users.phone', 'like', "%{$search}%");
            });
        }

        match ($sort) {
            'oldest'        => $baseQuery->orderBy('vendor_followers.created_at'),
            'customer_name' => $baseQuery->orderBy('users.name')->orderByDesc('vendor_followers.created_at'),
            default         => $baseQuery->orderByDesc('vendor_followers.created_at'),
        };

        $followers = $baseQuery->with('user:id,uuid,name,email,phone,avatar,status')->paginate($perPage);

        $followerUserIds = collect($followers->items())
            ->pluck('user_id')
            ->unique()
            ->values();

        // Batch shop orders & wishlists per follower (zero N+1)
        $orderCounts = $followerUserIds->isEmpty()
            ? collect()
            : Order::where('vendor_id', $vendor->id)
                ->whereIn('user_id', $followerUserIds)
                ->selectRaw('user_id, COUNT(*) as orders_count')
                ->groupBy('user_id')
                ->pluck('orders_count', 'user_id');

        $vendorProductIds = Product::where('vendor_id', $vendor->id)->pluck('id');
        $wishlistCounts = ($followerUserIds->isEmpty() || $vendorProductIds->isEmpty())
            ? collect()
            : Wishlist::whereIn('user_id', $followerUserIds)
                ->whereIn('product_id', $vendorProductIds)
                ->selectRaw('user_id, COUNT(*) as wishlist_count')
                ->groupBy('user_id')
                ->pluck('wishlist_count', 'user_id');

        $rows = collect($followers->items())->map(function (VendorFollower $entry) use ($orderCounts, $wishlistCounts) {
            /** @var User|null $customer */
            $customer = $entry->user;

            return [
                'uuid'                    => $entry->uuid,
                'followed_at'             => $entry->created_at?->toIso8601String(),
                'notify_new_products'     => (bool) $entry->notify_new_products,
                'orders_count'            => (int) ($orderCounts[$entry->user_id] ?? 0),
                'wishlisted_count'        => (int) ($wishlistCounts[$entry->user_id] ?? 0),
                'customer'                => $customer ? [
                    'uuid'       => $customer->uuid,
                    'name'       => $customer->name,
                    'email'      => $customer->email,
                    'phone'      => $customer->phone,
                    'avatar_url' => $customer->avatar_url,
                    'status'     => $customer->status,
                ] : null,
            ];
        })->values();

        $allActiveFollowerBase = VendorFollower::query()
            ->join('users', 'vendor_followers.user_id', '=', 'users.id')
            ->whereNull('users.deleted_at')
            ->where('vendor_followers.vendor_id', $vendor->id);

        $totalFollowers = (clone $allActiveFollowerBase)->count();
        $newThisWeek = (clone $allActiveFollowerBase)
            ->where('vendor_followers.created_at', '>=', now()->subDays(7))
            ->count();
        $newThisMonth = (clone $allActiveFollowerBase)
            ->where('vendor_followers.created_at', '>=', now()->subDays(30))
            ->count();

        $repeatBuyers = DB::table('vendor_followers')
            ->where('vendor_followers.vendor_id', $vendor->id)
            ->whereExists(function ($q) use ($vendor) {
                $q->select(DB::raw(1))
                    ->from('orders')
                    ->whereColumn('orders.user_id', 'vendor_followers.user_id')
                    ->where('orders.vendor_id', $vendor->id)
                    ->whereNull('orders.deleted_at');
            })
            ->count();

        return response()->json([
            'success' => true,
            'message' => 'Store followers retrieved successfully.',
            'data'    => $rows,
            'summary' => [
                'total_followers' => (int) ($vendor->followers_count ?: $totalFollowers),
                'new_this_week'   => $newThisWeek,
                'new_this_month'  => $newThisMonth,
                'repeat_buyers'   => $repeatBuyers,
            ],
            'pagination' => [
                'current_page' => $followers->currentPage(),
                'last_page'    => $followers->lastPage(),
                'per_page'     => $followers->perPage(),
                'total'        => $followers->total(),
                'from'         => $followers->firstItem(),
                'to'           => $followers->lastItem(),
            ],
        ]);
    }
}
