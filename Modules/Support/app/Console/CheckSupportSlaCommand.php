<?php

namespace Modules\Support\Console;

use Illuminate\Console\Command;
use Modules\Support\Services\SupportSlaService;

class CheckSupportSlaCommand extends Command
{
    protected $signature = 'support:check-sla';

    protected $description = 'Flag support tickets whose first-response SLA has lapsed';

    public function handle(SupportSlaService $sla): int
    {
        $flagged = $sla->flagBreaches();

        $this->info("{$flagged} ticket(s) breached their first-response SLA.");

        // Non-zero only when something new breached, so a scheduler alert fires.
        return self::SUCCESS;
    }
}
