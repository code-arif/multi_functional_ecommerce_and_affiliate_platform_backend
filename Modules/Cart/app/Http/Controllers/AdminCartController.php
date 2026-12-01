<?php

namespace Modules\Cart\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Cart\Models\Cart;
use Modules\Cart\Models\CartItem;
use Modules\Core\Traits\ApiResponse;
use Modules\Notifications\Models\NotificationLog;
use Modules\Notifications\Services\NotificationDispatchService;
use Modules\Vendor\Models\Vendor;

class AdminCartController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly NotificationDispatchService $notificationDispatchService
    ) {}

    /**
     * GET /api/v1/admin/carts
     * Monitor active & abandoned shopping carts with recovery value analytics.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $search = trim((string) $request->input('search', ''));
        $cartType = $request->input('cart_type', 'all'); // all | customer | guest
        $abandonment = $request->input('abandonment', 'all'); // all | active | abandoned_1h | abandoned_24h
        $vendorUuid = $request->input('vendor_uuid');
        $sort = $request->input('sort', 'latest_activity');

        $query = Cart::query()
            ->whereHas('items')
            ->with([
                'user:id,uuid,name,email,phone,avatar,status',
                'coupon:id,code,type,value',
                'items.product:id,uuid,vendor_id,name,slug,sku,thumbnail,price,sale_price,stock_quantity',
                'items.product.vendor:id,uuid,shop_name,slug',
                'items.product.vendors:id,uuid,shop_name,slug',
                'items.variant:id,uuid,sku,name',
            ]);

        if ($cartType === 'customer') {
            $query->whereNotNull('user_id');
        } elseif ($cartType === 'guest') {
            $query->whereNull('user_id');
        }

        $cutoff1h = now()->subHour();
        $cutoff24h = now()->subHours(24);

        if ($abandonment === 'active') {
            $query->whereRaw('COALESCE(last_activity_at, updated_at) >= ?', [$cutoff1h]);
        } elseif ($abandonment === 'abandoned_1h') {
            $query->whereRaw('COALESCE(last_activity_at, updated_at) < ?', [$cutoff1h]);
        } elseif ($abandonment === 'abandoned_24h') {
            $query->whereRaw('COALESCE(last_activity_at, updated_at) < ?', [$cutoff24h]);
        }

        if (!empty($vendorUuid)) {
            $vendorId = Vendor::where('uuid', $vendorUuid)->value('id');
            if ($vendorId) {
                $query->whereHas('items.product', function ($pq) use ($vendorId) {
                    $pq->where('vendor_id', $vendorId)
                        ->orWhereHas('vendors', fn ($vq) => $vq->where('vendors.id', $vendorId));
                });
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('session_id', 'like', "%{$search}%")
                    ->orWhere('coupon_code', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($uq) use ($search) {
                        $uq->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%");
                    })
                    ->orWhereHas('items.product', function ($pq) use ($search) {
                        $pq->where('name', 'like', "%{$search}%")
                            ->orWhere('sku', 'like', "%{$search}%")
                            ->orWhereHas('vendor', fn ($vq) => $vq->where('shop_name', 'like', "%{$search}%"));
                    });
            });
        }

        match ($sort) {
            'highest_value' => $query->withSum('items as items_total_sum', 'total_price')
                ->orderByDesc('items_total_sum')
                ->orderByDesc('updated_at'),
            'most_items'    => $query->withSum('items as items_qty_sum', 'quantity')
                ->orderByDesc('items_qty_sum')
                ->orderByDesc('updated_at'),
            'oldest'        => $query->orderByRaw('COALESCE(last_activity_at, updated_at) ASC'),
            default         => $query->orderByRaw('COALESCE(last_activity_at, updated_at) DESC'),
        };

        $paginator = $query->paginate($perPage);

        $rows = collect($paginator->items())->map(function (Cart $cart) use ($cutoff1h, $cutoff24h) {
            $activityAt = $cart->last_activity_at ?? $cart->updated_at;
            return [
                'uuid'             => $cart->uuid,
                'is_guest'         => $cart->user_id === null,
                'session_id'       => $cart->session_id,
                'coupon_code'      => $cart->coupon_code,
                'discount_amount'  => (float) $cart->discount_amount,
                'subtotal'         => (float) $cart->subtotal,
                'total'            => (float) $cart->total,
                'item_count'       => (int) $cart->item_count,
                'is_abandoned_1h'  => $activityAt ? $activityAt->lt($cutoff1h) : false,
                'is_abandoned_24h' => $activityAt ? $activityAt->lt($cutoff24h) : false,
                'last_activity_at' => $activityAt?->toIso8601String(),
                'user'             => $cart->user ? [
                    'uuid'  => $cart->user->uuid,
                    'name'  => $cart->user->name,
                    'email' => $cart->user->email,
                    'phone' => $cart->user->phone,
                ] : null,
                'items'            => $cart->items->map(function ($item) {
                    $vendor = $item->product?->vendor ?? $item->product?->vendors?->first();
                    return [
                        'uuid'         => $item->uuid,
                        'quantity'     => (int) $item->quantity,
                        'unit_price'   => (float) $item->unit_price,
                        'total_price'  => (float) ($item->total_price ?? $item->total),
                        'product_name' => $item->product?->name ?? 'Unavailable Product',
                        'product_sku'  => $item->variant?->sku ?? $item->product?->sku,
                        'variant_name' => $item->variant?->name,
                        'thumbnail'    => $item->product?->thumbnail_url,
                        'vendor_name'  => $vendor?->shop_name ?? 'Platform Catalog',
                    ];
                })->values(),
            ];
        })->values();

        // Single aggregate pass over non-empty carts for dashboard KPI cards
        $agg = DB::table('carts')
            ->join('cart_items', 'carts.id', '=', 'cart_items.cart_id')
            ->selectRaw("
                COUNT(DISTINCT carts.id) as active_carts,
                COUNT(DISTINCT CASE WHEN carts.user_id IS NOT NULL THEN carts.id END) as customer_carts,
                COUNT(DISTINCT CASE WHEN carts.user_id IS NULL THEN carts.id END) as guest_carts,
                COUNT(DISTINCT CASE WHEN COALESCE(carts.last_activity_at, carts.updated_at) < ? THEN carts.id END) as abandoned_24h_count,
                COALESCE(SUM(cart_items.total_price), 0) as potential_revenue,
                COALESCE(SUM(CASE WHEN COALESCE(carts.last_activity_at, carts.updated_at) < ? THEN cart_items.total_price ELSE 0 END), 0) as abandoned_revenue
            ", [$cutoff24h, $cutoff24h])
            ->first();

        $vendors = Vendor::query()->select(['uuid', 'shop_name'])->orderBy('shop_name')->get();

        return response()->json([
            'success' => true,
            'message' => 'Admin carts retrieved successfully.',
            'data'    => $rows,
            'summary' => [
                'active_carts'        => (int) ($agg->active_carts ?? 0),
                'customer_carts'      => (int) ($agg->customer_carts ?? 0),
                'guest_carts'         => (int) ($agg->guest_carts ?? 0),
                'abandoned_24h_count' => (int) ($agg->abandoned_24h_count ?? 0),
                'potential_revenue'   => round((float) ($agg->potential_revenue ?? 0), 2),
                'abandoned_revenue'   => round((float) ($agg->abandoned_revenue ?? 0), 2),
            ],
            'vendors' => $vendors,
            'meta'    => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
            ],
        ]);
    }

    /**
     * POST /api/v1/admin/carts/{uuid}/notify
     * Dispatch a recovery reminder to a registered customer with items in cart.
     */
    public function notifyCustomer(Request $request, string $uuid): JsonResponse
    {
        $cart = Cart::with('user', 'items.product')->where('uuid', $uuid)->first();
        if (!$cart) {
            return $this->errorResponse('Cart not found.', null, 404);
        }

        if (!$cart->user) {
            return $this->errorResponse('Guest carts without a customer account cannot receive reminders.', null, 422);
        }

        $validated = $request->validate([
            'channel' => 'nullable|in:in_app,email,both',
            'title'   => 'required|string|max:160',
            'message' => 'required|string|max:2000',
        ]);

        $channel = $validated['channel'] ?? 'both';

        $log = $this->dispatchCartReminder(
            cart: $cart,
            sender: $request->user(),
            channel: $channel,
            rawTitle: $validated['title'],
            rawMessage: $validated['message'],
        );

        return $this->successResponse([
            'log_uuid'    => $log->uuid,
            'status'      => $log->status,
            'in_app_sent' => (bool) $log->in_app_sent,
            'email_sent'  => (bool) $log->email_sent,
        ], 'Cart recovery notification sent to customer.');
    }

    /**
     * POST /api/v1/admin/carts/bulk-notify
     * Dispatch recovery reminders (in-app + email) to multiple registered customer carts.
     */
    public function bulkNotify(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'cart_uuids'   => 'required|array|min:1|max:200',
            'cart_uuids.*' => 'required|string',
            'channel'      => 'nullable|in:in_app,email,both',
            'title'        => 'required|string|max:160',
            'message'      => 'required|string|max:2000',
        ]);

        $channel = $validated['channel'] ?? 'both';
        $uuids = array_values(array_unique($validated['cart_uuids']));

        $carts = Cart::with('user', 'items.product')
            ->whereIn('uuid', $uuids)
            ->get();

        if ($carts->isEmpty()) {
            return $this->errorResponse('No matching carts found.', null, 404);
        }

        $sentCount = 0;
        $inAppCount = 0;
        $emailCount = 0;
        $skippedGuestCount = 0;
        $failedCount = 0;

        foreach ($carts as $cart) {
            if (!$cart->user) {
                $skippedGuestCount++;
                continue;
            }

            $log = $this->dispatchCartReminder(
                cart: $cart,
                sender: $request->user(),
                channel: $channel,
                rawTitle: $validated['title'],
                rawMessage: $validated['message'],
            );

            if ($log->status === 'failed') {
                $failedCount++;
            } else {
                $sentCount++;
            }
            if ($log->in_app_sent) {
                $inAppCount++;
            }
            if ($log->email_sent) {
                $emailCount++;
            }
        }

        if ($sentCount === 0 && $failedCount === 0 && $skippedGuestCount > 0) {
            return $this->errorResponse(
                'Selected carts belong to guest sessions without customer accounts.',
                null,
                422
            );
        }

        return $this->successResponse([
            'sent_count'          => $sentCount,
            'in_app_count'        => $inAppCount,
            'email_count'         => $emailCount,
            'skipped_guest_count' => $skippedGuestCount,
            'failed_count'        => $failedCount,
            'channel'             => $channel,
        ], "Cart recovery reminder dispatched to {$sentCount} customer(s).");
    }

    private function dispatchCartReminder(
        Cart $cart,
        ?User $sender,
        string $channel,
        string $rawTitle,
        string $rawMessage
    ): NotificationLog {
        $firstProduct = $cart->items->first()?->product;
        $replacements = [
            '{name}'  => $cart->user->name ?: 'Customer',
            '{count}' => (string) $cart->item_count,
            '{total}' => number_format((float) $cart->total, 2),
        ];

        $title = strtr($rawTitle, $replacements);
        $message = strtr($rawMessage, $replacements);

        return $this->notificationDispatchService->sendToCustomer(
            recipient: $cart->user,
            payload: [
                'title'      => $title,
                'message'    => $message,
                'channel'    => $channel,
                'type'       => 'cart',
                'action_url' => '/cart',
                'meta'       => [
                    'cart_uuid'  => $cart->uuid,
                    'item_count' => $cart->item_count,
                    'subtotal'   => $cart->subtotal,
                    'total'      => $cart->total,
                ],
            ],
            sender: $sender,
            product: $firstProduct,
            context: 'abandoned_cart_recovery'
        );
    }

    /**
     * DELETE /api/v1/admin/carts/{uuid}
     * Remove an abandoned/stale cart entry.
     */
    public function destroy(string $uuid): JsonResponse
    {
        $cart = Cart::where('uuid', $uuid)->first();
        if (!$cart) {
            return $this->errorResponse('Cart not found.', null, 404);
        }

        $cart->items()->delete();
        $cart->delete();

        return $this->successResponse(null, 'Cart deleted successfully.');
    }

    /**
     * POST /api/v1/admin/carts/bulk-delete
     * Purge multiple selected active/abandoned carts cleanly in a single transaction.
     */
    public function bulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'cart_uuids'   => 'required|array|min:1|max:200',
            'cart_uuids.*' => 'required|string',
        ]);

        $uuids = array_values(array_unique($validated['cart_uuids']));
        $cartIds = Cart::whereIn('uuid', $uuids)->pluck('id');

        if ($cartIds->isEmpty()) {
            return $this->errorResponse('No matching carts found.', null, 404);
        }

        $deletedCount = DB::transaction(function () use ($cartIds) {
            CartItem::whereIn('cart_id', $cartIds)->delete();
            return Cart::whereIn('id', $cartIds)->delete();
        });

        return $this->successResponse(
            ['deleted_count' => $deletedCount],
            "{$deletedCount} cart(s) deleted successfully."
        );
    }
}
