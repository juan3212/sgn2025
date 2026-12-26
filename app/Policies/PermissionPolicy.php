<?php

namespace App\Policies;

use App\Models\Usuario;
use Illuminate\Auth\Access\HandlesAuthorization;
use Spatie\Permission\Models\Permission;

class PermissionPolicy
{
    use HandlesAuthorization;

    public function viewAny(Usuario $user): bool
    {
        return MateriaPolicy::isAdminUser($user)
            || $user->can('administrar permisos')
            || $user->can('administrar roles');
    }

    public function view(Usuario $user, Permission $permission): bool
    {
        return $this->viewAny($user);
    }

    public function create(Usuario $user): bool
    {
        return MateriaPolicy::isAdminUser($user)
            || $user->can('administrar permisos')
            || $user->can('administrar roles');
    }

    public function update(Usuario $user, Permission $permission): bool
    {
        return $this->create($user);
    }

    public function delete(Usuario $user, Permission $permission): bool
    {
        return $this->create($user);
    }

    public function deleteAny(Usuario $user): bool
    {
        return $this->create($user);
    }
}
