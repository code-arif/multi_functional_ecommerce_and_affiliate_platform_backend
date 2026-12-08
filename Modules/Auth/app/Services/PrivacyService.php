<?php

namespace Modules\Auth\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Auth\Models\Address;
use Modules\Auth\Models\Device;
use Modules\Cart\Models\Wishlist;
use Modules\Orders\Models\Order;
use Modules\Reviews\Models\Review;

/**
 * P7 — privacy: what we hold about a person, and how to erase it.
 *
 * The export is the person's own data as plain JSON (no password hash, no
 * tokens, no internal secrets — `User::$hidden` and explicit column lists keep
 * those out). Erasure anonymises the account in place and soft-deletes it, so
 * order/invoice history stays referentially intact for accounting while the
 * person is no longer identifiable; direct-contact rows (addresses, devices,
 * wishlists) are deleted outright.
 */
class PrivacyService
{
    /**
     * Order states that mean money or goods are still moving.
     */
    public const OPEN_ORDER_STATUSES = [
        'pending',
        'confirmed',
        'processing',
        'ready_to_ship',
        'shipped',
        'out_for_delivery',
    ];

    /**
     * @return array<string, mixed>
     */
    public function export(User $user): array
    {
        return [
            'generated_at' => now()->toIso8601String(),
            'profile' => [
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'status' => $user->status,
                'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                'created_at' => $user->created_at?->toIso8601String(),
            ],
            'addresses' => Address::query()->where('user_id', $user->id)->get()->toArray(),
            'orders' => Order::query()
                ->where('user_id', $user->id)
                ->with('items:id,order_id,product_name,quantity,unit_price,subtotal')
                ->get()
                ->toArray(),
            'reviews' => Review::query()
                ->where('user_id', $user->id)
                ->get()
                ->toArray(),
            'wishlist' => Wishlist::query()
                ->where('user_id', $user->id)
                ->with('product:id,name,slug')
                ->get()
                ->toArray(),
        ];
    }

    /**
     * How many orders still need this account to exist.
     */
    public function openOrderCount(User $user): int
    {
        return Order::query()
            ->where('user_id', $user->id)
            ->whereIn('status', self::OPEN_ORDER_STATUSES)
            ->count();
    }

    /**
     * Anonymise and soft-delete the account, and revoke every session.
     */
    public function deleteAccount(User $user): void
    {
        DB::transaction(function () use ($user) {
            $user->tokens()->delete();

            Address::query()->where('user_id', $user->id)->delete();
            Device::query()->where('user_id', $user->id)->delete();
            Wishlist::query()->where('user_id', $user->id)->delete();

            $user->forceFill([
                'name' => 'Deleted customer',
                'email' => "deleted+{$user->id}@example.invalid",
                'phone' => null,
                'avatar' => null,
                'password' => bcrypt(Str::random(40)),
            ])->save();

            $user->delete();
        });
    }
}
