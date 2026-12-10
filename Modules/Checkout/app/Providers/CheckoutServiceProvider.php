<?php

namespace Modules\Checkout\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Modules\Checkout\Console\PruneCheckoutIdempotencyKeysCommand;
use Modules\Checkout\Console\ReleaseExpiredPaymentReservationsCommand;
use Nwidart\Modules\Support\ModuleServiceProvider;

class CheckoutServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'Checkout';

    protected string $nameLower = 'checkout';

    protected array $commands = [
        PruneCheckoutIdempotencyKeysCommand::class,
        ReleaseExpiredPaymentReservationsCommand::class,
    ];

    protected array $providers = [
        RouteServiceProvider::class,
        EventServiceProvider::class,
    ];

    protected function configureSchedules(Schedule $schedule): void
    {
        $schedule->command('checkout:prune-idempotency-keys')
            ->dailyAt('01:15')
            ->withoutOverlapping();

        $schedule->command('checkout:release-unpaid-reservations')
            ->everyFifteenMinutes()
            ->withoutOverlapping();
    }
}
