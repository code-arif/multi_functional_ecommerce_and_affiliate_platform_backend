<?php

namespace Modules\Finance\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Modules\Finance\Listeners\CalculateCommissionOnDelivered;
use Modules\Orders\Events\OrderStatusUpdated;

class EventServiceProvider extends ServiceProvider
{
    protected $listen = [
        OrderStatusUpdated::class => [
            CalculateCommissionOnDelivered::class,
        ],
    ];

    public function boot(): void
    {
        parent::boot();
    }
}
