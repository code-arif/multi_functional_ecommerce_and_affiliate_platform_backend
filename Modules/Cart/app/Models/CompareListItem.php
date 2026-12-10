<?php

namespace Modules\Cart\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Traits\HasUuid;
use Modules\Product\Models\Product;

class CompareListItem extends Model
{
    use HasUuid;

    protected $table = 'compare_list_items';

    protected $fillable = [
        'compare_list_id',
        'product_id',
    ];

    public function compareList(): BelongsTo
    {
        return $this->belongsTo(CompareList::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
