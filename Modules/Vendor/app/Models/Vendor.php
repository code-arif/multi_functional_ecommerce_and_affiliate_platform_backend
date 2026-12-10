<?php

namespace Modules\Vendor\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\HasUuid;
use Modules\Orders\Models\Order;
use Modules\Product\Models\Product;
use Modules\Product\Models\VendorProductPrice;
use Modules\Vendor\Database\Factories\VendorFactory;

class Vendor extends Model
{
    use HasFactory, SoftDeletes;
    use HasUuid;

    protected static function newFactory(): VendorFactory
    {
        return VendorFactory::new();
    }

    protected $fillable = [
        'user_id',
        'shop_name',
        'slug',
        'email',
        'phone',
        'description',
        'logo',
        'banner',
        'status',
        'commission_rate',
        'commission_type',
        'wallet_balance',
        'total_earned',
        'total_withdrawn',
        'followers_count',
        'approved_at',
        'approved_by',
        'rejection_reason',
    ];

    protected $casts = [
        'commission_rate' => 'decimal:2',
        'wallet_balance' => 'decimal:2',
        'total_earned' => 'decimal:2',
        'total_withdrawn' => 'decimal:2',
        'followers_count' => 'integer',
        'approved_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function profile(): HasOne
    {
        return $this->hasOne(VendorProfile::class);
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(VendorAddress::class);
    }

    public function bankAccounts(): HasMany
    {
        return $this->hasMany(VendorBankAccount::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(VendorDocument::class);
    }

    public function staff(): HasMany
    {
        return $this->hasMany(VendorStaff::class);
    }

    public function walletTransactions(): HasMany
    {
        return $this->hasMany(VendorWalletTransaction::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function vendorProductPrices(): HasMany
    {
        return $this->hasMany(VendorProductPrice::class);
    }

    public function followers(): HasMany
    {
        return $this->hasMany(VendorFollower::class);
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    public function scopeApproved($query)
    {
        return $query->whereIn('status', ['active']);
    }

    public function getIsActiveAttribute(): bool
    {
        return $this->status === 'active';
    }

    public function getIsPendingAttribute(): bool
    {
        return $this->status === 'pending';
    }

    public function getLogoUrlAttribute(): ?string
    {
        if (! $this->logo) {
            return null;
        }

        return str_starts_with($this->logo, 'http') ? $this->logo : asset('storage/'.$this->logo);
    }

    public function getBannerUrlAttribute(): ?string
    {
        if (! $this->banner) {
            return null;
        }

        return str_starts_with($this->banner, 'http') ? $this->banner : asset('storage/'.$this->banner);
    }
}
