<?php

namespace App\Policies;

use App\Models\Materia;
use App\Models\Usuario;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\DB;

class MateriaPolicy
{
    use HandlesAuthorization;

    /**
     * Roles administrativos (en minúsculas) con acceso completo sobre cualquier materia.
     *
     * @var array<int, string>
     */
    private const ADMIN_ROLES = ['super-admin', 'administrador'];

    public function viewAny(Usuario $user): bool
    {
        return $this->isAdmin($user)
            || $user->can('administrar materias')
            || $user->can('ver materias');
    }

    public function view(Usuario $user, Materia $materia): bool
    {
        if ($this->isAdmin($user)) {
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
        return $this->isAdmin($user) || $user->can('administrar materias');
    }

    public function update(Usuario $user, Materia $materia): bool
    {
        if ($this->isAdmin($user)) {
            return true;
        }

        return $user->can('administrar materias') && $this->ownsMateria($user, $materia);
    }

    public function delete(Usuario $user, Materia $materia): bool
    {
        if ($this->isAdmin($user)) {
            return true;
        }

        return $user->can('administrar materias') && $this->ownsMateria($user, $materia);
    }

    public function deleteAny(Usuario $user): bool
    {
        return $this->isAdmin($user) || $user->can('administrar materias');
    }

    private function isAdmin(Usuario $user): bool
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

    private function ownsMateria(Usuario $user, Materia $materia): bool
    {
        return (int) $materia->profesor_id === (int) $user->id;
    }

    private function belongsToMateriaGroup(Usuario $user, Materia $materia): bool
    {
        return DB::table('usuario_grado')
            ->where('usuario_id', $user->id)
            ->where('grado_id', $materia->grado_id)
            ->where('grupo_id', $materia->grupo_id)
            ->exists();
    }
}
