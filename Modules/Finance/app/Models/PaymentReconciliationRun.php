<?php

namespace Modules\Finance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Traits\HasUuid;

class PaymentReconciliationRun extends Model
{
    use HasUuid;

    public const STATUS_BALANCED   = 'balanced';
    public const STATUS_MISMATCHED = 'mismatched';
    public const STATUS_FAILED     = 'failed';

    protected $fillable = [
        'provider',
        'settled_on',
        'source',
        'file_name',
        'provider_rows',
        'app_rows',
        'matched_rows',
        'mismatch_count',
        'status',
        'error',
        'run_by',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'settled_on'     => 'date',
        'provider_rows'  => 'integer',
        'app_rows'       => 'integer',
        'matched_rows'   => 'integer',
        'mismatch_count' => 'integer',
        'started_at'     => 'datetime',
        'finished_at'    => 'datetime',
    ];

    public function mismatches(): HasMany
    {
        return $this->hasMany(PaymentReconciliationMismatch::class, 'run_id');
    }

    public function isBalanced(): bool
    {
        return $this->status === self::STATUS_BALANCED;
    }
}
