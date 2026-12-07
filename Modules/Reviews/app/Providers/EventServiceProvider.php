<?php

namespace Modules\Reviews\Providers;

use Modules\Orders\Models\Order;
use Modules\Reviews\Models\Review;
use Modules\Reviews\Observers\OrderReviewVerificationObserver;
use Modules\Reviews\Policies\ReviewPolicy;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    protected $policies = [
        Review::class => ReviewPolicy::class,
    ];

    public function boot(): void
    {
        parent::boot();

        // Watched on the model rather than the status event so the badge is correct
        // however the order was delivered (admin, shipment sync, courier webhook) and
        // even when customer notifications are suppressed.
        Order::observe(OrderReviewVerificationObserver::class);
    }
}
