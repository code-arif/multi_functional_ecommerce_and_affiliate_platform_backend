<?php

namespace Modules\Support\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\RBAC\Database\Seeders\RBACSeeder;
use Modules\Support\Models\CannedResponse;
use Modules\Support\Models\Ticket;
use Tests\TestCase;

/**
 * P5 — support operations: assignment, priority, first-response SLA and
 * canned responses.
 */
class SupportOperationsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $agent;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RBACSeeder::class);

        $this->admin = $this->user('Admin', 'admin-support@example.com', 'super-admin');
        $this->agent = $this->user('Agent', 'agent-support@example.com', 'support');
        $this->customer = $this->user('Customer', 'customer-support@example.com', 'customer');
    }

    private function user(string $name, string $email, string $role): User
    {
        $user = User::create([
            'name'     => $name,
            'email'    => $email,
            'phone'    => '+88017' . mt_rand(10000000, 99999999),
            'password' => Hash::make('password'),
            'status'   => 'active',
        ]);

        $user->assignRole($role);

        return $user;
    }

    private function ticket(array $overrides = []): Ticket
    {
        return Ticket::create(array_merge([
            'ticket_number' => Ticket::generateTicketNumber(),
            'user_id'       => $this->customer->id,
            'category'      => 'order',
            'subject'       => 'Where is my order?',
            'description'   => 'Still waiting.',
            'priority'      => 'medium',
            'status'        => 'open',
        ], $overrides));
    }

    public function test_a_new_ticket_gets_a_first_response_deadline_from_its_priority(): void
    {
        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/support/tickets', [
                'category'    => 'order',
                'subject'     => 'Urgent problem',
                'description' => 'Broken item',
                'priority'    => 'urgent',
            ])
            ->assertCreated();

        $ticket = Ticket::query()->latest('id')->firstOrFail();

        $this->assertNotNull($ticket->first_response_due_at);
        $this->assertSame(1, (int) $ticket->created_at->diffInHours($ticket->first_response_due_at));
    }

    public function test_an_admin_can_assign_and_prioritise_a_ticket(): void
    {
        $ticket = $this->ticket();

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/admin/support/tickets/{$ticket->uuid}/assign", ['assigned_to' => $this->agent->id])
            ->assertOk()
            ->assertJsonPath('data.assigned_to.id', $this->agent->id);

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/admin/support/tickets/{$ticket->uuid}/priority", ['priority' => 'urgent'])
            ->assertOk()
            ->assertJsonPath('data.priority', 'urgent');

        $ticket->refresh();
        $this->assertSame($this->agent->id, $ticket->assigned_to);
        $this->assertSame(1, (int) $ticket->created_at->diffInHours($ticket->first_response_due_at));

        // Unassigning clears the link.
        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/admin/support/tickets/{$ticket->uuid}/assign", ['assigned_to' => null])
            ->assertOk()
            ->assertJsonPath('data.assigned_to.id', null);
    }

    public function test_the_queue_can_be_filtered_by_assignee_and_by_breach(): void
    {
        $assigned = $this->ticket(['assigned_to' => $this->agent->id]);
        $this->ticket();
        $breached = $this->ticket(['sla_breached_at' => now()]);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/admin/support/tickets?assigned_to={$this->agent->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.uuid', $assigned->uuid);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/support/tickets?breached=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.uuid', $breached->uuid);
    }

    public function test_the_first_agent_reply_stops_the_sla_clock_and_late_replies_do_not_move_it(): void
    {
        $ticket = $this->ticket(['first_response_due_at' => now()->addHours(2)]);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/support/tickets/{$ticket->uuid}/messages", ['message' => 'Looking into it.'])
            ->assertCreated();

        $ticket->refresh();
        $first = $ticket->first_responded_at;
        $this->assertNotNull($first);

        $this->travel(5)->minutes();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/support/tickets/{$ticket->uuid}/messages", ['message' => 'Any update?'])
            ->assertCreated();

        $this->assertTrue($first->equalTo($ticket->fresh()->first_responded_at));
    }

    public function test_the_sla_sweep_flags_overdue_tickets_once_and_notifies_the_assignee(): void
    {
        $overdue = $this->ticket([
            'assigned_to'           => $this->agent->id,
            'first_response_due_at' => now()->subHour(),
        ]);
        $healthy = $this->ticket(['first_response_due_at' => now()->addHour()]);
        $answered = $this->ticket([
            'first_response_due_at' => now()->subHour(),
            'first_responded_at'    => now()->subMinutes(30),
        ]);

        $this->artisan('support:check-sla')->assertExitCode(0);

        $this->assertNotNull($overdue->fresh()->sla_breached_at);
        $this->assertNull($healthy->fresh()->sla_breached_at);
        $this->assertNull($answered->fresh()->sla_breached_at);
        $this->assertSame(1, $this->agent->notifications()->count());

        $flaggedAt = $overdue->fresh()->sla_breached_at;

        // Running again does not re-flag or re-notify.
        $this->artisan('support:check-sla')->assertExitCode(0);

        $this->assertTrue($flaggedAt->equalTo($overdue->fresh()->sla_breached_at));
        $this->assertSame(1, $this->agent->notifications()->count());
    }

    public function test_canned_responses_can_be_managed_and_searched(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/support/canned-responses', [
                'title'    => 'Refund started',
                'body'     => 'Your refund is on its way.',
                'category' => 'refund',
            ])
            ->assertCreated()
            ->assertJsonPath('data.title', 'Refund started');

        $created = CannedResponse::query()->firstOrFail();
        $this->assertSame($this->admin->id, $created->created_by);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/support/canned-responses', [
                'title' => 'Shipping delay',
                'body'  => 'Courier is delayed.',
            ])
            ->assertCreated();

        $this->actingAs($this->agent, 'sanctum')
            ->getJson('/api/v1/admin/support/canned-responses?search=refund')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/admin/support/canned-responses/{$created->id}", ['title' => 'Refund initiated'])
            ->assertOk()
            ->assertJsonPath('data.title', 'Refund initiated');

        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson("/api/v1/admin/support/canned-responses/{$created->id}")
            ->assertOk();

        $this->assertDatabaseMissing('canned_responses', ['id' => $created->id]);
    }

    public function test_a_customer_cannot_route_tickets_or_manage_canned_responses(): void
    {
        $ticket = $this->ticket();

        $this->actingAs($this->customer, 'sanctum')
            ->patchJson("/api/v1/admin/support/tickets/{$ticket->uuid}/assign", ['assigned_to' => $this->customer->id])
            ->assertStatus(403);

        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/v1/admin/support/canned-responses', ['title' => 'x', 'body' => 'y'])
            ->assertStatus(403);
    }
}
