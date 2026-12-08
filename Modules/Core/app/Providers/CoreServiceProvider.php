<?php

namespace Modules\Core\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Console\CheckAlertsCommand;
use Modules\Core\Console\PruneLogsCommand;
use Modules\Core\Console\SnapshotMetricsCommand;
use Modules\Core\Models\Setting;
use Modules\Core\Observers\SettingObserver;
use Modules\Core\Policies\DashboardPolicy;
use Modules\Core\Policies\ReportPolicy;
use Modules\Core\Policies\SettingPolicy;
use Nwidart\Modules\Support\ModuleServiceProvider;

class CoreServiceProvider extends ModuleServiceProvider
{
    /**
     * The name of the module.
     */
    protected string $name = 'Core';

    /**
     * The lowercase version of the module name.
     */
    protected string $nameLower = 'core';

    /**
     * Command classes to register.
     *
     * @var string[]
     */
    protected array $commands = [
        SnapshotMetricsCommand::class,
        PruneLogsCommand::class,
        CheckAlertsCommand::class,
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

    public function boot(): void
    {
        parent::boot();

        Setting::observe(SettingObserver::class);

        Gate::define('viewDashboard', [DashboardPolicy::class, 'view']);
        Gate::define('viewReports', [ReportPolicy::class, 'view']);
        Gate::define('viewSalesReports', [ReportPolicy::class, 'viewSales']);
        Gate::define('viewFinancialReports', [ReportPolicy::class, 'viewFinancial']);
        Gate::define('viewSettings', [SettingPolicy::class, 'viewAny']);
        Gate::define('updateSettings', [SettingPolicy::class, 'update']);
        Gate::define('uploadSettingFile', [SettingPolicy::class, 'uploadFile']);
    }

    /**
     * Define module schedules.
     *
     * @param $schedule
     */
    protected function configureSchedules(Schedule $schedule): void
    {
        // Freeze yesterday's operations numbers once a day, so the dashboard's
        // trend strip survives later order edits.
        $schedule->command('metrics:snapshot')->dailyAt('00:15')->withoutOverlapping();

        // P7: daily log channels rotate but never delete, so retention has to be
        // applied on a schedule. Idempotent: a file is picked only by the date in
        // its name, and the active file is never a candidate.
        $schedule->command('logs:prune')->dailyAt('02:30')->withoutOverlapping();

        // P7: evaluate the alert rules every hour and exit non-zero on a
        // critical, so whatever supervises the scheduler can react. `--notify`
        // stays opt-in because it needs a verified mailbox (ALERT_EMAIL).
        $schedule->command('alerts:check')->hourly()->withoutOverlapping();
    }
}
