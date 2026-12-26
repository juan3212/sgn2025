<?php

namespace App\Policies;

use App\Models\Usuario;
use Illuminate\Auth\Access\HandlesAuthorization;
use Spatie\Permission\Models\Role;

class RolePolicy
{
    use HandlesAuthorization;

    public static function isProtectedSystemRoleName(string $roleName): bool
    {
        return strtolower(trim($roleName)) === 'super-admin';
    }

    public static function isAdminRoleName(string $roleName): bool
    {
        return strtolower(trim($roleName)) === 'administrador';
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

        return $this->create($user);
    }

    public function delete(Usuario $user, Role $role): bool
    {
        if (self::isProtectedSystemRoleName((string) $role->name)) {
            return false;
        }

        if (self::isAdminRoleName((string) $role->name) && ! UsuarioPolicy::isSuperAdmin($user)) {
            return false;
        }

        return $this->create($user);
    }

    public function deleteAny(Usuario $user): bool
    {
        return MateriaPolicy::isAdminUser($user)
            || $user->can('administrar roles');
    }
}
