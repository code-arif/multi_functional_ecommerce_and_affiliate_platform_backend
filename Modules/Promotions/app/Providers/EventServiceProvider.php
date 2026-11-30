<?php

namespace Modules\Promotions\Providers;

use Modules\Promotions\Models\Coupon;
use Modules\Promotions\Models\Promotion;
use Modules\Promotions\Policies\CouponPolicy;
use Modules\Promotions\Policies\PromotionPolicy;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    protected $policies = [
        Promotion::class => PromotionPolicy::class,
        Coupon::class    => CouponPolicy::class,
    ];

    protected $listen = [
        // Future: PromotionApplied::class => [NotifyUser::class],
    ];

    public function boot(): void
    {
        parent::boot();
    }
}
