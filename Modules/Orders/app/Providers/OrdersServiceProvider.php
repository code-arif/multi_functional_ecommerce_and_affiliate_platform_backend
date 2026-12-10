<?php

namespace Modules\Orders\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Orders\Console\CheckOrderSlaCommand;
use Nwidart\Modules\Support\ModuleServiceProvider;

class OrdersServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'Orders';

    protected string $nameLower = 'orders';

    protected array $commands = [
        CheckOrderSlaCommand::class,
    ];

    protected array $providers = [
        EventServiceProvider::class,
        RouteServiceProvider::class,
    ];

    protected function configureSchedules(Schedule $schedule): void
    {
        $schedule->command('orders:check-sla')->hourly()->withoutOverlapping();
    }
}
