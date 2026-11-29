<?php

namespace Modules\Vendor\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Notifications\Services\NotificationDispatchService;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorFollower;

class VendorFollowerService
{
    public function __construct(
        private readonly ?NotificationDispatchService $notificationDispatchService = null
    ) {}

    public function getCacheKey(int $userId): string
    {
        return "followed_vendor_uuids_v1_user_{$userId}";
    }

    public function invalidateUserCache(int $userId): void
    {
        Cache::forget($this->getCacheKey($userId));
    }

    /**
     * Cached list of active vendor UUIDs followed by this user.
     *
     * @return array<int, string>
     */
    public function getUserFollowedVendorUuids(User $user): array
    {
        return Cache::remember($this->getCacheKey($user->id), now()->addMinutes(30), function () use ($user) {
            return VendorFollower::query()
                ->join('vendors', 'vendor_followers.vendor_id', '=', 'vendors.id')
                ->where('vendor_followers.user_id', $user->id)
                ->where('vendors.status', 'active')
                ->whereNull('vendors.deleted_at')
                ->orderByDesc('vendor_followers.created_at')
                ->pluck('vendors.uuid')
                ->all();
        });
    }

    /**
     * Paginated list of active stores followed by the authenticated customer.
     */
    public function getUserFollowedVendors(User $user, array $filters = []): LengthAwarePaginator
    {
        $perPage = min(max((int) ($filters['per_page'] ?? 20), 1), 48);
        $search = trim((string) ($filters['search'] ?? ''));

        $query = Vendor::active()
            ->select('vendors.*')
            ->join('vendor_followers', 'vendors.id', '=', 'vendor_followers.vendor_id')
            ->where('vendor_followers.user_id', $user->id)
            ->with(['profile', 'addresses', 'documents' => fn($q) => $q->where('status', 'verified')])
            ->withCount(['products' => fn($q) => $q->active()]);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('vendors.shop_name', 'like', "%{$search}%")
                    ->orWhere('vendors.description', 'like', "%{$search}%");
            });
        }

        return $query->orderByDesc('vendor_followers.created_at')
            ->paginate($perPage);
    }

    /**
     * Toggle following state for an active store and notify the vendor when newly followed.
     *
     * @return array{following: bool, followers_count: int, message: string, vendor_uuid: string}
     */
    public function toggleFollow(User $user, string $vendorUuid): array
    {
        $result = DB::transaction(function () use ($user, $vendorUuid) {
            $vendor = Vendor::active()->where('uuid', $vendorUuid)->firstOrFail();

            if ((int) $vendor->user_id === (int) $user->id) {
                abort(422, 'You cannot follow your own store.');
            }

            $existing = VendorFollower::where('user_id', $user->id)
                ->where('vendor_id', $vendor->id)
                ->first();

            if ($existing) {
                $deleted = $existing->delete();
                if ($deleted) {
                    Vendor::where('id', $vendor->id)
                        ->where('followers_count', '>', 0)
                        ->decrement('followers_count');
                }

                $count = (int) Vendor::where('id', $vendor->id)->value('followers_count');

                return [
                    'following'       => false,
                    'followers_count' => $count,
                    'vendor_uuid'     => $vendor->uuid,
                    'message'         => "Unfollowed {$vendor->shop_name}.",
                ];
            }

            $inserted = false;
            try {
                VendorFollower::create([
                    'user_id'             => $user->id,
                    'vendor_id'           => $vendor->id,
                    'notify_new_products' => true,
                ]);
                $inserted = true;
            } catch (UniqueConstraintViolationException) {
                $inserted = false;
            }

            if ($inserted) {
                Vendor::where('id', $vendor->id)->increment('followers_count');
                $freshVendor = $vendor->fresh();
                $notifier = $this->notificationDispatchService ?? app(NotificationDispatchService::class);

                DB::afterCommit(function () use ($notifier, $freshVendor, $user): void {
                    if ($freshVendor) {
                        $notifier->notifyVendorFollowed($freshVendor, $user);
                    }
                });
            }

            $count = (int) Vendor::where('id', $vendor->id)->value('followers_count');

            return [
                'following'       => true,
                'followers_count' => $count,
                'vendor_uuid'     => $vendor->uuid,
                'message'         => "You are now following {$vendor->shop_name}.",
            ];
        });

        $this->invalidateUserCache($user->id);

        return $result;
    }

    /**
     * Idempotently unfollow a store by UUID.
     *
     * @return array{following: bool, removed: bool, followers_count: int}
     */
    public function unfollow(User $user, string $vendorUuid): array
    {
        $res = DB::transaction(function () use ($user, $vendorUuid) {
            $vendor = Vendor::withTrashed()->where('uuid', $vendorUuid)->first();
            if (!$vendor) {
                return ['following' => false, 'removed' => false, 'followers_count' => 0];
            }

            $deleted = VendorFollower::where('user_id', $user->id)
                ->where('vendor_id', $vendor->id)
                ->delete();

            if ($deleted > 0) {
                Vendor::where('id', $vendor->id)
                    ->where('followers_count', '>', 0)
                    ->decrement('followers_count');
            }

            return [
                'following'       => false,
                'removed'         => $deleted > 0,
                'followers_count' => (int) Vendor::withTrashed()->where('id', $vendor->id)->value('followers_count'),
            ];
        });

        $this->invalidateUserCache($user->id);

        return $res;
    }
}
