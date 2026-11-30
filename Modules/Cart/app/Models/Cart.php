<?php

namespace Modules\Cart\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Modules\Core\Traits\HasUuid;
use Modules\Promotions\Models\Coupon;

class Cart extends Model
{
    use HasUuid;

    protected $fillable = [
        'user_id',
        'session_id',
        'coupon_id',
        'coupon_code',
        'discount_amount',
        'notes',
        'expires_at',
        'last_activity_at',
    ];

    protected $casts = [
        'discount_amount'  => 'decimal:2',
        'expires_at'       => 'datetime',
        'last_activity_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (Cart $cart) {
            if (empty($cart->session_id)) {
                $cart->session_id = Str::random(40);
            }
            if (empty($cart->last_activity_at)) {
                $cart->last_activity_at = now();
            }
        });
    }

    public function items(): HasMany
    {
        return $this->hasMany(CartItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function scopeAbandoned(Builder $query, int $minutes = 60): Builder
    {
        return $query
            ->whereHas('items')
            ->where(function (Builder $q) use ($minutes) {
                $cutoff = now()->subMinutes($minutes);
                $q->where('last_activity_at', '<', $cutoff)
                    ->orWhere(function (Builder $sub) use ($cutoff) {
                        $sub->whereNull('last_activity_at')->where('updated_at', '<', $cutoff);
                    });
            });
    }

    public function getSubtotalAttribute(): float
    {
        return round((float) $this->items->sum(fn ($item) => (float) ($item->total_price ?? $item->total)), 2);
    }

    public function getTotalAttribute(): float
    {
        return round(max(0.0, $this->subtotal - (float) ($this->discount_amount ?? 0)), 2);
    }

    public function getItemCountAttribute(): int
    {
        return (int) $this->items->sum('quantity');
    }

    public function getIsEmptyAttribute(): bool
    {
        return $this->items->isEmpty();
    }
}
