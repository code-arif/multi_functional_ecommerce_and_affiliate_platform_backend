<?php

namespace Modules\Product\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Product\Console\ComputeCooccurrenceCommand;
use Nwidart\Modules\Support\ModuleServiceProvider;

class ProductServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'Product';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'product';

    /**
     * Command classes to register.
     *
     * @var string[]
     */
    protected array $commands = [
        ComputeCooccurrenceCommand::class,
    ];

    /**
     * Provider classes to register.
     *
     * @var string[]
     */
    protected array $providers = [
        EventServiceProvider::class,
        RouteServiceProvider::class,
    ];

    /**
     * Define module schedules.
     */
    protected function configureSchedules(Schedule $schedule): void
    {
        // Refresh "also bought" once a day, off-peak, so recommendations never
        // read a half-written graph.
        $schedule->command('search:cooccurrence')->dailyAt('03:10')->withoutOverlapping();
    }
}
