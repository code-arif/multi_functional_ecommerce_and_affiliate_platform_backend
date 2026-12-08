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

        // P7: a cron entry never sees the command's exit code, so the scheduled
        // run has to deliver the alarm itself. With a mailbox configured it
        // sends the firing rules (`--notify`, one mail per repeat window) and
        // Laravel emails the run's output if it still fails; without one the
        // run only writes the alarm to the log and the scheduler output.
        $recipient = config('ecommerce.alerts.recipient');
        $hasRecipient = is_string($recipient) && $recipient !== '';

        $alerts = $schedule->command($hasRecipient ? 'alerts:check --notify' : 'alerts:check')
            ->hourly()
            ->withoutOverlapping();

        if ($hasRecipient) {
            $alerts->emailOutputOnFailure($recipient);
        }
    }
}
