<?php

namespace Modules\Notifications\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Support\Models\Ticket;

/**
 * P5 — a support ticket missed its first-response SLA.
 *
 * Sent to the assignee by `support:check-sla`, once per breach.
 */
class TicketSlaBreachNotification extends Notification
{
    use Queueable;

    public function __construct(public Ticket $ticket) {}

    public function via($notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Support SLA breached: {$this->ticket->ticket_number}")
            ->line("Ticket {$this->ticket->ticket_number} ({$this->ticket->priority}) has not had a first reply.")
            ->line("Subject: {$this->ticket->subject}")
            ->action('Open the ticket', config('app.url') . "/admin/support/tickets/{$this->ticket->uuid}");
    }

    public function toArray($notifiable): array
    {
        return [
            'type'          => 'support.sla_breach',
            'ticket_uuid'   => $this->ticket->uuid,
            'ticket_number' => $this->ticket->ticket_number,
            'priority'      => $this->ticket->priority,
            'subject'       => $this->ticket->subject,
            'due_at'        => optional($this->ticket->first_response_due_at)->toIso8601String(),
        ];
    }
}
