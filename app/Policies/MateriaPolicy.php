<?php

namespace App\Policies;

use App\Models\Materia;
use App\Models\Usuario;
use Illuminate\Auth\Access\HandlesAuthorization;

class MateriaPolicy
{
    use HandlesAuthorization;

    /**
     * Roles administrativos (en minúsculas) con acceso completo sobre cualquier materia.
     *
     * @var array<int, string>
     */
    private const ADMIN_ROLES = ['super-admin', 'administrador'];

    public static function isAdminUser(Usuario $user): bool
    {
        if (method_exists($user, 'getRoleNames')) {
            return $user->getRoleNames()
                ->map(static fn (string $name): string => strtolower($name))
                ->intersect(self::ADMIN_ROLES)
                ->isNotEmpty();
        }

        return method_exists($user, 'hasRole')
            && $user->hasRole(['Super-Admin', 'administrador']);
    }

    public function viewAny(Usuario $user): bool
    {
        return self::isAdminUser($user)
            || $user->can('administrar materias')
            || $user->can('ver materias');
    }

    public function view(Usuario $user, Materia $materia): bool
    {
        if (self::isAdminUser($user)) {
            return true;
        }

        if ($user->can('administrar materias') && $this->ownsMateria($user, $materia)) {
            return true;
        }

        if ($user->can('ver materias') && $this->belongsToMateriaGroup($user, $materia)) {
            return true;
        }

        return false;
    }

    public function create(Usuario $user): bool
    {
        return self::isAdminUser($user) || $user->can('administrar materias');
    }

    public function update(Usuario $user, Materia $materia): bool
    {
        if (self::isAdminUser($user)) {
            return true;
        }

        return $user->can('administrar materias') && $this->ownsMateria($user, $materia);
    }

    public function delete(Usuario $user, Materia $materia): bool
    {
        if (self::isAdminUser($user)) {
            return true;
        }

        return $user->can('administrar materias') && $this->ownsMateria($user, $materia);
    }

    public function deleteAny(Usuario $user): bool
    {
        return self::isAdminUser($user) || $user->can('administrar materias');
    }

    private function ownsMateria(Usuario $user, Materia $materia): bool
    {
        if ($materia->profesor_id === null || $user->id === null) {
            return false;
        }

        return (int) $materia->profesor_id === (int) $user->id;
    }

    private function belongsToMateriaGroup(Usuario $user, Materia $materia): bool
    {
        if ($user->id === null || $materia->grado_id === null || $materia->grupo_id === null) {
            return false;
        }

        return $user->getConnection()
            ->table('usuario_grado')
            ->where('usuario_id', $user->id)
            ->where('grado_id', $materia->grado_id)
            ->where('grupo_id', $materia->grupo_id)
            ->exists();
    }
}
