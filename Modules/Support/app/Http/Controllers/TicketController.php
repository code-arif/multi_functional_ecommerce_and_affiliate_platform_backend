<?php

namespace Modules\Support\Http\Controllers;

use Modules\Support\Models\Ticket;
use Modules\Support\Models\TicketMessage;
use Modules\Support\Transformers\TicketResource;
use Modules\Support\Transformers\TicketMessageResource;
use Modules\Support\Http\Requests\StoreTicketRequest;
use Modules\Support\Http\Requests\AddTicketMessageRequest;
use Modules\Support\Http\Requests\UpdateTicketStatusRequest;
use Modules\Core\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TicketController
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $tickets = Ticket::with(['user', 'assignedTo'])
            ->when(!$request->user()->isAdmin(), fn($q) => $q->byUser($request->user()->id))
            ->when($request->status, fn($q) => $q->byStatus($request->status))
            ->when($request->priority, fn($q) => $q->byPriority($request->priority))
            ->when($request->category, fn($q) => $q->byCategory($request->category))
            // Support ops (P5): assignment and first-response filters.
            ->when($request->assigned_to, fn($q) => $q->where('assigned_to', $request->assigned_to))
            ->when($request->boolean('unassigned'), fn($q) => $q->whereNull('assigned_to'))
            ->when($request->boolean('breached'), fn($q) => $q->breached())
            ->when($request->boolean('awaiting_first_response'), fn($q) => $q->awaitingFirstResponse())
            ->latest()
            ->paginate($request->per_page ?? 20);

        return $this->paginatedResponse(TicketResource::collection($tickets));
    }

    public function store(StoreTicketRequest $request): JsonResponse
    {
        $ticket = Ticket::create([
            'ticket_number' => Ticket::generateTicketNumber(),
            'user_id'       => $request->user()->id,
            'order_id'      => $request->order_uuid ? \Modules\Orders\Models\Order::findByUuidOrFail($request->order_uuid)->id : null,
            'category'      => $request->category,
            'subject'       => $request->subject,
            'description'   => $request->description,
            'priority'      => $request->priority ?? 'medium',
            'status'        => 'open',
        ]);

        // The first-response clock runs from the moment the ticket is opened.
        $ticket->forceFill([
            'first_response_due_at' => app(\Modules\Support\Services\SupportSlaService::class)
                ->dueAtFor($ticket->priority, $ticket->created_at),
        ])->save();

        return $this->createdResponse(
            new TicketResource($ticket->load('user')),
            'Ticket created.'
        );
    }

    public function show(Ticket $ticket, Request $request): JsonResponse
    {
        if (!$request->user()->isAdmin() && $request->user()->id !== $ticket->user_id) {
            return $this->errorResponse('Forbidden.', null, 403);
        }

        $ticket->load(['messages.user', 'user', 'assignedTo']);
        return $this->successResponse(new TicketResource($ticket));
    }

    public function addMessage(Ticket $ticket, AddTicketMessageRequest $request): JsonResponse
    {
        if (!$request->user()->isAdmin() && $request->user()->id !== $ticket->user_id) {
            return $this->errorResponse('Forbidden.', null, 403);
        }

        if ($ticket->isClosed()) {
            return $this->errorResponse('Cannot add messages to a closed ticket.', null, 400);
        }

        $message = $ticket->messages()->create([
            'user_id'        => $request->user()->id,
            'message'        => $request->message,
            'attachments'    => $request->attachments,
            'is_staff_reply' => $request->user()->isAdmin(),
        ]);

        // Reopen if customer replies to resolved ticket
        if ($ticket->isResolved() && !$request->user()->isAdmin()) {
            $ticket->update(['status' => 'open']);
        }

        // Auto set to in_progress when admin replies
        if ($ticket->status === 'open' && $request->user()->isAdmin()) {
            $ticket->update(['status' => 'in_progress']);
        }

        // Stop the first-response clock (later replies do not reset it).
        if ($request->user()->isAdmin()) {
            app(\Modules\Support\Services\SupportSlaService::class)->markFirstResponse($ticket);
        }

        return $this->createdResponse(
            new TicketMessageResource($message->load('user')),
            'Message added.'
        );
    }

    public function updateStatus(Ticket $ticket, UpdateTicketStatusRequest $request): JsonResponse
    {
        if (!$request->user()->isAdmin()) {
            return $this->errorResponse('Forbidden.', null, 403);
        }

        $data = ['status' => $request->status];

        if (in_array($request->status, ['resolved', 'closed'])) {
            $data['resolved_at'] = now();
        }

        $ticket->update($data);

        return $this->successResponse(
            new TicketResource($ticket->fresh()->load('user')),
            "Ticket {$request->status}."
        );
    }

    /** Hand a ticket to an agent (null unassigns it). */
    public function assign(Request $request, Ticket $ticket): JsonResponse
    {
        $validated = $request->validate([
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $ticket->update(['assigned_to' => $validated['assigned_to'] ?? null]);

        return $this->successResponse(
            new TicketResource($ticket->fresh()->load(['user', 'assignedTo'])),
            'Ticket assignment updated.',
        );
    }

    /** Change priority and move the SLA clock with it. */
    public function updatePriority(Request $request, Ticket $ticket): JsonResponse
    {
        $validated = $request->validate([
            'priority' => ['required', 'in:low,normal,medium,high,urgent'],
        ]);

        $sla = app(\Modules\Support\Services\SupportSlaService::class);

        $ticket->update([
            'priority' => $validated['priority'],
            // An unanswered ticket gets the new deadline; a answered one keeps its history.
            'first_response_due_at' => $ticket->first_responded_at
                ? $ticket->first_response_due_at
                : $sla->dueAtFor($validated['priority'], $ticket->created_at),
            'sla_breached_at' => null,
        ]);

        return $this->successResponse(
            new TicketResource($ticket->fresh()->load(['user', 'assignedTo'])),
            'Ticket priority updated.',
        );
    }
}
