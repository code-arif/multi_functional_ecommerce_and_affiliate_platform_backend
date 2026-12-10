<?php

namespace Modules\Support\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Support\Console\CheckSupportSlaCommand;
use Nwidart\Modules\Support\ModuleServiceProvider;

class SupportServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'Support';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'support';

    /**
     * Command classes to register.
     *
     * @var string[]
     */
    protected array $commands = [
        CheckSupportSlaCommand::class,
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
        // P5: first-response SLA sweep for the support queue.
        $schedule->command('support:check-sla')->everyFifteenMinutes()->withoutOverlapping();
    }
}
