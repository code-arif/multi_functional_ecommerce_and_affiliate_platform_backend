<?php

namespace Modules\Finance\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Finance\Console\ReconcilePaymentsCommand;
use Modules\Finance\Console\VerifyWalletsCommand;
use Nwidart\Modules\Support\ModuleServiceProvider;

class FinanceServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'Finance';

    protected string $nameLower = 'finance';

    protected array $commands = [
        VerifyWalletsCommand::class,
        ReconcilePaymentsCommand::class,
    ];

    protected array $providers = [
        RouteServiceProvider::class,
        EventServiceProvider::class,
    ];

    protected function configureSchedules(Schedule $schedule): void
    {
        // Read-only nightly reconciliation; drift is surfaced by a non-zero exit.
        $schedule->command('finance:verify-wallets')->dailyAt('03:00')->withoutOverlapping();

        // Settlement reconciliation for the previous day. Runs whether or not
        // an export was dropped; a missing file is a no-op, not a failure.
        $schedule->command('finance:reconcile --provider=sslcommerz')
            ->dailyAt('04:00')
            ->withoutOverlapping();
    }
}
