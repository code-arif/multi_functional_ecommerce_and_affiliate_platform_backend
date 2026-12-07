<?php

namespace Modules\Orders\Console;

use Illuminate\Console\Command;
use Modules\Orders\Services\OrderSlaService;

class CheckOrderSlaCommand extends Command
{
    protected $signature = 'orders:check-sla {--auto-cancel : Auto-cancel stale pending orders beyond grace period}';

    protected $description = 'Flag SLA-breached marketplace orders and optionally auto-cancel expired pending orders.';

    public function handle(OrderSlaService $slaService): int
    {
        $result = $slaService->evaluate((bool) $this->option('auto-cancel'));

        $this->info("SLA Check completed: {$result['flagged_count']} flagged, {$result['notified_count']} notifications sent, {$result['auto_cancelled_count']} auto-cancelled.");

        return self::SUCCESS;
    }
}
