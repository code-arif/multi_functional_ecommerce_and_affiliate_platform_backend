<?php

namespace Modules\Core\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Console\BackupDatabaseCommand;
use Modules\Core\Console\CheckAlertsCommand;
use Modules\Core\Console\FetchBackupCommand;
use Modules\Core\Console\PruneLogsCommand;
use Modules\Core\Console\RotateBackupKeyCommand;
use Modules\Core\Console\SnapshotMetricsCommand;
use Modules\Core\Console\VerifyBackupCommand;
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
        BackupDatabaseCommand::class,
        VerifyBackupCommand::class,
        FetchBackupCommand::class,
        RotateBackupKeyCommand::class,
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

        $recipient = config('ecommerce.alerts.recipient');
        $hasRecipient = is_string($recipient) && $recipient !== '';

        // P7: a backup nobody restores is a hope, so the nightly pair writes one
        // and then proves it can be restored, comparing row counts in the
        // throwaway database named by BACKUP_VERIFY_DATABASE.
        if (config('ecommerce.backups.enabled', true)) {
            $schedule->command('backups:create')->dailyAt('01:30')->withoutOverlapping();

            $verify = $schedule->command(
                config('ecommerce.backups.verify_database') ? 'backups:verify --restore' : 'backups:verify',
            )->dailyAt('03:00')->withoutOverlapping();

            if ($hasRecipient) {
                $verify->emailOutputOnFailure($recipient);
            }

            // The off-site copy is what survives this machine, so it gets its own
            // drill: download, decrypt, then a real restore of the remote object.
            if (config('ecommerce.backups.offsite.disk')) {
                $offsiteVerify = $schedule->command(
                    config('ecommerce.backups.verify_database')
                        ? 'backups:verify --offsite --restore'
                        : 'backups:verify --offsite',
                )->dailyAt('03:30')->withoutOverlapping();

                if ($hasRecipient) {
                    $offsiteVerify->emailOutputOnFailure($recipient);
                }
            }
        }

        // P7: a cron entry never sees the command's exit code, so the scheduled
        // run has to deliver the alarm itself. With a mailbox configured it
        // sends the firing rules (`--notify`, one mail per repeat window) and
        // Laravel emails the run's output if it still fails; without one the
        // run only writes the alarm to the log and the scheduler output.
        $alerts = $schedule->command($hasRecipient ? 'alerts:check --notify' : 'alerts:check')
            ->hourly()
            ->withoutOverlapping();

        if ($hasRecipient) {
            $alerts->emailOutputOnFailure($recipient);
        }
    }
}
