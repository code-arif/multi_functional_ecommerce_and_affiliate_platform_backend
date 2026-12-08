<?php

namespace Modules\Product\Models;

use Illuminate\Database\Eloquent\Model;

class ProductCooccurrence extends Model
{
    protected $table = 'product_cooccurrence';

    protected $fillable = [
        'product_id',
        'related_product_id',
        'score',
        'computed_at',
    ];

    protected $casts = [
        'score' => 'float',
        'computed_at' => 'datetime',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function relatedProduct()
    {
        return $this->belongsTo(Product::class, 'related_product_id');
    }
}
