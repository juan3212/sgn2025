<?php

namespace App\Policies;

use App\Models\Usuario;
use Illuminate\Auth\Access\HandlesAuthorization;

class UsuarioPolicy
{
    use HandlesAuthorization;

    public static function isSuperAdmin(Usuario $user): bool
    {
        if (method_exists($user, 'getRoleNames')) {
            return $user->getRoleNames()
                ->map(static fn (string $name): string => strtolower($name))
                ->contains('super-admin');
        }

        return method_exists($user, 'hasRole') && $user->hasRole('Super-Admin');
    }

    public static function canAssignRole(Usuario $user, string $roleName): bool
    {
        $normalized = strtolower(trim($roleName));

        if ($normalized === 'super-admin') {
            return self::isSuperAdmin($user);
        }

        if ($normalized === 'administrador') {
            return MateriaPolicy::isAdminUser($user);
        }

        return MateriaPolicy::isAdminUser($user) || $user->can('administrar usuarios');
    }

    public function viewAny(Usuario $user): bool
    {
        return MateriaPolicy::isAdminUser($user)
            || $user->can('administrar usuarios')
            || $user->can('ver usuarios');
    }

    public function view(Usuario $user, Usuario $target): bool
    {
        if ($user->id !== null && $target->id !== null && (int) $user->id === (int) $target->id) {
            return true;
        }

        return $this->viewAny($user);
    }

    public function create(Usuario $user): bool
    {
        return MateriaPolicy::isAdminUser($user)
            || $user->can('administrar usuarios');
    }

    public function update(Usuario $user, Usuario $target): bool
    {
        if (! $this->create($user)) {
            return false;
        }

        return $this->canManageTargetHierarchy($user, $target);
    }

    public function delete(Usuario $user, Usuario $target): bool
    {
        if ($user->id === null || $target->id === null || (int) $user->id === (int) $target->id) {
            return false;
        }

        if (! $this->create($user)) {
            return false;
        }

        return $this->canManageTargetHierarchy($user, $target);
    }

    public function deleteAny(Usuario $user): bool
    {
        return MateriaPolicy::isAdminUser($user)
            || $user->can('administrar usuarios');
    }

    private function canManageTargetHierarchy(Usuario $actor, Usuario $target): bool
    {
        if (self::isSuperAdmin($target) && ! self::isSuperAdmin($actor)) {
            return false;
        }

        if (MateriaPolicy::isAdminUser($target) && ! MateriaPolicy::isAdminUser($actor)) {
            return false;
        }

        return true;
    }
}
