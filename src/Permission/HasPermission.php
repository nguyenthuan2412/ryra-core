<?php

namespace Ryra\Core\Permission;

use Ryra\Core\Database\DB;

trait HasPermission
{
    /**
     * Results per permission for this model instance.
     *
     * @var array<string, bool>
     */
    protected array $permissionCache = [];

    public function can(string $permission): bool
    {
        return $this->permissionCache[$permission] ??= DB::table('admin_roles')
            ->join('role_permissions', 'admin_roles.role_id', '=', 'role_permissions.id')
            ->where('admin_id', $this->getKey())
            ->where('role_permissions.permission_id', $permission)
            ->exists();
    }
}
