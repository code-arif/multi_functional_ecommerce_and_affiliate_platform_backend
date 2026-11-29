<?php

namespace Modules\Cart\Services;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Cart\Models\Wishlist;
use Modules\Notifications\Services\NotificationDispatchService;
use Modules\Product\Models\Product;

class WishlistService
{
    public const MAX_ITEMS_DEFAULT = 500;

    public function __construct(
        private readonly ?NotificationDispatchService $notificationDispatchService = null
    ) {}

    public function getCacheKey(int $userId): string
    {
        return "wishlist_uuids_v1_user_{$userId}";
    }

    public function invalidateUserCache(int $userId): void
    {
        Cache::forget($this->getCacheKey($userId));
    }

    /**
     * Ultra-lightweight cached list of active wishlisted product UUIDs for storefront UI hydration.
     *
     * @return array<int, string>
     */
    public function getUserWishlistUuids(User $user): array
    {
        return Cache::remember($this->getCacheKey($user->id), now()->addMinutes(30), function () use ($user) {
            return Wishlist::query()
                ->join('products', 'wishlists.product_id', '=', 'products.id')
                ->where('wishlists.user_id', $user->id)
                ->where('products.status', 'active')
                ->whereNull('products.deleted_at')
                ->orderByDesc('wishlists.created_at')
                ->orderByDesc('wishlists.id')
                ->pluck('products.uuid')
                ->values()
                ->all();
        });
    }

    /**
     * Paginated user wishlist scoped cleanly to active products with lightweight projections.
     */
    public function getUserWishlist(User $user, array $filters = [])
    {
        $perPage = min(max((int) ($filters['per_page'] ?? 20), 1), 48);
        $search = isset($filters['search']) ? trim((string) $filters['search']) : '';
        $inStockOnly = !empty($filters['in_stock']);
        $sort = $filters['sort'] ?? 'newest';

        $query = Wishlist::query()
            ->select('wishlists.*')
            ->join('products', 'wishlists.product_id', '=', 'products.id')
            ->where('wishlists.user_id', $user->id)
            ->where('products.status', 'active')
            ->whereNull('products.deleted_at')
            ->with([
                'product' => fn($q) => $q->select(Product::LIST_COLUMNS)->with([
                    'primaryImage:id,product_id,image_path,is_primary',
                    'category:id,uuid,name,slug',
                    'brand:id,uuid,name,slug',
                    'vendor:id,uuid,shop_name,slug',
                ]),
            ])
            ->when($search !== '', function ($q) use ($search) {
                $q->where(fn($sq) => $sq->where('products.name', 'like', "%{$search}%")
                    ->orWhere('products.sku', 'like', "{$search}%"));
            })
            ->when($inStockOnly, fn($q) => $q->where('products.stock_status', 'in_stock'));

        match ($sort) {
            'price_asc'  => $query->orderBy('products.effective_price')->orderByDesc('wishlists.id'),
            'price_desc' => $query->orderByDesc('products.effective_price')->orderByDesc('wishlists.id'),
            default      => $query->orderByDesc('wishlists.created_at')->orderByDesc('wishlists.id'),
        };

        return !empty($filters['cursor']) || ($filters['pagination'] ?? null) === 'cursor'
            ? $query->cursorPaginate($perPage)
            : $query->paginate($perPage);
    }

    /**
     * Atomically toggle a product in the user's wishlist and maintain products.wishlist_count.
     */
    public function toggle(User $user, string $productUuid): array
    {
        $maxItems = (int) config('ecommerce.wishlist.max_items', self::MAX_ITEMS_DEFAULT);

        $result = DB::transaction(function () use ($user, $productUuid, $maxItems) {
            $product = Product::where('uuid', $productUuid)->firstOrFail();

            $existing = Wishlist::where('user_id', $user->id)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                $deleted = Wishlist::where('id', $existing->id)->delete();
                if ($deleted > 0) {
                    Product::where('id', $product->id)
                        ->where('wishlist_count', '>', 0)
                        ->decrement('wishlist_count');
                }

                $count = (int) Product::where('id', $product->id)->value('wishlist_count');

                return [
                    'wishlisted'     => false,
                    'message'        => 'Removed from wishlist.',
                    'wishlist_count' => $count,
                ];
            }

            if ($product->status !== 'active') {
                abort(400, 'Only active products can be added to your wishlist.');
            }

            $currentTotal = Wishlist::where('user_id', $user->id)->count();
            if ($currentTotal >= $maxItems) {
                abort(422, "Wishlist limit of {$maxItems} items reached. Remove an item before adding more.");
            }

            $inserted = false;
            try {
                Wishlist::create([
                    'user_id'    => $user->id,
                    'product_id' => $product->id,
                ]);
                $inserted = true;
            } catch (UniqueConstraintViolationException) {
                // Concurrent duplicate click already inserted this pair cleanly
                $inserted = false;
            }

            if ($inserted) {
                Product::where('id', $product->id)->increment('wishlist_count');

                $notifier = $this->notificationDispatchService ?? app(NotificationDispatchService::class);
                DB::afterCommit(function () use ($notifier, $product, $user): void {
                    $notifier->notifyProductWishlisted($product, $user);
                });
            }

            $count = (int) Product::where('id', $product->id)->value('wishlist_count');

            return [
                'wishlisted'     => true,
                'message'        => 'Added to wishlist.',
                'wishlist_count' => $count,
            ];
        });

        $this->invalidateUserCache($user->id);

        return $result;
    }

    /**
     * Idempotently remove a single product from the user's wishlist (safe even if product was deactivated/deleted).
     */
    public function remove(User $user, string $productUuid): bool
    {
        $removed = DB::transaction(function () use ($user, $productUuid) {
            $product = Product::withTrashed()->where('uuid', $productUuid)->first();
            if (!$product) {
                return false;
            }

            $deleted = Wishlist::where('user_id', $user->id)
                ->where('product_id', $product->id)
                ->delete();

            if ($deleted > 0) {
                Product::withTrashed()
                    ->where('id', $product->id)
                    ->where('wishlist_count', '>', 0)
                    ->decrement('wishlist_count');
                return true;
            }

            return false;
        });

        if ($removed) {
            $this->invalidateUserCache($user->id);
        }

        return $removed;
    }

    /**
     * Clear all wishlist items for a user and keep products.wishlist_count accurate.
     */
    public function clear(User $user): int
    {
        $cleared = DB::transaction(function () use ($user) {
            $productIds = Wishlist::where('user_id', $user->id)
                ->pluck('product_id')
                ->all();

            if (empty($productIds)) {
                return 0;
            }

            $deletedCount = Wishlist::where('user_id', $user->id)->delete();

            if ($deletedCount > 0) {
                foreach (array_chunk($productIds, 200) as $chunk) {
                    Product::withTrashed()
                        ->whereIn('id', $chunk)
                        ->where('wishlist_count', '>', 0)
                        ->decrement('wishlist_count');
                }
            }

            return $deletedCount;
        });

        $this->invalidateUserCache($user->id);

        return $cleared;
    }
}
