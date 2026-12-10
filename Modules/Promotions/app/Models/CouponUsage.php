<?php

namespace Modules\Promotions\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Modules\Core\Traits\HasUuid;
use Modules\Orders\Models\Order;

class CouponUsage extends Model
{
    use HasUuid;

    protected $fillable = ['coupon_id', 'user_id', 'order_id', 'group_id', 'discount_amount'];

    protected $casts = [
        'discount_amount' => 'decimal:2',
    ];

    public function coupon()
    {
        return $this->belongsTo(Coupon::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
