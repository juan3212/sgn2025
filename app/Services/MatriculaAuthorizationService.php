<?php

namespace App\Services;

use App\Models\Usuario;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class MatriculaAuthorizationService
{
    /**
     * Determina si el usuario autenticado es personal autorizado para gestionar cualquier matrícula/contrato.
     */
    public function isPrivileged(Authenticatable $user): bool
    {
        if (method_exists($user, 'hasRole') && $user->hasRole(['Super-Admin', 'administrador', 'profesor'])) {
            return true;
        }

        if (method_exists($user, 'can')) {
            return $user->can('administrar usuarios')
                || $user->can('administrar pagos')
                || $user->can('administrar facturacion');
        }

        return false;
    }

    /**
     * Determina si el usuario puede acceder/modificar la matrícula o contratos del estudiante indicado.
     */
    public function canAccessEstudiante(?Authenticatable $user, ?int $estudianteId): bool
    {
        if (! $user) {
            return false;
        }

        if ($this->isPrivileged($user)) {
            return true;
        }

        if ($estudianteId === null || $estudianteId <= 0) {
            return false;
        }

        $userId = (int) $user->getAuthIdentifier();
        if ($userId === $estudianteId) {
            return true;
        }

        return DB::table('usuario_has_child')
            ->where('parent_id', $userId)
            ->where('child_id', $estudianteId)
            ->exists();
    }

    /**
     * Verifica autorización para gestionar la matrícula de un estudiante (lanza 401/403).
     */
    public function authorizeEstudiante(?int $estudianteId, ?Authenticatable $user = null): void
    {
        $actor = $user ?? Auth::user();
        if (! $actor) {
            abort(401, 'No autenticado');
        }

        if (! $this->canAccessEstudiante($actor, $estudianteId)) {
            abort(403, 'No tiene permisos para acceder a la matrícula de este estudiante.');
        }
    }

    /**
     * Resuelve el estudiante objetivo para la ruta /matricula/{estudianteId?}.
     */
    public function resolveRouteEstudianteId(Usuario $usuario, mixed $estudianteId): ?int
    {
        if ($usuario->hasRole('estudiante')) {
            return (int) $usuario->id;
        }

        if ($this->isPrivileged($usuario)) {
            return $estudianteId !== null ? (int) $estudianteId : null;
        }

        $requestedId = $estudianteId !== null ? (int) $estudianteId : null;

        // Para padres/acudientes, entrar sin parámetro o con su propio ID (enlace desde dashboard-estudiantes)
        // resuelve automáticamente al primer hijo vinculado en usuario_has_child.
        if ($requestedId === null || $requestedId === (int) $usuario->id) {
            $primerHijo = DB::table('usuario_has_child')
                ->where('parent_id', $usuario->id)
                ->orderBy('child_id')
                ->value('child_id');

            if ($primerHijo === null) {
                abort(403, 'No tiene estudiantes vinculados para matrícula.');
            }

            return (int) $primerHijo;
        }

        if (! $this->canAccessEstudiante($usuario, $requestedId)) {
            abort(403, 'No tiene permisos para acceder a la matrícula de este estudiante.');
        }

        return $requestedId;
    }
}
