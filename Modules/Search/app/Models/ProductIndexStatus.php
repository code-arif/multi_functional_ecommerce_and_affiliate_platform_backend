<?php

namespace Modules\Search\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\Product\Models\Product;

class ProductIndexStatus extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_INDEXED = 'indexed';

    public const STATUS_FAILED = 'failed';

    protected $table = 'product_index_status';

    protected $fillable = [
        'product_id',
        'status',
        'indexed_at',
        'error',
    ];

    protected $casts = [
        'indexed_at' => 'datetime',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
