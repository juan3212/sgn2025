<?php

namespace App\Policies;

use App\Models\Usuario;
use Illuminate\Auth\Access\HandlesAuthorization;
use Spatie\Permission\Models\Role;

class UsuarioPolicy
{
    use HandlesAuthorization;

    /**
     * Permisos sensibles que un actor no-administrador nunca puede delegar ni gestionar en terceros.
     *
     * @var array<int, string>
     */
    private const PRIVILEGED_PERMISSIONS = [
        'administracion general',
        'administrar usuarios',
        'administrar roles',
        'administrar permisos',
        'administrar pagos',
        'administrar facturacion',
    ];

    /**
     * Permisos de usuario final (estudiantes y padres) que un gestor de usuarios no-admin
     * puede asignar/gestionar aunque no los posea personalmente (ej. rol `finanzas`).
     *
     * @var array<int, string>
     */
    private const END_USER_PERMISSIONS = [
        'ver materias',
        'ver notas',
        'administrar estudiantes',
    ];

    public static function isSuperAdmin(Usuario $user): bool
    {
        if (method_exists($user, 'getRoleNames')) {
            return $user->getRoleNames()
                ->map(static fn (string $name): string => strtolower($name))
                ->contains('super-admin');
        }

        return method_exists($user, 'hasRole') && $user->hasRole('Super-Admin');
    }

    public static function canAssignRole(Usuario $user, Role|string $role): bool
    {
        $roleName = $role instanceof Role ? (string) $role->name : $role;
        $normalized = strtolower(trim($roleName));
        if ($normalized === '') {
            return false;
        }

        if (self::isSuperAdmin($user)) {
            return true;
        }

        if ($normalized === 'super-admin') {
            return false;
        }

        if (MateriaPolicy::isAdminUser($user)) {
            return true;
        }

        if (! $user->can('administrar usuarios')) {
            return false;
        }

        if ($normalized === 'administrador') {
            return false;
        }

        $roleModel = $role instanceof Role
            ? $role
            : Role::on($user->getConnectionName())
                ->with('permissions')
                ->get()
                ->first(static fn (Role $candidate): bool => strtolower($candidate->name) === $normalized);

        if (! $roleModel) {
            return false;
        }

        $rolePermissions = $roleModel->relationLoaded('permissions')
            ? $roleModel->permissions->pluck('name')->all()
            : $roleModel->permissions()->pluck('name')->all();

        foreach ($rolePermissions as $permissionName) {
            $normalizedPermission = strtolower(trim((string) $permissionName));
            if (in_array($normalizedPermission, self::PRIVILEGED_PERMISSIONS, true)) {
                return false;
            }

            if (in_array($normalizedPermission, self::END_USER_PERMISSIONS, true)) {
                continue;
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
        if (self::isSuperAdmin($actor)) {
            return true;
        }

        if (self::isSuperAdmin($target)) {
            return false;
        }

        if (MateriaPolicy::isAdminUser($actor)) {
            return true;
        }

        if (MateriaPolicy::isAdminUser($target)) {
            return false;
        }

        $targetPermissions = $target->getAllPermissions()->pluck('name')->all();
        foreach ($targetPermissions as $permissionName) {
            $normalizedPermission = strtolower(trim((string) $permissionName));
            if (in_array($normalizedPermission, self::PRIVILEGED_PERMISSIONS, true)) {
                return false;
            }

            if (in_array($normalizedPermission, self::END_USER_PERMISSIONS, true)) {
                continue;
            }

            if (! $actor->can($permissionName)) {
                return false;
            }
        }

        return true;
    }
}
