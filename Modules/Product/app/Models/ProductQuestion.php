<?php

namespace Modules\Product\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\HasUuid;
use Modules\Vendor\Models\Vendor;

class ProductQuestion extends Model
{
    use HasUuid, SoftDeletes;

    protected $fillable = [
        'product_id',
        'vendor_id',
        'user_id',
        'asker_name',
        'question',
        'answer',
        'answered_by',
        'answered_by_role',
        'answered_at',
        'response_seconds',
        'status',
        'helpful_count',
        'is_public',
    ];

    protected $casts = [
        'answered_at'      => 'datetime',
        'response_seconds' => 'integer',
        'helpful_count'    => 'integer',
        'is_public'        => 'boolean',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function answeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'answered_by');
    }

    public function votes(): HasMany
    {
        return $this->hasMany(ProductQuestionVote::class, 'question_id');
    }

    public function getWaitingSecondsAttribute(): ?int
    {
        if ($this->status !== 'pending' || !$this->created_at) {
            return null;
        }

        return max(0, (int) $this->created_at->diffInSeconds(now()));
    }
}
