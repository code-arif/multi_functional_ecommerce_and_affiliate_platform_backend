<?php

namespace Modules\Support\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Modules\Notifications\Notifications\TicketSlaBreachNotification;
use Modules\Support\Models\Ticket;

/**
 * First-response SLA for support tickets.
 *
 * The clock starts when the ticket is opened and stops on the first agent reply;
 * `support:check-sla` flags the ones that ran out and notifies the assignee.
 */
class SupportSlaService
{
    /** Hours allowed before the first agent reply, per priority. */
    public const HOURS = [
        'urgent' => 1,
        'high' => 4,
        'normal' => 24,
        'medium' => 24,
        'low' => 48,
    ];

    public function hoursFor(string $priority): int
    {
        return self::HOURS[$priority] ?? self::HOURS['normal'];
    }

    public function dueAtFor(string $priority, ?\DateTimeInterface $openedAt = null): CarbonInterface
    {
        return Carbon::instance($openedAt ?? now())
            ->addHours($this->hoursFor($priority));
    }

    /** Called when an agent does the first reply; later replies are ignored. */
    public function markFirstResponse(Ticket $ticket): void
    {
        if ($ticket->first_responded_at !== null) {
            return;
        }

        $ticket->forceFill(['first_responded_at' => now()])->save();
    }

    /**
     * @return int number of tickets flagged
     */
    public function flagBreaches(): int
    {
        $overdue = Ticket::query()
            ->whereNull('first_responded_at')
            ->whereNull('sla_breached_at')
            ->whereNotNull('first_response_due_at')
            ->where('first_response_due_at', '<', now())
            ->whereNotIn('status', ['closed', 'resolved'])
            ->get();

        foreach ($overdue as $ticket) {
            $ticket->forceFill(['sla_breached_at' => now()])->save();

            // The assignee owns the escalation; unassigned tickets wait in the
            // breached filter until someone picks them up.
            $ticket->assignedTo?->notify(
                new TicketSlaBreachNotification($ticket)
            );
        }

        return $overdue->count();
    }
}
