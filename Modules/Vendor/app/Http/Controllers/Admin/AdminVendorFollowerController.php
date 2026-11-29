<?php

namespace Modules\Vendor\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Core\Traits\ApiResponse;
use Modules\Notifications\Services\NotificationDispatchService;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorFollower;
use Modules\Vendor\Services\VendorFollowerService;

class AdminVendorFollowerController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly VendorFollowerService $followerService,
        private readonly NotificationDispatchService $notificationDispatchService
    ) {}

    /**
     * GET /api/v1/admin/vendor-followers
     * Global Store Followers Monitor across all marketplace sellers.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $search = trim((string) $request->input('search', ''));
        $vendorUuid = $request->input('vendor_uuid');
        $notify = $request->input('notify');
        $sort = $request->input('sort', 'latest');

        $query = VendorFollower::query()
            ->select('vendor_followers.*')
            ->join('users', 'vendor_followers.user_id', '=', 'users.id')
            ->join('vendors', 'vendor_followers.vendor_id', '=', 'vendors.id')
            ->whereNull('users.deleted_at')
            ->whereNull('vendors.deleted_at')
            ->with([
                'user:id,uuid,name,email,phone,avatar,status',
                'vendor:id,uuid,shop_name,slug,email,phone,logo,status,followers_count',
            ]);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('users.name', 'like', "%{$search}%")
                    ->orWhere('users.email', 'like', "%{$search}%")
                    ->orWhere('users.phone', 'like', "%{$search}%")
                    ->orWhere('vendors.shop_name', 'like', "%{$search}%")
                    ->orWhere('vendors.slug', 'like', "%{$search}%");
            });
        }

        if (!empty($vendorUuid)) {
            $query->where('vendors.uuid', $vendorUuid);
        }

        if ($notify === '1' || $notify === 'subscribed') {
            $query->where('vendor_followers.notify_new_products', true);
        } elseif ($notify === '0' || $notify === 'muted') {
            $query->where('vendor_followers.notify_new_products', false);
        }

        match ($sort) {
            'oldest'        => $query->orderBy('vendor_followers.created_at'),
            'customer_name' => $query->orderBy('users.name')->orderByDesc('vendor_followers.created_at'),
            'store_popular' => $query->orderByDesc('vendors.followers_count')->orderByDesc('vendor_followers.created_at'),
            default         => $query->orderByDesc('vendor_followers.created_at'),
        };

        $followers = $query->paginate($perPage);

        $baseActive = VendorFollower::query()
            ->join('users', 'vendor_followers.user_id', '=', 'users.id')
            ->join('vendors', 'vendor_followers.vendor_id', '=', 'vendors.id')
            ->whereNull('users.deleted_at')
            ->whereNull('vendors.deleted_at');

        $summary = [
            'total_follows'    => (clone $baseActive)->count(),
            'unique_followers' => (clone $baseActive)->distinct('vendor_followers.user_id')->count('vendor_followers.user_id'),
            'unique_stores'    => (clone $baseActive)->distinct('vendor_followers.vendor_id')->count('vendor_followers.vendor_id'),
            'new_this_week'    => (clone $baseActive)->where('vendor_followers.created_at', '>=', now()->subDays(7))->count(),
        ];

        $vendorOptions = Vendor::query()
            ->select(['uuid', 'shop_name'])
            ->orderBy('shop_name')
            ->get();

        $rows = collect($followers->items())->map(function (VendorFollower $entry) {
            $user = $entry->user;
            $vendor = $entry->vendor;

            return [
                'uuid'                => $entry->uuid,
                'followed_at'         => $entry->created_at?->toIso8601String(),
                'notify_new_products' => (bool) $entry->notify_new_products,
                'user'                => $user ? [
                    'uuid'       => $user->uuid,
                    'name'       => $user->name,
                    'email'      => $user->email,
                    'phone'      => $user->phone,
                    'avatar_url' => $user->avatar_url,
                    'status'     => $user->status,
                ] : null,
                'vendor'              => $vendor ? [
                    'uuid'            => $vendor->uuid,
                    'shop_name'       => $vendor->shop_name,
                    'slug'            => $vendor->slug,
                    'email'           => $vendor->email,
                    'logo_url'        => $vendor->logo_url,
                    'status'          => $vendor->status,
                    'followers_count' => (int) ($vendor->followers_count ?? 0),
                ] : null,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'message' => 'Admin vendor followers fetched successfully.',
            'data'    => $rows,
            'summary' => $summary,
            'vendors' => $vendorOptions,
            'meta'    => [
                'current_page' => $followers->currentPage(),
                'last_page'    => $followers->lastPage(),
                'per_page'     => $followers->perPage(),
                'total'        => $followers->total(),
            ],
        ]);
    }

    /**
     * POST /api/v1/admin/vendor-followers/{uuid}/notify
     * Send an in-app and/or email notification to a follower customer.
     */
    public function notifyCustomer(Request $request, string $uuid): JsonResponse
    {
        $follow = VendorFollower::with(['user', 'vendor'])->where('uuid', $uuid)->first();

        if (!$follow || !$follow->user) {
            return $this->errorResponse('Follower entry or customer not found.', null, 404);
        }

        $validated = $request->validate([
            'channel'    => 'required|in:in_app,email,both',
            'title'      => 'required|string|max:160',
            'message'    => 'required|string|max:2000',
            'type'       => 'nullable|string|in:promotion,vendor,system',
            'action_url' => 'nullable|string|max:255',
        ]);

        $vendor = $follow->vendor;

        $log = $this->notificationDispatchService->sendToCustomer(
            recipient: $follow->user,
            payload: [
                'channel'    => $validated['channel'],
                'title'      => $validated['title'],
                'message'    => $validated['message'],
                'type'       => $validated['type'] ?? 'promotion',
                'action_url' => $validated['action_url'] ?? ($vendor ? "/vendors/{$vendor->slug}" : '/vendors'),
                'meta'       => [
                    'follow_uuid' => $follow->uuid,
                    'vendor_uuid' => $vendor?->uuid,
                    'vendor_name' => $vendor?->shop_name,
                ],
            ],
            sender: $request->user(),
            product: null,
            context: 'general'
        );

        return $this->successResponse([
            'uuid'        => $log->uuid,
            'channel'     => $log->channel,
            'status'      => $log->status,
            'in_app_sent' => $log->in_app_sent,
            'email_sent'  => $log->email_sent,
            'sent_at'     => $log->sent_at?->toISOString(),
        ], 'Notification sent to store follower.', 201);
    }

    /**
     * DELETE /api/v1/admin/vendor-followers/{uuid}
     * Remove a follow record cleanly, resync store followers_count, and invalidate customer cache.
     */
    public function destroy(string $uuid): JsonResponse
    {
        $follow = VendorFollower::where('uuid', $uuid)->first();

        if (!$follow) {
            return $this->errorResponse('Follower record not found.', null, 404);
        }

        $userId = $follow->user_id;
        $vendorId = $follow->vendor_id;

        DB::transaction(function () use ($follow, $vendorId) {
            $deleted = $follow->delete();
            if ($deleted && $vendorId) {
                Vendor::where('id', $vendorId)
                    ->where('followers_count', '>', 0)
                    ->decrement('followers_count');
            }
        });

        $this->followerService->invalidateUserCache($userId);

        return $this->successResponse(null, 'Follower entry removed.');
    }
}
