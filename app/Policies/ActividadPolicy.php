<?php

namespace App\Policies;

use App\Models\Actividad;
use App\Models\Materia;
use App\Models\Usuario;
use Illuminate\Auth\Access\HandlesAuthorization;

class ActividadPolicy
{
    use HandlesAuthorization;

    public function viewAny(Usuario $user, ?Materia $materia = null): bool
    {
        if (MateriaPolicy::isAdminUser($user)) {
            return true;
        }

        if ($materia !== null) {
            if ($this->canManageActividades($user) && $this->ownsMateria($user, $materia)) {
                return true;
            }

            if ($this->canViewActividades($user) && $this->belongsToMateriaGroup($user, $materia)) {
                return true;
            }

            return false;
        }

        return $this->canManageActividades($user) || $this->canViewActividades($user);
    }

    public function view(Usuario $user, Actividad $actividad): bool
    {
        if (MateriaPolicy::isAdminUser($user)) {
            return true;
        }

        $materia = $this->resolveMateria($actividad);
        if ($materia === null) {
            return false;
        }

        return $this->viewAny($user, $materia);
    }

    public function create(Usuario $user, ?Materia $materia = null): bool
    {
        if (MateriaPolicy::isAdminUser($user)) {
            return true;
        }

        if (! $this->canManageActividades($user)) {
            return false;
        }

        if ($materia !== null) {
            return $this->ownsMateria($user, $materia);
        }

        return true;
    }

    public function update(Usuario $user, Actividad $actividad): bool
    {
        if (MateriaPolicy::isAdminUser($user)) {
            return true;
        }

        if (! $this->canManageActividades($user)) {
            return false;
        }

        $materia = $this->resolveMateria($actividad);

        return $materia !== null && $this->ownsMateria($user, $materia);
    }

    public function delete(Usuario $user, Actividad $actividad): bool
    {
        if (MateriaPolicy::isAdminUser($user)) {
            return true;
        }

        if (! $this->canManageActividades($user)) {
            return false;
        }

        $materia = $this->resolveMateria($actividad);

        return $materia !== null && $this->ownsMateria($user, $materia);
    }

    public function deleteAny(Usuario $user, ?Materia $materia = null): bool
    {
        if (MateriaPolicy::isAdminUser($user)) {
            return true;
        }

        if (! $this->canManageActividades($user)) {
            return false;
        }

        if ($materia !== null) {
            return $this->ownsMateria($user, $materia);
        }

        return true;
    }

    private function canManageActividades(Usuario $user): bool
    {
        if ($user->can('administrar actividades')) {
            return true;
        }

        // Compatibilidad con fixtures mínimos donde el permiso no está sembrado en la tabla permissions.
        if (! $user->hasRole('profesor')) {
            return false;
        }

        $permissionsTable = config('permission.table_names.permissions', 'permissions');

        return ! $user->getConnection()
            ->table($permissionsTable)
            ->where('name', 'administrar actividades')
            ->exists();
    }

    private function canViewActividades(Usuario $user): bool
    {
        return $user->can('ver materias') || $user->can('ver notas');
    }

    private function resolveMateria(Actividad $actividad): ?Materia
    {
        if ($actividad->relationLoaded('materia')) {
            return $actividad->getRelation('materia');
        }

        if ($actividad->materia_id === null) {
            return null;
        }

        return Materia::find($actividad->materia_id);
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
