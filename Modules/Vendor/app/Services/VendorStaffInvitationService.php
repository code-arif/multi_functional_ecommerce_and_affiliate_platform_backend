<?php

namespace Modules\Vendor\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorStaff;
use Modules\Vendor\Models\VendorStaffInvitation;
use Modules\Vendor\Notifications\VendorStaffInvitationNotification;

class VendorStaffInvitationService
{
    public function __construct(private VendorService $vendors)
    {
    }

    /**
     * Issue (or re-issue) an invitation. The plaintext token is emailed and never
     * stored — the row keeps only its SHA-256 hash, so a database leak cannot be
     * replayed into a staff account.
     */
    public function invite(
        Vendor $vendor,
        User $inviter,
        string $email,
        string $role,
        ?array $permissions = null,
    ): VendorStaffInvitation {
        $email = Str::lower(trim($email));

        if (Str::lower((string) $vendor->user?->email) === $email) {
            throw ValidationException::withMessages([
                'email' => 'That is the shop owner. Owners already have full access.',
            ]);
        }

        $existingUser = User::where('email', $email)->first();

        if ($existingUser && VendorStaff::where('vendor_id', $vendor->id)->where('user_id', $existingUser->id)->exists()) {
            throw ValidationException::withMessages([
                'email' => 'This person is already a staff member of this shop.',
            ]);
        }

        $token = Str::random(48);

        $invitation = VendorStaffInvitation::updateOrCreate(
            ['vendor_id' => $vendor->id, 'email' => $email],
            [
                'role'         => $role,
                'permissions'  => $permissions ?? $this->vendors->defaultPermissionsForRole($role),
                'token_hash'   => $this->hash($token),
                'invited_by'   => $inviter->id,
                'expires_at'   => now()->addDays($this->ttlDays()),
                'accepted_at'  => null,
                'accepted_by'  => null,
            ]
        );

        Notification::route('mail', $email)
            ->notify(new VendorStaffInvitationNotification($invitation, $token));

        return $invitation;
    }

    /**
     * Accept an invitation: create the account if it does not exist yet, then link
     * it to the shop with the grants the owner chose. A token works exactly once.
     */
    public function accept(string $token, ?string $name = null, ?string $password = null): VendorStaff
    {
        $invitation = VendorStaffInvitation::where('token_hash', $this->hash($token))->first();

        if (! $invitation) {
            throw ValidationException::withMessages([
                'token' => 'This invitation link is not valid.',
            ]);
        }

        if ($invitation->accepted_at !== null) {
            throw ValidationException::withMessages([
                'token' => 'This invitation has already been used.',
            ]);
        }

        if ($invitation->isExpired()) {
            throw ValidationException::withMessages([
                'token' => 'This invitation has expired. Ask the shop owner for a new one.',
            ]);
        }

        $vendor = $invitation->vendor;
        $user = User::where('email', $invitation->email)->first();

        if ($user) {
            // An existing account keeps its own password: the invitee proved control
            // of the mailbox with the token, so there is nothing to reset.
            $alreadyStaff = VendorStaff::where('vendor_id', $vendor->id)->where('user_id', $user->id)->first();

            if ($alreadyStaff) {
                $this->markAccepted($invitation, $user);

                return $alreadyStaff;
            }
        } else {
            $user = User::create([
                'name'     => $name ?: Str::before($invitation->email, '@'),
                'email'    => $invitation->email,
                'password' => Hash::make($password),
                'status'   => 'active',
            ]);
        }

        if (! $user->isVendor()) {
            $user->assignRole('vendor');
        }

        $staff = $this->vendors->addStaff($vendor, $user, $invitation->role, $invitation->permissions);
        $this->markAccepted($invitation, $user);

        return $staff;
    }

    /**
     * Cancel a pending invitation.
     *
     * Deleting the row is what kills the link: acceptance resolves the emailed
     * token through `token_hash`, so once the row is gone the token matches
     * nothing and the invitee is told the link is not valid. It also frees the
     * unique `(vendor_id, email)` slot, so the owner can invite again at once.
     */
    public function revoke(VendorStaffInvitation $invitation): void
    {
        $invitation->delete();
    }

    public function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public function ttlDays(): int
    {
        return (int) config('ecommerce.vendor_staff_invitation_ttl_days', 7);
    }

    private function markAccepted(VendorStaffInvitation $invitation, User $user): void
    {
        $invitation->forceFill([
            'accepted_at' => now(),
            'accepted_by' => $user->id,
        ])->save();
    }
}
