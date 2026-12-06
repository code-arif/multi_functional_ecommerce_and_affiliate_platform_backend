<?php

namespace Modules\Vendor\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Modules\Core\Traits\HasUuid;

class VendorStaffInvitation extends Model
{
    use HasUuid;

    protected $fillable = [
        'vendor_id',
        'email',
        'role',
        'permissions',
        'token_hash',
        'invited_by',
        'expires_at',
        'accepted_at',
        'accepted_by',
    ];

    protected $casts = [
        'permissions' => 'array',
        'expires_at'  => 'datetime',
        'accepted_at' => 'datetime',
    ];

    protected $hidden = [
        'token_hash',
    ];

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isPending(): bool
    {
        return $this->accepted_at === null && ! $this->isExpired();
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function inviter()
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function scopePending($query)
    {
        return $query->whereNull('accepted_at')->where('expires_at', '>', now());
    }
}
