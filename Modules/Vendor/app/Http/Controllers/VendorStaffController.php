<?php

namespace Modules\Vendor\Http\Controllers;

use Modules\Vendor\Models\VendorStaff;
use Modules\Vendor\Models\VendorStaffInvitation;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Services\VendorPermissionCatalog;
use Modules\Vendor\Services\VendorStaffInvitationService;
use Modules\Vendor\Services\VendorService;
use Modules\Vendor\Transformers\VendorStaffResource;
use App\Models\User;
use Modules\Core\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VendorStaffController
{
    use ApiResponse;

    public function __construct(
        private VendorService $vendorService,
        private VendorPermissionCatalog $permissionCatalog,
        private VendorStaffInvitationService $invitations,
    ) {}

    /**
     * GET /api/v1/vendor/staff
     * List all staff members for the authenticated vendor.
     */
    public function index(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;

        $staff = VendorStaff::with('user')
            ->where('vendor_id', $vendor->id)
            ->when($request->is_active !== null, fn($q) => $q->where('is_active', $request->boolean('is_active')))
            ->latest()
            ->get();

        return $this->successResponse(
            VendorStaffResource::collection($staff)
        );
    }

    /**
     * POST /api/v1/vendor/staff
     * Invite a new staff member or add existing user as staff.
     */
    public function store(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;

        $validated = $request->validate([
            'name'     => 'required|string|max:100',
            'email'    => 'required|email',
            'role'     => 'required|string|in:staff,manager,order_processor,product_manager',
            'password' => 'nullable|string|min:8',
        ]);

        // Find or create the user
        $user = User::where('email', $validated['email'])->first();

        if (!$user) {
            $tempPassword = $validated['password'] ?? \Illuminate\Support\Str::random(12);
            $user = User::create([
                'name'     => $validated['name'],
                'email'    => $validated['email'],
                'password' => bcrypt($tempPassword),
                'status'   => 'active',
            ]);
        }

        // Check if already staff for this vendor
        $exists = VendorStaff::where('vendor_id', $vendor->id)
            ->where('user_id', $user->id)
            ->exists();

        if ($exists) {
            return $this->errorResponse('This user is already a staff member.', null, 400);
        }

        // Assign vendor role to user
        if (!$user->isVendor()) {
            $user->assignRole('vendor');
        }

        $staff = $this->vendorService->addStaff($vendor, $user, $validated['role']);

        return $this->createdResponse(
            new VendorStaffResource($staff->load('user')),
            'Staff member added successfully.'
        );
    }

    /**
     * GET /api/v1/vendor/staff/invitations
     * Invitations that have been sent and not yet accepted or expired.
     */
    public function invitations(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;

        $pending = VendorStaffInvitation::where('vendor_id', $vendor->id)
            ->pending()
            ->orderByDesc('created_at')
            ->get();

        return $this->successResponse(
            $pending->map(fn (VendorStaffInvitation $invitation) => $this->invitationPayload($invitation))->values()
        );
    }

    /**
     * POST /api/v1/vendor/staff/invitations
     * Invite a staff member by email: they set their own password on acceptance.
     */
    public function invite(Request $request): JsonResponse
    {
        $vendor = $request->user()->vendor;

        $validated = $request->validate([
            'email'         => 'required|email|max:255',
            'role'          => 'sometimes|string|in:staff,manager,order_processor,product_manager',
            'permissions'   => 'sometimes|array',
            'permissions.*' => 'string',
        ]);

        $unknown = $this->permissionCatalog->unknown($validated['permissions'] ?? []);

        if ($unknown !== []) {
            return $this->errorResponse(
                'Unknown staff permission(s): ' . implode(', ', $unknown)
                    . '. Allowed permissions are: ' . implode(', ', $this->permissionCatalog->staff()) . '.',
                ['unknown_permissions' => $unknown],
                422
            );
        }

        $invitation = $this->invitations->invite(
            $vendor,
            $request->user(),
            $validated['email'],
            $validated['role'] ?? 'staff',
            $validated['permissions'] ?? null,
        );

        return $this->createdResponse(
            $this->invitationPayload($invitation),
            'Invitation sent.'
        );
    }

    /**
     * DELETE /api/v1/vendor/staff/invitations/{invitation}
     * Cancel a pending invite: the link already in the invitee's inbox stops working.
     */
    public function revokeInvitation(Request $request, VendorStaffInvitation $invitation): JsonResponse
    {
        $vendor = $request->user()->vendor;

        if (! $vendor || (int) $invitation->vendor_id !== (int) $vendor->id) {
            return $this->errorResponse('Invitation not found.', null, 404);
        }

        // Revoking an accepted invitation would not remove the staff account, so
        // say what the owner actually needs to do instead of pretending it worked.
        if ($invitation->accepted_at !== null) {
            return $this->errorResponse(
                'This invitation has already been accepted. Remove the staff member instead.',
                null,
                422
            );
        }

        $this->invitations->revoke($invitation);

        return $this->noContentResponse('Invitation revoked. The emailed link no longer works.');
    }

    /**
     * POST /api/v1/vendor/staff/invitations/accept
     * Public: the invitee sets a name and password and becomes staff.
     */
    public function acceptInvitation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => 'required|string',
        ]);

        $invitation = VendorStaffInvitation::where('token_hash', $this->invitations->hash($validated['token']))->first();

        // An existing account already has a password, so only a new one must set it.
        $needsAccount = ! $invitation || ! \App\Models\User::where('email', $invitation->email)->exists();

        $validated = $request->validate([
            'token'    => 'required|string',
            'name'     => $needsAccount ? 'required|string|max:100' : 'sometimes|string|max:100',
            'password' => $needsAccount ? 'required|string|min:8' : 'sometimes|string|min:8',
        ]);

        $staff = $this->invitations->accept(
            $validated['token'],
            $validated['name'] ?? null,
            $validated['password'] ?? null,
        );

        return $this->successResponse([
            'staff' => new VendorStaffResource($staff->load('user')),
            'login_email' => $staff->user->email,
        ], 'Invitation accepted. You can now sign in.');
    }

    private function invitationPayload(VendorStaffInvitation $invitation): array
    {
        return [
            'uuid'        => $invitation->uuid,
            'email'       => $invitation->email,
            'role'        => $invitation->role,
            'permissions' => $invitation->permissions,
            'expires_at'  => $invitation->expires_at,
            'created_at'  => $invitation->created_at,
        ];
    }

    /**
     * PUT /api/v1/vendor/staff/{staff}
     * Update staff member role or permissions.
     */
    public function update(Request $request, VendorStaff $staff): JsonResponse
    {
        $vendor = $request->user()->vendor;

        if ($staff->vendor_id !== $vendor->id) {
            return $this->errorResponse('Staff member not found.', null, 404);
        }

        $validated = $request->validate([
            'role'        => 'sometimes|string|in:staff,manager,order_processor,product_manager',
            'permissions' => 'sometimes|array',
            'permissions.*' => 'string',
        ]);

        // A grant the vendor surface does not know is a typo, not a no-op: reject
        // it instead of storing permissions that can never match a route.
        $unknown = $this->permissionCatalog->unknown($validated['permissions'] ?? []);

        if ($unknown !== []) {
            return $this->errorResponse(
                'Unknown staff permission(s): ' . implode(', ', $unknown)
                    . '. Allowed permissions are: ' . implode(', ', $this->permissionCatalog->staff()) . '.',
                ['unknown_permissions' => $unknown],
                422
            );
        }

        $staff->update($validated);

        return $this->successResponse(
            new VendorStaffResource($staff->fresh()->load('user')),
            'Staff member updated.'
        );
    }

    /**
     * POST /api/v1/vendor/staff/{staff}/toggle-status
     * Toggle staff member active/inactive status.
     */
    public function toggleStatus(Request $request, VendorStaff $staff): JsonResponse
    {
        $vendor = $request->user()->vendor;

        if ($staff->vendor_id !== $vendor->id) {
            return $this->errorResponse('Staff member not found.', null, 404);
        }

        $staff->update([
            'is_active' => !$staff->is_active,
        ]);

        return $this->successResponse(
            new VendorStaffResource($staff->fresh()->load('user')),
            $staff->is_active ? 'Staff member activated.' : 'Staff member deactivated.'
        );
    }

    /**
     * DELETE /api/v1/vendor/staff/{staff}
     * Remove a staff member.
     */
    public function destroy(Request $request, VendorStaff $staff): JsonResponse
    {
        $vendor = $request->user()->vendor;

        if ($staff->vendor_id !== $vendor->id) {
            return $this->errorResponse('Staff member not found.', null, 404);
        }

        $staff->delete();

        return $this->noContentResponse('Staff member removed.');
    }
}
