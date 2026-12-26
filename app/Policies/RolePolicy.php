<?php

namespace App\Policies;

use App\Models\Usuario;
use Illuminate\Auth\Access\HandlesAuthorization;
use Spatie\Permission\Models\Role;

class RolePolicy
{
    use HandlesAuthorization;

    /**
     * Permisos administrativos que un actor no-admin no puede delegar al crear/editar roles.
     *
     * @var array<int, string>
     */
    private const NON_ADMIN_RESTRICTED_PERMISSIONS = [
        'administracion general',
        'administrar pagos',
        'administrar facturacion',
        'administrar permisos',
        'administrar roles',
        'administrar usuarios',
    ];

    public static function isProtectedSystemRoleName(string $roleName): bool
    {
        return strtolower(trim($roleName)) === 'super-admin';
    }

    public static function isAdminRoleName(string $roleName): bool
    {
        return strtolower(trim($roleName)) === 'administrador';
    }

    /**
     * @param  array<int, string>  $permissionNames
     */
    public static function canAssignPermissions(Usuario $user, array $permissionNames): bool
    {
        if (MateriaPolicy::isAdminUser($user)) {
            return true;
        }

        if (! $user->can('administrar roles')) {
            return false;
        }

        foreach ($permissionNames as $permissionName) {
            $normalized = strtolower(trim($permissionName));
            if (in_array($normalized, self::NON_ADMIN_RESTRICTED_PERMISSIONS, true)) {
                return false;
            }

            if (! $user->can($permissionName)) {
                return false;
            }
        }

        return true;
    }

    public function viewAny(Usuario $user): bool
    {
        return MateriaPolicy::isAdminUser($user)
            || $user->can('administrar roles');
    }

    public function view(Usuario $user, Role $role): bool
    {
        return $this->viewAny($user);
    }

    public function create(Usuario $user): bool
    {
        return MateriaPolicy::isAdminUser($user)
            || $user->can('administrar roles');
    }

    public function update(Usuario $user, Role $role): bool
    {
        if (self::isProtectedSystemRoleName((string) $role->name)) {
            return false;
        }

        if (self::isAdminRoleName((string) $role->name) && ! UsuarioPolicy::isSuperAdmin($user)) {
            return false;
        }

        if (! $this->create($user)) {
            return false;
        }

        return $this->canManageRoleHierarchy($user, $role);
    }

    public function delete(Usuario $user, Role $role): bool
    {
        if (self::isProtectedSystemRoleName((string) $role->name)) {
            return false;
        }

        if (self::isAdminRoleName((string) $role->name) && ! UsuarioPolicy::isSuperAdmin($user)) {
            return false;
        }

        if (! $this->create($user)) {
            return false;
        }

        return $this->canManageRoleHierarchy($user, $role);
    }

    public function deleteAny(Usuario $user): bool
    {
        return MateriaPolicy::isAdminUser($user)
            || $user->can('administrar roles');
    }

    private function canManageRoleHierarchy(Usuario $user, Role $role): bool
    {
        if (MateriaPolicy::isAdminUser($user)) {
            return true;
        }

        if ($user->hasRole($role)) {
            return false;
        }

        $rolePermissions = $role->relationLoaded('permissions')
            ? $role->permissions->pluck('name')->all()
            : $role->permissions()->pluck('name')->all();

        return self::canAssignPermissions($user, $rolePermissions);
    }
}
