<?php

namespace Modules\Cms\Policies;

use App\Models\User;
use Modules\Cms\Models\CmsPage;

class CmsPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->hasPermissionTo('cms.view');
    }

    public function view(User $user, CmsPage $page): bool
    {
        return $user->isAdmin() || $user->hasPermissionTo('cms.view');
    }

    public function create(User $user): bool
    {
        return $user->isAdmin() || $user->hasPermissionTo('cms.create');
    }

    public function update(User $user, CmsPage $page): bool
    {
        return $user->isAdmin() || $user->hasPermissionTo('cms.edit');
    }

    public function delete(User $user, CmsPage $page): bool
    {
        return $user->isAdmin() || $user->hasPermissionTo('cms.delete');
    }

    public function manageBlocks(User $user): bool
    {
        return $user->isAdmin() || $user->hasPermissionTo('cms.manage');
    }

    public function manageMenus(User $user): bool
    {
        return $user->isAdmin() || $user->hasPermissionTo('cms.manage');
    }
}
