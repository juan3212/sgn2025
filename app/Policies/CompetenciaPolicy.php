<?php

namespace App\Policies;

use App\Models\Competencia;
use App\Models\Usuario;
use Illuminate\Auth\Access\HandlesAuthorization;

class CompetenciaPolicy
{
    use HandlesAuthorization;

    public function viewAny(Usuario $user): bool
    {
        return MateriaPolicy::isAdminUser($user)
            || $user->can('administrar competencias');
    }

    public function view(Usuario $user, Competencia $competencia): bool
    {
        if (MateriaPolicy::isAdminUser($user)) {
            return true;
        }

        if ($user->can('administrar competencias') && $this->ownsCompetencia($user, $competencia)) {
            return true;
        }

        if (($user->can('ver materias') || $user->can('ver notas')) && $this->belongsToCompetenciaGroup($user, $competencia)) {
            return true;
        }

        return false;
    }

    public function create(Usuario $user): bool
    {
        return MateriaPolicy::isAdminUser($user)
            || $user->can('administrar competencias');
    }

    public function update(Usuario $user, Competencia $competencia): bool
    {
        if (MateriaPolicy::isAdminUser($user)) {
            return true;
        }

        return $user->can('administrar competencias')
            && $this->ownsCompetencia($user, $competencia);
    }

    public function delete(Usuario $user, Competencia $competencia): bool
    {
        if (MateriaPolicy::isAdminUser($user)) {
            return true;
        }

        return $user->can('administrar competencias')
            && $this->ownsCompetencia($user, $competencia);
    }

    public function deleteAny(Usuario $user): bool
    {
        return MateriaPolicy::isAdminUser($user)
            || $user->can('administrar competencias');
    }

    private function ownsCompetencia(Usuario $user, Competencia $competencia): bool
    {
        if ($competencia->profesor_id === null || $user->id === null) {
            return false;
        }

        return (int) $competencia->profesor_id === (int) $user->id;
    }

    private function belongsToCompetenciaGroup(Usuario $user, Competencia $competencia): bool
    {
        if ($user->id === null || $competencia->id === null) {
            return false;
        }

        return $user->getConnection()
            ->table('materia_has_competencia')
            ->join('materias', 'materia_has_competencia.materia_id', '=', 'materias.id')
            ->join('usuario_grado', function ($join): void {
                $join->on('usuario_grado.grado_id', '=', 'materias.grado_id')
                    ->on('usuario_grado.grupo_id', '=', 'materias.grupo_id');
            })
            ->where('materia_has_competencia.competencia_id', $competencia->id)
            ->where('usuario_grado.usuario_id', $user->id)
            ->exists();
    }
}
