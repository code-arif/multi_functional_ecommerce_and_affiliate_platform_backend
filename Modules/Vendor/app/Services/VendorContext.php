<?php

namespace Modules\Vendor\Services;

use Modules\Vendor\Models\Vendor;
use Modules\Vendor\Models\VendorStaff;

/**
 * The shop a request acts on, and (for staff) the record that grants it.
 *
 * An owner has no `$staff` row: they hold every right on their own shop. A staff
 * member carries the grant, so a permission check is answered by their own row
 * instead of by a role shared with every other shop.
 */
final class VendorContext
{
    public function __construct(
        public readonly Vendor $vendor,
        public readonly ?VendorStaff $staff = null,
    ) {
    }

    public function isOwner(): bool
    {
        return $this->staff === null;
    }

    public function isStaff(): bool
    {
        return $this->staff !== null;
    }

    /**
     * @return array<int, string>
     */
    public function permissions(): array
    {
        if ($this->isOwner()) {
            return ['*'];
        }

        return array_values((array) ($this->staff->permissions ?? []));
    }

    public function can(string $permission): bool
    {
        if ($this->isOwner()) {
            return true;
        }

        return $this->staff->hasPermission($permission);
    }
}
