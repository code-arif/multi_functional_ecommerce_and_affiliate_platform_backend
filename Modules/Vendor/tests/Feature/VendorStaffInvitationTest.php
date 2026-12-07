<?php

namespace Modules\Vendor\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Modules\RBAC\Database\Seeders\RBACSeeder;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorStaff;
use Modules\Vendor\Models\VendorStaffInvitation;
use Modules\Vendor\Notifications\VendorStaffInvitationNotification;
use Tests\TestCase;

/**
 * P3 — staff invitations.
 *
 * The owner no longer types a password for every staff member: they invite an
 * email address, the invitee receives a single-use expiring token, and sets their
 * own password on acceptance.
 */
class VendorStaffInvitationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RBACSeeder::class);
    }

    private function shop(string $name = 'Shop'): array
    {
        $owner = User::create([
            'name'     => $name . ' Owner',
            'email'    => strtolower($name) . '-' . uniqid() . '@example.com',
            'phone'    => '+88017' . mt_rand(10000000, 99999999),
            'password' => Hash::make('password'),
            'status'   => 'active',
        ]);
        $owner->assignRole('vendor');

        $vendor = Vendor::create([
            'user_id'         => $owner->id,
            'shop_name'       => $name . ' Ltd',
            'slug'            => strtolower($name) . '-' . uniqid(),
            'status'          => 'active',
            'commission_rate' => 10,
        ]);

        return [$owner, $vendor];
    }

    private function staff(Vendor $vendor, array $permissions = ['orders.view']): User
    {
        $user = User::create([
            'name'     => 'Staffer ' . uniqid(),
            'email'    => 'staff-' . uniqid() . '@example.com',
            'phone'    => '+88017' . mt_rand(10000000, 99999999),
            'password' => Hash::make('secret-pass'),
            'status'   => 'active',
        ]);
        $user->assignRole('vendor');

        VendorStaff::create([
            'vendor_id'   => $vendor->id,
            'user_id'     => $user->id,
            'role'        => 'staff',
            'permissions' => $permissions,
            'is_active'   => true,
        ]);

        return $user;
    }

    /**
     * Invite and return the plaintext token the invitee would read in their inbox.
     */
    private function invitedToken(): string
    {
        $token = null;

        Notification::assertSentOnDemand(
            VendorStaffInvitationNotification::class,
            function (VendorStaffInvitationNotification $notification) use (&$token) {
                $token = $notification->token;

                return true;
            }
        );

        return $token;
    }

    public function test_the_owner_invites_by_email_and_the_token_is_emailed_not_returned(): void
    {
        Notification::fake();

        [$owner, $vendor] = $this->shop('Invite');
        $email = 'newbie-' . uniqid() . '@example.com';

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/vendor/staff/invitations', [
                'email' => $email,
                'role'  => 'order_processor',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.email', $email)
            ->assertJsonPath('data.role', 'order_processor');

        // The link is delivered by mail; it must not be echoed in the API response.
        $this->assertArrayNotHasKey('token', $response->json('data'));
        $this->assertStringNotContainsString('token', strtolower((string) json_encode($response->json('data'))));

        $invitation = VendorStaffInvitation::where('vendor_id', $vendor->id)->firstOrFail();

        // Only a hash is stored, and it expires.
        $this->assertSame(64, strlen($invitation->token_hash));
        $this->assertTrue($invitation->expires_at->isFuture());
        $this->assertEqualsWithDelta(7, now()->diffInDays($invitation->expires_at), 0.1, 'the link lives for the configured 7 days');
        $this->assertContains('orders.view', $invitation->permissions);

        $token = null;
        Notification::assertSentOnDemand(
            VendorStaffInvitationNotification::class,
            function (VendorStaffInvitationNotification $notification) use (&$token, $email, $invitation) {
                $token = $notification->token;

                $this->assertNotSame($invitation->token_hash, $token, 'the stored value is a hash, not the token');
                $this->assertStringContainsString(urlencode($token), $notification->acceptUrl());

                return true;
            }
        );

        $this->assertSame(hash('sha256', $token), $invitation->token_hash);
    }

    public function test_the_invitee_accepts_creates_their_password_and_lands_with_the_invited_grant(): void
    {
        Notification::fake();

        [$owner, $vendor] = $this->shop('Accept');
        $email = 'invitee-' . uniqid() . '@example.com';

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/vendor/staff/invitations', [
                'email'       => $email,
                'role'        => 'staff',
                'permissions' => ['orders.view'],
            ])
            ->assertStatus(201);

        $token = $this->invitedToken();

        $this->postJson('/api/v1/vendor/staff/invitations/accept', [
            'token'    => $token,
            'name'     => 'Fresh Hire',
            'password' => 'their-own-pass',
        ])
            ->assertOk()
            ->assertJsonPath('data.staff.user.email', $email)
            ->assertJsonPath('data.staff.permissions', ['orders.view']);

        $invitee = User::where('email', $email)->firstOrFail();
        $this->assertTrue(Hash::check('their-own-pass', $invitee->password));

        // The invited login works like any other staff login.
        $this->postJson('/api/v1/auth/vendor/login', [
            'email'    => $email,
            'password' => 'their-own-pass',
        ])->assertOk();

        // And the granted module opens while the owner-only surface stays shut.
        $this->actingAs($invitee, 'sanctum')
            ->getJson('/api/v1/vendor/orders')
            ->assertOk();

        $this->actingAs($invitee, 'sanctum')
            ->getJson('/api/v1/vendor/staff')
            ->assertStatus(403);

        $this->assertNotNull(VendorStaffInvitation::where('email', $email)->firstOrFail()->accepted_at);
    }

    public function test_a_token_can_only_be_accepted_once(): void
    {
        Notification::fake();

        [$owner, $vendor] = $this->shop('Once');
        $email = 'once-' . uniqid() . '@example.com';

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/vendor/staff/invitations', ['email' => $email])
            ->assertStatus(201);

        $token = $this->invitedToken();

        $this->postJson('/api/v1/vendor/staff/invitations/accept', [
            'token'    => $token,
            'name'     => 'First Use',
            'password' => 'first-use-pass',
        ])->assertOk();

        $this->postJson('/api/v1/vendor/staff/invitations/accept', [
            'token'    => $token,
            'name'     => 'Second Use',
            'password' => 'second-use-pass',
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.token.0', 'This invitation has already been used.');

        $this->assertSame(1, VendorStaff::where('vendor_id', $vendor->id)->count());
    }

    public function test_an_expired_invitation_is_refused_and_creates_nothing(): void
    {
        Notification::fake();

        [$owner, $vendor] = $this->shop('Expired');
        $email = 'late-' . uniqid() . '@example.com';

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/vendor/staff/invitations', ['email' => $email])
            ->assertStatus(201);

        $token = $this->invitedToken();

        VendorStaffInvitation::where('email', $email)->update([
            'expires_at' => now()->subMinute(),
        ]);

        $this->postJson('/api/v1/vendor/staff/invitations/accept', [
            'token'    => $token,
            'name'     => 'Too Late',
            'password' => 'too-late-pass',
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.token.0', 'This invitation has expired. Ask the shop owner for a new one.');

        $this->assertNull(User::where('email', $email)->first());
        $this->assertSame(0, VendorStaff::where('vendor_id', $vendor->id)->count());
    }

    public function test_an_unknown_token_is_refused(): void
    {
        $this->postJson('/api/v1/vendor/staff/invitations/accept', [
            'token'    => str_repeat('a', 48),
            'name'     => 'Nobody',
            'password' => 'nobody-pass',
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.token.0', 'This invitation link is not valid.');
    }

    public function test_only_the_owner_can_invite_or_see_pending_invitations(): void
    {
        Notification::fake();

        [$owner, $vendor] = $this->shop('OwnerOnly');
        $staff = $this->staff($vendor, ['orders.view', 'products.view']);

        $this->actingAs($staff, 'sanctum')
            ->postJson('/api/v1/vendor/staff/invitations', ['email' => 'x-' . uniqid() . '@example.com'])
            ->assertStatus(403);

        $this->actingAs($staff, 'sanctum')
            ->getJson('/api/v1/vendor/staff/invitations')
            ->assertStatus(403);

        $email = 'pending-' . uniqid() . '@example.com';

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/vendor/staff/invitations', ['email' => $email])
            ->assertStatus(201);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/vendor/staff/invitations')
            ->assertOk()
            ->assertJsonPath('data.0.email', $email);
    }

    public function test_an_invitation_cannot_carry_a_permission_the_shop_cannot_grant(): void
    {
        Notification::fake();

        [$owner] = $this->shop('BadPerm');

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/vendor/staff/invitations', [
                'email'       => 'typo-' . uniqid() . '@example.com',
                'permissions' => ['orders.veiw'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.unknown_permissions', ['orders.veiw']);

        $this->assertSame(0, VendorStaffInvitation::count());
    }

    public function test_inviting_the_owner_or_an_existing_staff_member_is_refused(): void
    {
        Notification::fake();

        [$owner, $vendor] = $this->shop('Dupes');
        $staff = $this->staff($vendor);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/vendor/staff/invitations', ['email' => $owner->email])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'That is the shop owner. Owners already have full access.');

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/vendor/staff/invitations', ['email' => $staff->email])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'This person is already a staff member of this shop.');
    }

    public function test_an_existing_account_keeps_its_password_and_just_gains_the_staff_link(): void
    {
        Notification::fake();

        [$owner, $vendor] = $this->shop('Existing');
        $email = 'existing-' . uniqid() . '@example.com';

        $existing = User::create([
            'name'     => 'Already Here',
            'email'    => $email,
            'phone'    => '+88017' . mt_rand(10000000, 99999999),
            'password' => Hash::make('original-pass'),
            'status'   => 'active',
        ]);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/vendor/staff/invitations', ['email' => $email])
            ->assertStatus(201);

        $token = $this->invitedToken();

        // No password field: the account already has one, and it is untouched.
        $this->postJson('/api/v1/vendor/staff/invitations/accept', ['token' => $token])
            ->assertOk()
            ->assertJsonPath('data.staff.user.email', $email);

        $this->assertTrue(Hash::check('original-pass', $existing->fresh()->password));

        $this->postJson('/api/v1/auth/vendor/login', [
            'email'    => $email,
            'password' => 'original-pass',
        ])->assertOk();

        $this->assertTrue(
            VendorStaff::where('vendor_id', $vendor->id)->where('user_id', $existing->id)->exists()
        );
    }
    public function test_revoking_a_pending_invitation_kills_the_emailed_link(): void
    {
        Notification::fake();

        [$owner, $vendor] = $this->shop('Revoke');
        $email = 'revoked-' . uniqid() . '@example.com';

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/vendor/staff/invitations', ['email' => $email])
            ->assertStatus(201);

        $token = $this->invitedToken();
        $invitation = VendorStaffInvitation::where('email', $email)->firstOrFail();

        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/v1/vendor/staff/invitations/{$invitation->uuid}")
            ->assertOk()
            ->assertJsonPath('message', 'Invitation revoked. The emailed link no longer works.');

        $this->assertNull(VendorStaffInvitation::where('email', $email)->first(), 'the invitation row is gone');

        // The exact link that was emailed no longer resolves to anything.
        $this->postJson('/api/v1/vendor/staff/invitations/accept', [
            'token'    => $token,
            'name'     => 'Revoked Link',
            'password' => 'revoked-link-pass',
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.token.0', 'This invitation link is not valid.');

        $this->assertNull(User::where('email', $email)->first(), 'no account was created');
        $this->assertSame(0, VendorStaff::where('vendor_id', $vendor->id)->count());

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/vendor/staff/invitations')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Revoking frees the email slot: the owner can invite the same address again.
        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/vendor/staff/invitations', ['email' => $email])
            ->assertStatus(201);
    }

    public function test_another_shop_cannot_revoke_the_invitation(): void
    {
        Notification::fake();

        [$owner, $vendor] = $this->shop('Mine');
        [$otherOwner] = $this->shop('Theirs');
        $email = 'cross-shop-' . uniqid() . '@example.com';

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/vendor/staff/invitations', ['email' => $email])
            ->assertStatus(201);

        $token = $this->invitedToken();
        $invitation = VendorStaffInvitation::where('email', $email)->firstOrFail();

        $this->actingAs($otherOwner, 'sanctum')
            ->deleteJson("/api/v1/vendor/staff/invitations/{$invitation->uuid}")
            ->assertStatus(404);

        $this->assertNotNull(VendorStaffInvitation::where('email', $email)->first());

        // And the surviving link still works, because nobody revoked it.
        $this->postJson('/api/v1/vendor/staff/invitations/accept', [
            'token'    => $token,
            'name'     => 'Still Valid',
            'password' => 'still-valid-pass',
        ])
            ->assertOk()
            ->assertJsonPath('data.staff.user.email', $email);

        $this->assertSame(1, VendorStaff::where('vendor_id', $vendor->id)->count());
    }

    public function test_an_accepted_invitation_cannot_be_revoked(): void
    {
        Notification::fake();

        [$owner, $vendor] = $this->shop('Accepted');
        $email = 'accepted-' . uniqid() . '@example.com';

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/vendor/staff/invitations', ['email' => $email])
            ->assertStatus(201);

        $token = $this->invitedToken();

        $this->postJson('/api/v1/vendor/staff/invitations/accept', [
            'token'    => $token,
            'name'     => 'Hired Already',
            'password' => 'hired-already-pass',
        ])->assertOk();

        $invitation = VendorStaffInvitation::where('email', $email)->firstOrFail();

        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/v1/vendor/staff/invitations/{$invitation->uuid}")
            ->assertStatus(422)
            ->assertJsonPath('message', 'This invitation has already been accepted. Remove the staff member instead.');

        $this->assertSame(1, VendorStaff::where('vendor_id', $vendor->id)->count(), 'the staff account is untouched');
    }

    public function test_every_role_default_is_a_grant_the_routes_actually_gate_on(): void
    {
        $catalog = app(\Modules\Vendor\Services\VendorPermissionCatalog::class)->staff();
        $vendors = app(\Modules\Vendor\Services\VendorService::class);

        // `vendor.permission` compares strings exactly, so a wildcard default such as
        // `orders.*` would leave the invited staff member with no access at all.
        foreach (['staff', 'manager', 'order_processor', 'product_manager'] as $role) {
            $defaults = $vendors->defaultPermissionsForRole($role);

            $this->assertNotEmpty($defaults, "{$role} has defaults");

            foreach ($defaults as $grant) {
                $this->assertContains($grant, $catalog, "{$role} default '{$grant}' is not a vendor route gate");
            }
        }
    }
}
